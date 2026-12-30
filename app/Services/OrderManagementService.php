<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\BackOrder;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryChallan;
use App\Models\GoodsReceipt;
use App\Models\OrderNotification;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\StockReservation;
use App\Models\Supplier;
use App\Models\SupplierConfirmation;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Support\SalePacks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OrderManagementService
{
    private StockService $stock;

    public function __construct(StockService $stock)
    {
        $this->stock = $stock;
    }

    public function references(bool $sales = false): array
    {
        $businessId = AppController::businessId();
        return [
            'customers' => Customer::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('customer_name')->limit(5000)->get(['id', 'customer_name', 'mobile', 'gstin', 'billing_address', 'shipping_address']),
            'suppliers' => Supplier::query()->where('business_id', $businessId)->where('status', 'active')->orderByRaw('COALESCE(supplier_name, name)')->limit(300)->get(['id', 'supplier_code', 'supplier_name', 'name', 'phone', 'mobile', 'gstin', 'credit_days']),
            'branches' => Branch::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code']),
            'warehouses' => Warehouse::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'branch_id', 'name', 'code']),
            'products' => $this->productQuery()->when($sales, fn ($query) => $query->where('is_packing_material', false))->orderBy('name')->limit(5000)->get(['id', 'name', 'sku', 'primary_barcode', 'barcode', 'unit_id', 'unit', 'current_stock', 'selling_price', 'purchase_price', 'cost_price', 'gst_rate', 'cess_rate', 'minimum_stock', 'reorder_stock', 'reorder_level', 'maximum_stock', ...($sales && Schema::hasColumn('products', 'sale_packs') ? ['sale_packs'] : [])])
                ->each(fn (Product $product) => $product->sale_packs && $product->setAttribute('sale_packs', SalePacks::forBilling($product->sale_packs))),
        ];
    }

    public function searchProducts(string $q, bool $sales = false)
    {
        return $this->productQuery()->when($sales, fn ($query) => $query->where('is_packing_material', false))->where(function (Builder $query) use ($q) {
            $query->where('name', 'like', '%' . $q . '%')->orWhere('sku', 'like', '%' . $q . '%')->orWhere('primary_barcode', $q)->orWhere('barcode', $q)->orWhereHas('barcodes', fn (Builder $b) => $b->where('barcode', $q));
            \App\Support\ProductSearch::orWords($query, $q);
        })->tap(fn ($query) => \App\Support\ProductSearch::order($query, $q))->limit(\App\Support\ProductSearch::LIMIT)->get();
    }

    public function quotations(array $filters)
    {
        return $this->applyDocumentFilters(
            Quotation::query()->with(['customer', 'branch', 'items.product'])->where('business_id', AppController::businessId()),
            $filters,
            'quotation_number',
            'status',
            'quotation_date',
            'customer_id'
        )->latest('id')->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function saveQuotation(array $data, ?int $id = null): Quotation
    {
        // One place saves quotations / proforma invoices, so their totals are always calculated the same way.
        return app(ProformaService::class)->save($data, $id);
    }

    public function convertQuotation(int $id): SalesOrder
    {
        return DB::transaction(function () use ($id) {
            $quotation = Quotation::query()->where('business_id', AppController::businessId())->with('items.product')->findOrFail($id);
            if ($quotation->converted_sales_order_id) throw ValidationException::withMessages(['quotation' => 'Quotation is already converted.']);
            if (in_array($quotation->status, ['converted', 'cancelled', 'rejected'], true)
                && DB::table('sales_vouchers')->where('business_id', $quotation->business_id)->where('reference_number', $quotation->quotation_number)->whereNotIn('status', ['cancelled', 'reversed'])->exists()) {
                throw ValidationException::withMessages(['quotation' => 'A sales invoice is already made from this proforma.']);
            }
            if (in_array($quotation->status, ['cancelled', 'rejected'], true)) throw ValidationException::withMessages(['quotation' => 'A cancelled proforma cannot be converted.']);
            $warehouseId = Warehouse::query()
                ->where('business_id', $quotation->business_id)
                ->when($quotation->branch_id, fn (Builder $query) => $query->where('branch_id', $quotation->branch_id))
                ->value('id');

            if (!$warehouseId) throw ValidationException::withMessages(['warehouse_id' => 'Please create an active warehouse before converting quotation to sales order.']);

            $order = $this->saveSalesOrder([
                'branch_id' => $quotation->branch_id, 'warehouse_id' => $warehouseId,
                'quotation_id' => $quotation->id, 'customer_id' => $quotation->customer_id, 'order_date' => now()->toDateString(),
                'expected_delivery_date' => null, 'sales_person_id' => $quotation->sales_person_id, 'order_status' => 'approved',
                'shipping' => $quotation->shipping_amount, 'remarks' => 'Converted from quotation ' . $quotation->quotation_number,
                'items' => $quotation->items->map(fn ($item) => ['product_id' => $item->product_id, 'product_variant_id' => $item->variant_id, 'batch_id' => $item->batch_id, 'unit_id' => $item->unit_id, 'description' => $item->description ?: $item->product?->name, 'ordered_quantity' => (float) $item->quantity, 'unit_price' => empty($item->gst_snapshot['tax_inclusive']) ? (float) $item->unit_price : round((float) $item->taxable_amount / (float) $item->quantity, 2), 'discount_amount' => empty($item->gst_snapshot['tax_inclusive']) ? (float) $item->discount : 0, 'gst_rate' => $item->gst_snapshot['gst_rate'] ?? 0])->all(),
            ]);
            $quotation->update(['status' => 'converted', 'converted_sales_order_id' => $order->id]);
            return $order;
        });
    }

    public function salesOrders(array $filters)
    {
        return $this->applyDocumentFilters(
            SalesOrder::query()->with(['customer', 'warehouse', 'items.product'])->where('business_id', AppController::businessId()),
            $filters,
            'order_number',
            'order_status',
            'order_date',
            'customer_id'
        )->latest('id')->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function saveSalesOrder(array $data, ?int $id = null): SalesOrder
    {
        return DB::transaction(function () use ($data, $id) {
            $businessId = AppController::businessId();
            $this->customer($data['customer_id']); $this->warehouse($data['warehouse_id'], $data['branch_id'] ?? null);
            $items = $this->calculateItems($data['items'], 'sales_order');
            unset($data['items']);
            $order = $id ? SalesOrder::query()->where('business_id', $businessId)->findOrFail($id) : new SalesOrder(['business_id' => $businessId, 'order_number' => $this->nextNumber('SO', SalesOrder::class, 'order_number'), 'created_by' => Auth::id()]);
            if (in_array($order->order_status, ['delivered', 'closed', 'cancelled'], true)) throw ValidationException::withMessages(['status' => 'Finalized sales order cannot be edited.']);
            $totals = $this->totals($items, null, 0, (float) ($data['shipping'] ?? 0));
            $order->fill(array_merge($data, ['subtotal' => $totals['subtotal'], 'tax' => $totals['cgst'] + $totals['sgst'] + $totals['igst'] + $totals['cess'], 'grand_total' => $totals['grand_total'], 'reservation_status' => $order->reservation_status ?: 'none', 'dispatch_status' => $order->dispatch_status ?: 'pending', 'invoice_status' => $order->invoice_status ?: 'not_invoiced']))->save();
            $order->items()->delete();
            $order->items()->createMany($items);
            if ($data['order_status'] === 'approved') $this->approveSalesOrder($order->id);
            return $order->fresh(['items.product', 'customer', 'warehouse']);
        });
    }

    public function approveSalesOrder(int $id): SalesOrder
    {
        return DB::transaction(function () use ($id) {
            $order = SalesOrder::query()->where('business_id', AppController::businessId())->with('items.product')->findOrFail($id);
            StockReservation::query()
                ->where('business_id', $order->business_id)
                ->where('reference_type', SalesOrder::class)
                ->where('reference_id', $order->id)
                ->where('status', 'active')
                ->update(['status' => 'released', 'released_quantity' => DB::raw('reserved_quantity')]);
            BackOrder::query()
                ->where('business_id', $order->business_id)
                ->where('source_type', SalesOrder::class)
                ->where('source_id', $order->id)
                ->where('status', 'open')
                ->update(['status' => 'closed']);
            $reserved = $partial = 0;
            foreach ($order->items as $item) {
                $qty = (float) $item->ordered_quantity - (float) $item->cancelled_quantity;
                $scope = ['business_id' => $order->business_id, 'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id, 'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id, 'batch_id' => $item->batch_id];
                $available = $this->stock->getAvailableToSell($scope, $order->id, true);
                $reserve = min($available, $qty);
                if ($reserve > 0) {
                    StockReservation::query()->create(['business_id' => $order->business_id, 'branch_id' => $order->branch_id, 'warehouse_id' => $order->warehouse_id, 'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id, 'batch_id' => $item->batch_id, 'reference_type' => SalesOrder::class, 'reference_id' => $order->id, 'reserved_quantity' => $reserve, 'status' => 'active', 'created_by' => Auth::id()]);
                    $item->update(['reserved_quantity' => $reserve]);
                    $reserved++;
                }
                if ($reserve < $qty) {
                    $partial++;
                    BackOrder::query()->create(['business_id' => $order->business_id, 'source_type' => SalesOrder::class, 'source_id' => $order->id, 'product_id' => $item->product_id, 'pending_quantity' => $qty - $reserve, 'expected_date' => $order->expected_delivery_date, 'priority' => 'normal']);
                }
            }
            $old = $order->order_status;
            $order->update(['order_status' => 'approved', 'reservation_status' => $reserved === 0 ? 'none' : ($partial ? 'partial' : 'reserved'), 'approved_by' => Auth::id(), 'approved_at' => now()]);
            $this->history('sales_order', $order->id, $old, 'approved', 'Sales order approved and reservation attempted');
            return $order->fresh(['items.product']);
        });
    }

    public function releaseSalesOrderReservation(int $id, ?string $reason = null): SalesOrder
    {
        return DB::transaction(function () use ($id, $reason) {
            $order = SalesOrder::query()->where('business_id', AppController::businessId())->with('items')->findOrFail($id);
            if (in_array($order->order_status, ['delivered', 'closed', 'cancelled'], true)) {
                throw ValidationException::withMessages(['status' => 'Finalized sales order reservation cannot be released.']);
            }

            StockReservation::query()
                ->where('business_id', $order->business_id)
                ->where('reference_type', SalesOrder::class)
                ->where('reference_id', $order->id)
                ->where('status', 'active')
                ->update(['status' => 'released', 'released_quantity' => DB::raw('reserved_quantity')]);

            foreach ($order->items as $item) {
                $item->update(['reserved_quantity' => 0]);
            }

            $order->update(['reservation_status' => 'released']);
            $this->history('sales_order', $order->id, $order->order_status, $order->order_status, $reason ?: 'Reservation released');

            return $order->fresh(['items.product', 'customer', 'warehouse']);
        });
    }

    public function createDeliveryChallanFromOrder(int $id, bool $dispatch = false): DeliveryChallan
    {
        return DB::transaction(function () use ($id, $dispatch) {
            $order = SalesOrder::query()
                ->where('business_id', AppController::businessId())
                ->with(['items.product', 'customer', 'warehouse'])
                ->findOrFail($id);

            if (in_array($order->order_status, ['draft', 'pending_approval', 'cancelled', 'delivered', 'closed'], true)) {
                throw ValidationException::withMessages(['status' => 'Only approved or partially delivered sales orders can be dispatched.']);
            }

            $items = [];
            foreach ($order->items as $item) {
                $pending = max(0, (float) $item->ordered_quantity - (float) $item->delivered_quantity - (float) $item->cancelled_quantity);
                $reserved = max(0, (float) $item->reserved_quantity - (float) $item->delivered_quantity);
                $qty = $reserved > 0 ? min($pending, $reserved) : $pending;
                if ($qty <= 0) continue;
                $items[] = [
                    'sales_order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'batch_id' => $item->batch_id,
                    'serial_id' => $item->serial_id ?? null,
                    'ordered_quantity' => $item->ordered_quantity,
                    'dispatch_quantity' => $qty,
                    'pending_quantity' => max(0, $pending - $qty),
                    'unit_cost' => $item->product ? (float) ($item->product->purchase_price ?? $item->unit_price ?? 0) : (float) ($item->unit_price ?? 0),
                    'warehouse_location' => null,
                ];
            }

            if (empty($items)) {
                throw ValidationException::withMessages(['items' => 'No pending reserved quantity is available for dispatch.']);
            }

            $challan = new DeliveryChallan([
                'business_id' => $order->business_id,
                'challan_number' => $this->nextNumber('DC', DeliveryChallan::class, 'challan_number'),
                'created_by' => Auth::id(),
            ]);
            $challan->fill([
                'branch_id' => $order->branch_id,
                'warehouse_id' => $order->warehouse_id,
                'customer_id' => $order->customer_id,
                'sales_order_id' => $order->id,
                'challan_date' => now()->toDateString(),
                'status' => 'draft',
                'dispatch_reference' => $order->order_number,
                'remarks' => 'Generated from reserved stock',
            ])->save();
            $challan->items()->createMany($items);

            if ($dispatch) {
                return $this->dispatchChallan($challan->id);
            }

            return $challan->fresh(['items.product', 'customer', 'warehouse', 'order']);
        });
    }

    public function deliveryChallans(array $filters)
    {
        return $this->applyDocumentFilters(
            DeliveryChallan::query()->with(['customer', 'order', 'warehouse', 'items.product'])->where('business_id', AppController::businessId()),
            $filters,
            'challan_number',
            'status',
            'challan_date',
            'customer_id',
            'customer'
        )->latest('id')->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function saveDeliveryChallan(array $data, ?int $id = null): DeliveryChallan
    {
        return DB::transaction(function () use ($data, $id) {
            $businessId = AppController::businessId();
            $this->customer($data['customer_id']); $this->warehouse($data['warehouse_id'], $data['branch_id'] ?? null);
            $items = $this->challanPacks($data['items']); unset($data['items']);
            $challan = $id ? DeliveryChallan::query()->where('business_id', $businessId)->lockForUpdate()->findOrFail($id) : new DeliveryChallan(['business_id' => $businessId, 'challan_number' => $this->nextNumber('DC', DeliveryChallan::class, 'challan_number'), 'created_by' => Auth::id()]);
            $sent = in_array($challan->status, ['dispatched', 'delivered'], true);
            if ($challan->status === 'cancelled') throw ValidationException::withMessages(['status' => 'A cancelled challan cannot be edited.']);
            if ($challan->billed_voucher_id) throw ValidationException::withMessages(['status' => 'A bill is already made from this challan. Edit the bill instead.']);
            if ($sent) {
                if ($challan->sales_order_id || $challan->items()->whereNotNull('serial_id')->exists()) throw ValidationException::withMessages(['status' => 'A sent challan made from a sales order or with serial numbers cannot be edited.']);
                // The goods as they were come back at the old date and warehouse; the changed goods go out below.
                app(StockDocumentService::class)->takeBack($challan, 'Challan edited');
                $data['status'] = $challan->status;
            }
            $before = $sent ? $challan->items()->with('product:id,name')->get()->map(fn ($item) => ($item->product->name ?? 'Item') . ' ' . (float) $item->dispatch_quantity)->implode(', ') : null;
            $challan->fill($data)->save();
            $challan->items()->delete();
            $challan->items()->createMany($items);
            if (in_array($data['status'], ['dispatched', 'delivered'], true)) $this->dispatchChallan($challan->id, $data['status'], $sent);
            $challan = $challan->fresh(['items.product', 'customer', 'warehouse']);
            if ($sent) {
                AuditLogger::record(['module_name' => 'delivery_challan', 'record_id' => $challan->id, 'action_type' => 'Challan Edited', 'changes' => [['field_name' => 'items', 'old_value' => $before,
                    'new_value' => $challan->items->map(fn ($item) => ($item->product->name ?? 'Item') . ' ' . (float) $item->dispatch_quantity)->implode(', ')]]]);
            }
            return $challan;
        });
    }

    /** Turns "3 packs of 500GM" into the stock quantity, from the pack sizes saved on the product. */
    private function challanPacks(array $items): array
    {
        foreach ($items as $index => &$item) {
            $chosen = $item['pack'] ?? null;
            unset($item['pack']);
            if (!$chosen) {
                continue;
            }
            $product = $this->productQuery()->findOrFail($item['product_id']);
            $pack = SalePacks::fixed($product->sale_packs, (float) $chosen['quantity'], (string) ($chosen['label'] ?? ''));
            if (!$pack) {
                throw ValidationException::withMessages(["items.$index.pack" => "This pack size of {$product->name} was changed or removed. Choose the size again."]);
            }
            $item['dispatch_quantity'] = round($pack['quantity'] * (int) $chosen['count'], 3);
            $item['package_snapshot'] = ['factor' => $pack['quantity'], 'count' => (int) $chosen['count'], 'price' => $pack['pack_price'],
                'label' => $pack['label'] ?: trim($pack['quantity'] . ' ' . $product->unit)];
        }

        return $items;
    }

    /** @param bool $again An edited challan whose old stock entry was just taken back. */
    public function dispatchChallan(int $id, string $status = 'dispatched', bool $again = false): DeliveryChallan
    {
        return DB::transaction(function () use ($id, $status, $again) {
            $challan = DeliveryChallan::query()->where('business_id', AppController::businessId())->with(['items', 'order.items'])->findOrFail($id);
            if (!$again && $this->stockPosted(DeliveryChallan::class, $challan->id)) return $challan;
            app(StockDocumentService::class)->confirmDocumentNotBilled($challan);
            foreach ($challan->items as $item) {
                if ($item->sales_order_item_id) {
                    $orderItem = $challan->order->items->firstWhere('id', $item->sales_order_item_id);
                    if ($orderItem && (float) $item->dispatch_quantity > ((float) $orderItem->ordered_quantity - (float) $orderItem->delivered_quantity - (float) $orderItem->cancelled_quantity)) throw ValidationException::withMessages(['dispatch_quantity' => 'Cannot over-deliver sales order item.']);
                }
                $this->stock->decreaseStock(['business_id' => $challan->business_id, 'branch_id' => $challan->branch_id, 'warehouse_id' => $challan->warehouse_id, 'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id, 'batch_id' => $item->batch_id, 'serial_id' => $item->serial_id, 'transaction_type' => 'delivery_challan', 'reference_type' => DeliveryChallan::class, 'reference_id' => $challan->id, 'quantity' => (float) $item->dispatch_quantity, 'unit_cost' => (float) $item->unit_cost, 'warehouse_location' => $item->warehouse_location, 'transaction_date' => $challan->challan_date, 'remarks' => 'Delivery challan ' . $challan->challan_number]);
                StockReservation::query()
                    ->where('business_id', $challan->business_id)
                    ->where('reference_type', SalesOrder::class)
                    ->where('reference_id', $challan->sales_order_id)
                    ->where('product_id', $item->product_id)
                    ->when($item->product_variant_id, fn (Builder $q) => $q->where('product_variant_id', $item->product_variant_id))
                    ->when($item->batch_id, fn (Builder $q) => $q->where('batch_id', $item->batch_id))
                    ->where('status', 'active')
                    ->limit(1)
                    ->increment('fulfilled_quantity', (float) $item->dispatch_quantity);
                if ($item->sales_order_item_id) $item->orderItem()->increment('delivered_quantity', (float) $item->dispatch_quantity);
            }
            if ($challan->order) $this->refreshSalesOrderFulfillment($challan->order);
            $challan->update(['status' => $status, 'dispatched_by' => Auth::id(), 'dispatched_at' => now(), 'delivered_by' => $status === 'delivered' ? Auth::id() : null, 'delivered_at' => $status === 'delivered' ? now() : null]);
            return $challan->fresh(['items.product']);
        });
    }

    public function requisitions(array $filters) { return $this->applyDocumentFilters(PurchaseRequisition::query()->with(['branch', 'items.product'])->where('business_id', AppController::businessId()), $filters, 'requisition_number', 'status', 'requisition_date')->latest('id')->paginate((int) ($filters['per_page'] ?? 20)); }

    public function saveRequisition(array $data, ?int $id = null): PurchaseRequisition
    {
        return DB::transaction(function () use ($data, $id) {
            $businessId = AppController::businessId();
            if (!empty($data['branch_id'])) $this->branch($data['branch_id']);
            $items = $data['items']; unset($data['items']);
            $req = $id ? PurchaseRequisition::query()->where('business_id', $businessId)->findOrFail($id) : new PurchaseRequisition(['business_id' => $businessId, 'requisition_number' => $this->nextNumber('PR', PurchaseRequisition::class, 'requisition_number'), 'created_by' => Auth::id()]);
            $req->fill($data)->save();
            $req->items()->delete(); $req->items()->createMany($items);
            if ($data['status'] === 'approved') $req->update(['approved_by' => Auth::id(), 'approved_at' => now()]);
            return $req->fresh(['items.product']);
        });
    }

    public function purchaseOrders(array $filters) { return $this->applyDocumentFilters(PurchaseOrder::query()->with(['supplier', 'branch', 'warehouse', 'requisition', 'items.product'])->where('business_id', AppController::businessId()), $filters, 'po_number', 'status', 'po_date', 'supplier_id')->latest('id')->paginate((int) ($filters['per_page'] ?? 20)); }

    public function savePurchaseOrder(array $data, ?int $id = null): PurchaseOrder
    {
        return DB::transaction(function () use ($data, $id) {
            $businessId = AppController::businessId();
            $this->supplier($data['supplier_id']); $this->warehouse($data['warehouse_id'], $data['branch_id'] ?? null);
            $items = $this->calculateItems($data['items'], 'purchase'); unset($data['items']);
            $requestedStatus = $data['status'] ?? 'draft';
            if ($requestedStatus === 'ordered') {
                $data['status'] = 'confirmed';
            }
            $po = $id ? PurchaseOrder::query()->where('business_id', $businessId)->findOrFail($id) : new PurchaseOrder(['business_id' => $businessId, 'po_number' => $this->nextNumber('PO', PurchaseOrder::class, 'po_number'), 'created_by' => Auth::id()]);
            $totals = $this->totals($items, null, 0, 0);
            $po->fill(array_merge($data, ['currency' => $data['currency'] ?? 'INR', 'subtotal' => $totals['subtotal'], 'taxable_amount' => $totals['taxable_amount'], 'tax_amount' => $totals['cgst'] + $totals['sgst'] + $totals['igst'] + $totals['cess'], 'grand_total' => $totals['grand_total']]))->save();
            $po->items()->delete(); $po->items()->createMany($items);
            if (!empty($data['purchase_requisition_id'])) {
                PurchaseRequisition::query()
                    ->where('business_id', $businessId)
                    ->where('id', $data['purchase_requisition_id'])
                    ->update(['status' => 'converted_to_po', 'converted_purchase_order_id' => $po->id]);
            }
            if (in_array($data['status'], ['approved', 'sent', 'confirmed'], true)) {
                $updates = ['approved_by' => Auth::id(), 'approved_at' => now()];
                if ($data['status'] === 'confirmed') {
                    $updates['confirmation_status'] = 'accepted';
                    if (Schema::hasColumn('purchase_orders', 'ordered_by')) $updates['ordered_by'] = Auth::id();
                    if (Schema::hasColumn('purchase_orders', 'ordered_at')) $updates['ordered_at'] = now();
                }
                $po->update($updates);
            }
            return $po->fresh(['items.product', 'supplier']);
        });
    }

    public function confirmPurchaseOrder(int $id, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($id, $data) {
            $po = PurchaseOrder::query()->where('business_id', AppController::businessId())->findOrFail($id);
            SupplierConfirmation::query()->create(['business_id' => $po->business_id, 'purchase_order_id' => $po->id, 'confirmation_status' => $data['confirmation_status'] ?? 'accepted', 'expected_delivery_date' => $data['expected_delivery_date'] ?? $po->expected_delivery_date, 'modified_items_json' => $data['items'] ?? null, 'remarks' => $data['remarks'] ?? null, 'created_by' => Auth::id()]);
            $po->update(['confirmation_status' => $data['confirmation_status'] ?? 'accepted', 'status' => ($data['confirmation_status'] ?? 'accepted') === 'accepted' ? 'confirmed' : 'sent']);
            return $po->fresh('items');
        });
    }

    public function goodsReceipts(array $filters) { return $this->applyDocumentFilters(GoodsReceipt::query()->with(['supplier', 'order', 'branch', 'warehouse', 'items.product', 'items.orderItem'])->where('business_id', AppController::businessId()), $filters, 'grn_number', 'status', 'receipt_date', 'supplier_id')->latest('id')->paginate((int) ($filters['per_page'] ?? 20)); }

    public function saveGoodsReceipt(array $data, ?int $id = null): GoodsReceipt
    {
        return DB::transaction(function () use ($data, $id) {
            $businessId = AppController::businessId();
            $this->supplier($data['supplier_id']); $this->warehouse($data['warehouse_id'], $data['branch_id'] ?? null);
            $order = null;
            if (!empty($data['purchase_order_id'])) {
                $order = PurchaseOrder::query()->where('business_id', $businessId)->with('items')->where('id', $data['purchase_order_id'])->firstOrFail();
                if ((int) $order->supplier_id !== (int) $data['supplier_id']
                    || (int) $order->warehouse_id !== (int) $data['warehouse_id']
                    || ((int) ($order->branch_id ?? 0) !== (int) ($data['branch_id'] ?? 0))) {
                    throw ValidationException::withMessages(['purchase_order_id' => 'GRN supplier, branch and warehouse must match the selected purchase order.']);
                }
            }
            $items = collect($data['items'])->map(function ($item) use ($data) {
                $location = $this->warehouseLocation($item['warehouse_location_id'] ?? null, $data['branch_id'] ?? null, $data['warehouse_id'] ?? null, false);
                return [
                'purchase_order_item_id' => $item['purchase_order_item_id'] ?? null,
                'product_id' => $item['product_id'],
                'product_variant_id' => $item['product_variant_id'] ?? null,
                'batch_id' => $item['batch_id'] ?? null,
                'serial_id' => $item['serial_id'] ?? null,
                'ordered_quantity' => $item['ordered_quantity'] ?? 0,
                'received_quantity' => $item['received_quantity'],
                'rejected_quantity' => $item['rejected_quantity'] ?? 0,
                'damaged_quantity' => $item['damaged_quantity'] ?? 0,
                'unit_cost' => $item['unit_cost'] ?? 0,
                'batch_number' => $item['batch_number'] ?? null,
                'manufacturing_date' => $item['manufacturing_date'] ?? null,
                'expiry_date' => $item['expiry_date'] ?? null,
                'qc_status' => $item['qc_status'] ?? 'pending',
                'warehouse_location' => $location ? $this->warehouseLocationLabel($location) : ($item['warehouse_location'] ?? null),
                'warehouse_location_id' => $location?->id,
                'remarks' => $item['remarks'] ?? null,
                ];
            })->all();
            if ($order) {
                $validItemIds = $order->items->pluck('id')->map(fn ($value) => (int) $value)->all();
                foreach ($items as $index => $item) {
                    if (empty($item['purchase_order_item_id']) || !in_array((int) $item['purchase_order_item_id'], $validItemIds, true)) {
                        throw ValidationException::withMessages(["items.$index.purchase_order_item_id" => 'GRN items must belong to the selected purchase order.']);
                    }
                }
            }
            unset($data['items']);
            $grn = $id ? GoodsReceipt::query()->where('business_id', $businessId)->findOrFail($id) : new GoodsReceipt(['business_id' => $businessId, 'grn_number' => $this->nextNumber('GRN', GoodsReceipt::class, 'grn_number'), 'created_by' => Auth::id()]);
            if (in_array($grn->status, ['received', 'cancelled'], true)) throw ValidationException::withMessages(['status' => 'Received GRN cannot be edited.']);
            $grn->fill($data)->save();
            $grn->items()->delete();
            if (!Schema::hasColumn('goods_receipt_items', 'warehouse_location_id')) {
                $items = collect($items)->map(function (array $item) {
                    unset($item['warehouse_location_id']);
                    return $item;
                })->all();
            }
            $grn->items()->createMany($items);
            if ($data['status'] === 'received') $this->receiveGoods($grn->id);
            return $grn->fresh(['items.product', 'supplier']);
        });
    }

    public function receiveGoods(int $id): GoodsReceipt
    {
        return DB::transaction(function () use ($id) {
            $grn = GoodsReceipt::query()->where('business_id', AppController::businessId())->with(['items', 'order.items'])->findOrFail($id);
            if ($this->stockPosted(GoodsReceipt::class, $grn->id)) return $grn;
            app(StockDocumentService::class)->confirmDocumentNotBilled($grn);
            foreach ($grn->items as $item) {
                $net = max(0, (float) $item->received_quantity - (float) $item->rejected_quantity - (float) $item->damaged_quantity);
                if ($item->purchase_order_item_id && $grn->order) {
                    $poItem = $grn->order->items->firstWhere('id', $item->purchase_order_item_id);
                    if ($poItem && (float) $item->received_quantity > ((float) $poItem->ordered_quantity - (float) $poItem->received_quantity)) throw ValidationException::withMessages(['received_quantity' => 'Received now cannot exceed pending purchase order quantity.']);
                }
                if ($net > 0) $this->stock->increaseStock(['business_id' => $grn->business_id, 'branch_id' => $grn->branch_id, 'warehouse_id' => $grn->warehouse_id, 'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id, 'batch_id' => $item->batch_id, 'serial_id' => $item->serial_id, 'transaction_type' => 'goods_receipt', 'reference_type' => GoodsReceipt::class, 'reference_id' => $grn->id, 'quantity' => $net, 'unit_cost' => (float) $item->unit_cost, 'warehouse_location' => $item->warehouse_location, 'warehouse_location_id' => $item->warehouse_location_id ?? null, 'transaction_date' => $grn->receipt_date, 'remarks' => 'GRN ' . $grn->grn_number]);
                if ($item->purchase_order_item_id) $item->orderItem()->increment('received_quantity', $net);
            }
            if ($grn->order) $this->refreshPurchaseOrderReceipt($grn->order);
            $grn->update(['status' => 'received', 'received_by' => Auth::id(), 'received_at' => now()]);
            return $grn->fresh(['items.product']);
        });
    }

    public function dashboard(): array
    {
        $businessId = AppController::businessId();
        return [
            'pending_quotations' => Quotation::query()->where('business_id', $businessId)->whereIn('status', ['draft', 'sent', 'viewed'])->count(),
            'quotation_value' => (float) Quotation::query()->where('business_id', $businessId)->whereIn('status', ['sent', 'accepted'])->sum('grand_total'),
            'pending_sales_orders' => SalesOrder::query()->where('business_id', $businessId)->whereIn('order_status', ['draft', 'pending_approval', 'approved', 'processing'])->count(),
            'pending_purchase_orders' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['draft', 'approved', 'sent', 'confirmed'])->count(),
            'pending_dispatch' => DeliveryChallan::query()->where('business_id', $businessId)->where('status', 'draft')->count(),
            'pending_goods_receipt' => GoodsReceipt::query()->where('business_id', $businessId)->where('status', 'draft')->count(),
            'pending_supplier_confirmation' => PurchaseOrder::query()->where('business_id', $businessId)->where('confirmation_status', 'pending')->count(),
            'pending_back_orders' => BackOrder::query()->where('business_id', $businessId)->where('status', 'open')->count(),
        ];
    }

    public function purchaseDashboard(): array
    {
        $businessId = AppController::businessId();
        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        $openStatuses = ['draft', 'approved', 'sent', 'confirmed', 'partially_received'];
        $recentPo = PurchaseOrder::query()->with('supplier')->where('business_id', $businessId)->latest('id')->limit(6)->get();
        $recentGrn = GoodsReceipt::query()->with('supplier')->where('business_id', $businessId)->latest('id')->limit(6)->get();

        return [
            'purchase_requisitions' => PurchaseRequisition::query()->where('business_id', $businessId)->count(),
            'requisitions_pending_approval' => PurchaseRequisition::query()->where('business_id', $businessId)->whereIn('status', ['submitted', 'pending_approval'])->count(),
            'open_purchase_orders' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', $openStatuses)->count(),
            'po_value' => (float) PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', $openStatuses)->sum('grand_total'),
            'grn_pending' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['confirmed', 'partially_received'])->whereIn('receipt_status', ['not_received', 'partial_received'])->count(),
            'partially_received_orders' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['partially_received', 'partial_received'])->count(),
            'goods_received_today' => GoodsReceipt::query()->where('business_id', $businessId)->where('status', 'received')->whereDate('receipt_date', $today)->count(),
            'purchase_value_this_month' => (float) PurchaseOrder::query()->where('business_id', $businessId)->whereDate('po_date', '>=', $monthStart)->sum('grand_total'),
            'supplier_pending_deliveries' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['confirmed', 'partially_received'])->distinct('supplier_id')->count('supplier_id'),
            'backordered_purchase_items' => PurchaseOrder::query()->where('business_id', $businessId)->whereHas('items', fn (Builder $q) => $q->whereColumn('received_quantity', '<', 'ordered_quantity'))->count(),
            'recent_activity' => $recentPo->map(fn (PurchaseOrder $po) => ['type' => 'PO', 'reference' => $po->po_number, 'supplier' => $po->supplier->supplier_name ?? $po->supplier->name ?? '-', 'date' => optional($po->po_date)->format('d M Y'), 'amount' => (float) $po->grand_total, 'status' => $po->status])
                ->merge($recentGrn->map(fn (GoodsReceipt $grn) => ['type' => 'GRN', 'reference' => $grn->grn_number, 'supplier' => $grn->supplier->supplier_name ?? $grn->supplier->name ?? '-', 'date' => optional($grn->receipt_date)->format('d M Y'), 'amount' => null, 'status' => $grn->status]))
                ->take(10)
                ->values(),
        ];
    }

    public function purchaseReports(): array
    {
        $businessId = AppController::businessId();

        return [
            'purchase_requisition_report' => PurchaseRequisition::query()->where('business_id', $businessId)->with(['branch', 'items.product'])->latest('id')->limit(100)->get(),
            'purchase_order_report' => PurchaseOrder::query()->where('business_id', $businessId)->with(['supplier', 'warehouse', 'items.product'])->latest('id')->limit(100)->get(),
            'pending_po_report' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['draft', 'approved', 'sent', 'confirmed', 'partially_received'])->with(['supplier', 'warehouse'])->latest('id')->limit(100)->get(),
            'grn_report' => GoodsReceipt::query()->where('business_id', $businessId)->with(['supplier', 'warehouse', 'items.product'])->latest('id')->limit(100)->get(),
            'pending_grn_report' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('receipt_status', ['not_received', 'partial_received'])->with(['supplier', 'warehouse', 'items.product'])->latest('id')->limit(100)->get(),
            'partial_receipt_report' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['partially_received', 'partial_received'])->with(['supplier', 'warehouse', 'items.product'])->latest('id')->limit(100)->get(),
            'supplier_purchase_report' => PurchaseOrder::query()->where('business_id', $businessId)->select('supplier_id', DB::raw('COUNT(*) as po_count'), DB::raw('SUM(grand_total) as purchase_value'))->groupBy('supplier_id')->with('supplier')->limit(100)->get(),
            'supplier_pending_delivery_report' => PurchaseOrder::query()->where('business_id', $businessId)->whereIn('status', ['confirmed', 'partially_received'])->with(['supplier', 'items.product'])->latest('id')->limit(100)->get(),
            'purchase_item_report' => PurchaseOrder::query()->where('business_id', $businessId)->with(['supplier', 'items.product'])->latest('id')->limit(100)->get()->flatMap(fn (PurchaseOrder $po) => $po->items->map(fn ($item) => ['po_number' => $po->po_number, 'supplier' => $po->supplier->supplier_name ?? $po->supplier->name ?? '-', 'product' => $item->product->name ?? '-', 'ordered' => (float) $item->ordered_quantity, 'received' => (float) $item->received_quantity, 'pending' => max(0, (float) $item->ordered_quantity - (float) $item->received_quantity), 'line_total' => (float) $item->line_total]))->values(),
            'warehouse_receipt_report' => GoodsReceipt::query()->where('business_id', $businessId)->with(['warehouse', 'items.product'])->latest('id')->limit(100)->get(),
            'purchase_tax_report' => PurchaseOrder::query()->where('business_id', $businessId)->select('po_number', 'po_date', 'taxable_amount', 'tax_amount', 'grand_total')->latest('id')->limit(100)->get(),
        ];
    }

    public function reports(): array
    {
        $businessId = AppController::businessId();
        $quotes = Quotation::query()->where('business_id', $businessId);
        $converted = (clone $quotes)->where('status', 'converted')->count();
        $totalQuotes = (clone $quotes)->count();
        $orders = SalesOrder::query()->where('business_id', $businessId);
        $delivered = (clone $orders)->whereIn('order_status', ['delivered', 'closed'])->count();
        $totalOrders = (clone $orders)->count();
        return [
            'quotation_report' => (clone $quotes)->latest('id')->limit(100)->get(),
            'sales_order_report' => (clone $orders)->latest('id')->limit(100)->get(),
            'purchase_order_report' => PurchaseOrder::query()->where('business_id', $businessId)->latest('id')->limit(100)->get(),
            'back_order_report' => BackOrder::query()->where('business_id', $businessId)->latest('id')->limit(100)->get(),
            'quotation_conversion_percent' => $totalQuotes ? round($converted / $totalQuotes * 100, 2) : 0,
            'order_fulfillment_percent' => $totalOrders ? round($delivered / $totalOrders * 100, 2) : 0,
        ];
    }

    private function calculateItems(array $rows, string $type): array
    {
        return collect($rows)->map(function ($row) use ($type) {
            $product = $this->product($row['product_id']);
            if ($type !== 'purchase' && $product->is_packing_material) {
                throw ValidationException::withMessages(['items' => 'Packing materials are for internal use.']);
            }
            $qty = (float) ($row['quantity'] ?? $row['ordered_quantity'] ?? 0);
            $rate = (float) ($row['unit_price'] ?? $row['purchase_rate'] ?? 0);
            $discount = (float) ($row['discount'] ?? $row['discount_amount'] ?? 0);
            $taxable = max(0, round($qty * $rate - $discount, 2));
            $gstRate = (float) ($row['gst_rate'] ?? $product->gst_rate ?? 0);
            $tax = round($taxable * $gstRate / 100, 2);
            $base = ['product_id' => $product->id, 'unit_id' => $row['unit_id'] ?? $product->unit_id ?? null, 'tax_snapshot' => ['gst_rate' => $gstRate], 'tax_amount' => $tax, 'line_total' => round($taxable + $tax, 2)];
            if ($type === 'purchase') {
                return [
                    'product_id' => $product->id,
                    'product_variant_id' => $row['product_variant_id'] ?? null,
                    'unit_id' => $row['unit_id'] ?? $product->unit_id ?? null,
                    'ordered_quantity' => $qty,
                    'purchase_rate' => $rate,
                    'discount_amount' => $discount,
                    'taxable_amount' => $taxable,
                    'tax_amount' => $tax,
                    'tax_snapshot' => ['gst_rate' => $gstRate],
                    'line_total' => round($taxable + $tax, 2),
                    'remarks' => $row['remarks'] ?? null,
                ];
            }
            // The rate is kept in tax_snapshot; sales_order_items has no gst_rate column.
            if ($type === 'sales_order') return array_merge(\Illuminate\Support\Arr::except($row, ['gst_rate']), $base, ['ordered_quantity' => $qty, 'unit_price' => $rate, 'discount_amount' => $discount]);
            return ['product_id' => $product->id, 'variant_id' => $row['variant_id'] ?? null, 'batch_id' => $row['batch_id'] ?? null, 'description' => $row['description'] ?? $product->name, 'quantity' => $qty, 'unit_id' => $row['unit_id'] ?? $product->unit_id ?? null, 'unit_price' => $rate, 'discount' => $discount, 'taxable_amount' => $taxable, 'gst_snapshot' => ['gst_rate' => $gstRate, 'tax_amount' => $tax], 'total' => round($taxable + $tax, 2)];
        })->all();
    }

    private function totals(array $items, ?string $discountType, float $discountValue, float $shipping): array
    {
        $subtotal = collect($items)->sum(fn ($i) => (float) (($i['ordered_quantity'] ?? 0) * ($i['unit_price'] ?? $i['purchase_rate'] ?? 0)));
        $lineDiscount = collect($items)->sum(fn ($i) => (float) ($i['discount_amount'] ?? $i['discount'] ?? 0));
        $tax = collect($items)->sum(fn ($i) => (float) ($i['tax_amount'] ?? ($i['gst_snapshot']['tax_amount'] ?? 0)));
        $discount = $lineDiscount + ($discountType === 'percentage' ? round($subtotal * min($discountValue, 100) / 100, 2) : min($subtotal, $discountValue));
        $grand = round($subtotal - $discount + $tax + $shipping, 2);
        return ['subtotal' => round($subtotal, 2), 'discount_amount' => round($discount, 2), 'taxable_amount' => round(max(0, $subtotal - $discount), 2), 'cgst' => round($tax / 2, 2), 'sgst' => round($tax / 2, 2), 'igst' => 0, 'cess' => 0, 'round_off' => round(round($grand) - $grand, 2), 'grand_total' => round($grand + (round($grand) - $grand), 2)];
    }

    private function refreshSalesOrderFulfillment(SalesOrder $order): void
    {
        $order->load('items');
        $total = $order->items->sum('ordered_quantity'); $delivered = $order->items->sum('delivered_quantity');
        $order->update(['dispatch_status' => $delivered <= 0 ? 'pending' : ($delivered >= $total ? 'completed' : 'partial'), 'order_status' => $delivered >= $total ? 'delivered' : 'partially_delivered']);
    }

    private function refreshPurchaseOrderReceipt(PurchaseOrder $po): void
    {
        $po->load('items');
        $total = $po->items->sum('ordered_quantity'); $received = $po->items->sum('received_quantity');
        $po->update(['receipt_status' => $received <= 0 ? 'not_received' : ($received >= $total ? 'received' : 'partial_received'), 'status' => $received >= $total ? 'fully_received' : 'partially_received']);
    }

    private function stockPosted(string $type, int $id): bool
    {
        return DB::table('stock_ledgers')->where('business_id', AppController::businessId())->where('reference_type', $type)->where('reference_id', $id)->exists();
    }

    private function productQuery(): Builder
    {
        $businessId = AppController::businessId();
        return Product::query()->where(function (Builder $q) use ($businessId) { $q->where('business_id', $businessId)->orWhere('company_id', $businessId); })->where('status', 'active');
    }
    private function customer(int $id): Customer { return Customer::query()->where('business_id', AppController::businessId())->where('status', 'active')->findOrFail($id); }
    private function supplier(int $id): Supplier { return Supplier::query()->where('business_id', AppController::businessId())->where('status', 'active')->findOrFail($id); }
    private function branch(int $id): Branch { return Branch::query()->where('business_id', AppController::businessId())->findOrFail($id); }
    private function warehouse(int $id, ?int $branchId = null): Warehouse { return Warehouse::query()->where('business_id', AppController::businessId())->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))->findOrFail($id); }
    private function warehouseLocation($id, ?int $branchId, ?int $warehouseId, bool $required): ?WarehouseLocation
    {
        if (!$id) {
            if ($required) throw ValidationException::withMessages(['warehouse_location_id' => 'Warehouse location is required.']);
            return null;
        }

        return WarehouseLocation::query()
            ->where('business_id', AppController::businessId())
            ->where('id', $id)
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->when($warehouseId, fn (Builder $q) => $q->where('warehouse_id', $warehouseId))
            ->where('status', 'active')
            ->firstOrFail();
    }
    private function warehouseLocationLabel(WarehouseLocation $location): string { return collect([$location->zone, $location->aisle, $location->rack, $location->shelf, $location->bin])->filter()->implode(' / ') ?: 'Location #' . $location->id; }
    private function product(int $id): Product { return $this->productQuery()->findOrFail($id); }
    private function nextNumber(string $prefix, string $model, string $column): string { $prefix .= '-' . date('Y') . '-'; $last = $model::query()->where('business_id', AppController::businessId())->where($column, 'like', $prefix . '%')->orderByDesc('id')->value($column); return $prefix . str_pad((string) ($last ? ((int) substr($last, strlen($prefix)) + 1) : 1), 5, '0', STR_PAD_LEFT); }
    private function history(string $type, int $id, ?string $old, string $new, ?string $remarks = null): void { OrderStatusHistory::query()->create(['business_id' => AppController::businessId(), 'document_type' => $type, 'document_id' => $id, 'old_status' => $old, 'new_status' => $new, 'remarks' => $remarks, 'created_by' => Auth::id()]); }
    private function notification(string $type, int $id, string $event, array $payload): void { OrderNotification::query()->create(['business_id' => AppController::businessId(), 'document_type' => $type, 'document_id' => $id, 'event_name' => $event, 'channel' => 'in_app', 'payload_json' => $payload]); }

    private function applyDocumentFilters(Builder $query, array $filters, string $numberColumn, string $statusColumn, string $dateColumn, ?string $partyColumn = null, ?string $partyRelation = null): Builder
    {
        $filters['q'] = $filters['q'] ?? $filters['search'] ?? null;

        return $query
            ->when($filters['q'] ?? null, function (Builder $builder, string $q) use ($numberColumn, $partyRelation) {
                $builder->where(function (Builder $search) use ($numberColumn, $partyRelation, $q) {
                    $search->where($numberColumn, 'like', '%' . $q . '%')
                        ->orWhereHas('items.product', fn (Builder $product) => $product->where('name', 'like', '%' . $q . '%')->orWhere('sku', 'like', '%' . $q . '%'))
                        ->when($partyRelation, fn (Builder $party) => $party->orWhereHas($partyRelation, fn (Builder $row) => $row->where('customer_name', 'like', '%' . $q . '%')->orWhere('mobile', 'like', '%' . $q . '%')));
                });
            })
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where($statusColumn, $status))
            ->when($filters['branch_id'] ?? null, fn (Builder $builder, int $branchId) => $builder->where('branch_id', $branchId))
            ->when($filters['warehouse_id'] ?? null, fn (Builder $builder, int $warehouseId) => $builder->where('warehouse_id', $warehouseId))
            ->when($partyColumn && ($filters[$partyColumn] ?? null), fn (Builder $builder, int $partyId) => $builder->where($partyColumn, $partyId))
            ->when($filters['date_from'] ?? null, fn (Builder $builder, string $date) => $builder->whereDate($dateColumn, '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $builder, string $date) => $builder->whereDate($dateColumn, '<=', $date));
    }
}
