<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariantItem;
use App\Models\SalesOrder;
use App\Models\SalesReturnVoucher;
use App\Models\SalesVoucher;
use App\Models\Warehouse;
use App\Support\DispatchDetails;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use App\Models\DeliveryChallan;

class SalesService
{
    private SalesCalculationService $calculator;
    private SalesInvoiceNumberService $numbers;
    private StockService $stock;
    private CustomerService $customers;

    private array $heldByEdit = [];
    private bool $editing = false;
    /** While a posted bill is re-saved: its own products and customer, allowed even if made inactive since (e.g. Tally-imported bills). */
    private array $keptByEdit = ['products' => [], 'customer' => null];

    public function __construct(SalesCalculationService $calculator, SalesInvoiceNumberService $numbers, StockService $stock, CustomerService $customers)
    {
        $this->calculator = $calculator;
        $this->numbers = $numbers;
        $this->stock = $stock;
        $this->customers = $customers;
    }

    public function list(array $filters = [])
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);
        $seeProfit = $this->mayHaveProfit();

        $query = SalesVoucher::query()
            ->with(['customer', 'branch', 'warehouse', 'salesperson', 'creator', 'items', 'payments.method'])
            ->when(!empty($filters['date_from']), fn (Builder $q) => $q->whereDate('invoice_date', '>=', $filters['date_from']))
            ->when(!empty($filters['date_to']), fn (Builder $q) => $q->whereDate('invoice_date', '<=', $filters['date_to']))
            ->when(($filters['date'] ?? null) === 'today', fn (Builder $q) => $q->whereDate('invoice_date', now()->toDateString()))
            ->when(!empty($filters['search']), function (Builder $q) use ($filters) {
                $like = '%' . $filters['search'] . '%';
                $q->where(fn (Builder $s) => $s->where('invoice_number', 'like', $like)
                    ->orWhere('voucher_number', 'like', $like)
                    ->orWhere('reference_number', 'like', $like)
                    ->orWhere('customer_name_snapshot', 'like', $like)
                    ->orWhere('customer_mobile_snapshot', 'like', $like)
                    ->orWhere('customer_gstin_snapshot', 'like', $like)
                    ->orWhereHas('customer', fn (Builder $c) => $c->where('customer_name', 'like', $like)->orWhere('mobile', 'like', $like)->orWhere('gstin', 'like', $like)->orWhere('customer_code', 'like', $like)));
            })
            ->when(!empty($filters['customer_id']), fn (Builder $q) => $q->where('customer_id', $filters['customer_id']))
            ->when(!empty($filters['warehouse_id']), fn (Builder $q) => $q->where('warehouse_id', $filters['warehouse_id']))
            ->when(!empty($filters['salesperson_id']), fn (Builder $q) => $q->where('salesperson_id', $filters['salesperson_id']))
            ->when(!empty($filters['sale_type']), fn (Builder $q) => $q->where('sale_type', $filters['sale_type']))
            ->when(!empty($filters['invoice_type']), fn (Builder $q) => $q->where('invoice_type', $filters['invoice_type']))
            ->when(($filters['payment_status'] ?? '') === 'due', fn (Builder $q) => $q->whereIn('status', ['approved', 'confirmed', 'posted', 'completed'])->where('balance_amount', '>', 0))
            ->when(!empty($filters['payment_status']) && $filters['payment_status'] !== 'due', fn (Builder $q) => str_contains((string) $filters['payment_status'], ',') ? $q->whereIn('payment_status', explode(',', (string) $filters['payment_status'])) : $q->where('payment_status', $filters['payment_status']))
            ->when(($filters['status'] ?? '') === 'posted', fn (Builder $q) => $q->whereIn('status', ['approved', 'confirmed', 'posted', 'completed']))
            ->when(!empty($filters['status']) && $filters['status'] !== 'posted', fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(!empty($filters['tax_type']), fn (Builder $q) => $q->where('tax_type', $filters['tax_type']))
            // Reversed bills stay out of the everyday lists; they are under "Reversed", or found by searching.
            ->when(empty($filters['status']) && empty($filters['search']), fn (Builder $q) => $q->where('status', '!=', 'reversed'))
            // Earlier versions of edited invoices are listed only under "Reversed".
            ->when(($filters['status'] ?? '') !== 'reversed', fn (Builder $q) => $q->where('voucher_number', 'not like', '%-R_%'));

        AppController::applyTenantScope($query, 'sales_vouchers');

        if (!empty($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }

        // Newest bill date first, then the highest number: bills brought in later keep their own place.
        return $query
            ->orderByDesc('invoice_date')
            ->orderByRaw('LENGTH(invoice_number) DESC')
            ->orderByDesc('invoice_number')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(function (SalesVoucher $voucher) use ($seeProfit) {
                if ($seeProfit) {
                    $voucher->setAttribute('profit', $this->billProfit($voucher));
                }

                return $voucher;
            });
    }

    /** Only people who may open Reports see what the goods cost. */
    private function mayHaveProfit(): bool
    {
        return AppController::canOpen('reports');
    }

    /** Sales value without GST minus the cost the goods left at. GST is not income. An estimate: returns are not taken off. */
    private function billProfit(SalesVoucher $voucher): float
    {
        $cost = $voucher->items->sum(fn ($item) => (float) ($item->getRawOriginal('cost_rate') ?? 0) * ((float) $item->quantity + (float) ($item->free_quantity ?? 0)));

        return round((float) $voucher->taxable_amount - $cost, 2);
    }

    /**
     * @param array|null $numbers Keep these voucher/invoice numbers (an edited invoice).
     * @param float|null $creditAllowance Balance this invoice already had; the credit limit is checked only if it grows.
     * @param float $settled Amount already received through receipt vouchers.
     */
    public function create(array $data, ?array $numbers = null, ?float $creditAllowance = null, float $settled = 0): SalesVoucher
    {
        $voucher = DB::transaction(function () use ($data, $numbers, $creditAllowance, $settled) {
            $businessId = AppController::businessId();
            $submission = $numbers === null ? ($data['submission_key'] ?? null) : null;
            if ($submission && Auth::id()) {
                Auth::user()->newQuery()->whereKey(Auth::id())->lockForUpdate()->firstOrFail();
                $existing = SalesVoucher::query()->where('business_id', $businessId)
                    ->where('created_by', Auth::id())->where('submission_key', $submission)->lockForUpdate()->first();
                if ($existing) {
                    return $existing;
                }
            }
            $this->prepareCustomer($data);
            $this->prepareItems($businessId, $data);
            $this->validateOwnership($businessId, $data);
            $totals = $this->calculator->calculateVoucherTotals($data);
            $this->calculator->validateSaleTotals($totals);
            $balance = round((float) $totals['balance_amount'] - $settled, 2);
            if ($creditAllowance === null || $balance > $creditAllowance + 0.004) {
                $this->validateCreditLimit($businessId, $data, array_merge($totals, ['balance_amount' => $balance]));
            }
            $numbers ??= $this->numbers->next($businessId, $data['branch_id'] ?? null, $data['invoice_date'] ?? null);
            $status = $data['status'];

            $voucher = SalesVoucher::query()->create($this->voucherAttributes($businessId, $data, $totals, array_merge($numbers, [
                'status' => in_array($status, ['draft', 'hold'], true) ? $status : 'draft',
                'created_by' => Auth::id(),
                'submission_key' => $submission,
            ])));

            $this->syncItems($voucher, $totals['items']);
            $this->syncPayments($voucher, $data['payments'] ?? []);

            if (in_array($status, ['confirmed', 'approved'], true)) {
                $voucher = $this->post($voucher, $status);
            }

            AuditLogger::record([
                'module_name' => 'Sales',
                'record_id' => $voucher->id,
                'action_type' => 'Create',
                'business_id' => $businessId,
                'summary' => 'Sales voucher created',
            ]);

            return $voucher;
        });

        return $this->submissionResult($voucher);
    }

    public function update(SalesVoucher $voucher, array $data): SalesVoucher
    {
        $voucher = DB::transaction(function () use ($voucher, $data) {
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            $this->assertBusiness($voucher);

            if ($voucher->completion_key && $voucher->completion_key === ($data['submission_key'] ?? null)) {
                return $voucher;
            }

            // A cancelled invoice was never posted; the controller lets only an admin reopen it.
            if (!in_array($voucher->status, ['draft', 'hold', 'cancelled'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft or held sales can be edited.']);
            }

            $businessId = AppController::businessId();
            $this->prepareCustomer($data);
            $this->prepareItems($businessId, $data);
            $this->validateOwnership($businessId, $data, $voucher->id);
            $totals = $this->calculator->calculateVoucherTotals($data);
            $this->calculator->validateSaleTotals($totals);
            $this->validateCreditLimit($businessId, $data, $totals, $voucher->id);
            $status = $data['status'];

            $voucher->update($this->voucherAttributes($businessId, $data, $totals, [
                'status' => in_array($status, ['draft', 'hold'], true) ? $status : 'draft',
                'completion_key' => in_array($status, ['approved', 'confirmed'], true) ? ($data['submission_key'] ?? null) : null,
            ]));
            $voucher->items()->delete();
            $voucher->payments()->delete();
            $this->syncItems($voucher, $totals['items']);
            $this->syncPayments($voucher, $data['payments'] ?? []);

            if (in_array($status, ['confirmed', 'approved'], true)) {
                return $this->post($voucher, $status);
            }

            return $voucher;
        });

        return $this->submissionResult($voucher);
    }

    /**
     * Edit a posted (or reversed) invoice in one step, keeping its invoice number. The old posting is reversed, the old
     * row is archived as "<no>-R<n>" and the corrected invoice is posted again. Any failure rolls everything back.
     * Receipts, the share link and shared copies move to the corrected invoice.
     */
    public function updatePosted(SalesVoucher $voucher, array $data, bool $isAdmin): SalesVoucher
    {
        return DB::transaction(function () use ($voucher, $data, $isAdmin) {
            $this->assertBusiness($voucher);
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            $edits = app(VoucherEditService::class);
            $wasPosted = in_array($voucher->status, ['confirmed', 'approved'], true);

            if (!$wasPosted && $voucher->status !== 'reversed') {
                throw ValidationException::withMessages(['status' => 'This invoice cannot be edited.']);
            }
            if (!$wasPosted) {
                $edits->assertAdmin($isAdmin, 'Only an admin can edit a reversed invoice.');
                $this->assertNotReplaced($voucher);
            }
            $edits->assertNotArchived($voucher->voucher_number);
            if (!in_array($data['status'], ['confirmed', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'A posted invoice is saved as posted. Use Save Changes.']);
            }
            if (Schema::hasTable('sales_return_vouchers') && DB::table('sales_return_vouchers')->where('business_id', $voucher->business_id)->where('sales_voucher_id', $voucher->id)->whereNotIn('status', ['cancelled', 'reversed'])->exists()) {
                throw ValidationException::withMessages(['status' => 'A sales return exists for this invoice. Cancel or reverse that return first, then edit the invoice.']);
            }

            $settled = $edits->settledAmount($voucher->business_id, SalesVoucher::class, $voucher->id);
            if ($settled > 0) {
                $edits->assertAdmin($isAdmin, 'A receipt is recorded against this invoice. Only an admin can edit it.');
            }

            $this->prepareCustomer($data);
            $this->prepareItems((int) $voucher->business_id, $data);
            $totals = $this->calculator->calculateVoucherTotals($data);
            if ($settled > 0) {
                if ((int) ($data['customer_id'] ?? 0) !== (int) $voucher->customer_id) {
                    throw ValidationException::withMessages(['customer_id' => 'Money has been received from this customer against the invoice, so the customer cannot be changed. Reverse the receipt first.']);
                }
                if ($data['sale_type'] !== 'credit') {
                    throw ValidationException::withMessages(['sale_type' => 'Keep this invoice as Credit: a receipt is recorded against it.']);
                }
                $received = round((float) collect($data['payments'] ?? [])->sum('amount') + $settled, 2);
                // Up to Rs 1 is a round-off difference (imported bills); it stays as the customer's advance in the ledger.
                if ($received > (float) $totals['grand_total'] + VoucherEditService::ROUND_OFF_TOLERANCE) {
                    throw ValidationException::withMessages(['payments' => 'Rs. ' . number_format($received, 2) . ' is received on this invoice, more than the new total of Rs. ' . number_format((float) $totals['grand_total'], 2) . '. Reverse the receipt first or correct the items.']);
                }
            }

            $before = $voucher->replicate(['public_token']);
            $oldItems = $voucher->items()->get();
            $share = $voucher->only(['public_token', 'public_share_enabled', 'public_token_created_at']);
            $numbers = $voucher->only(['voucher_number', 'invoice_number']);

            if ($wasPosted) {
                $this->editing = true;
                try {
                    $this->reverse($voucher, 'Edited: ' . $numbers['invoice_number']);
                } finally {
                    $this->editing = false;
                }
                $voucher->refresh();
            }
            $suffix = $edits->archiveSuffix(SalesVoucher::class, $voucher->business_id, 'voucher_number', $numbers['voucher_number']);
            $voucher->forceFill([
                'voucher_number' => $numbers['voucher_number'] . $suffix, 'invoice_number' => $numbers['invoice_number'] . $suffix,
                'public_token' => null, 'public_share_enabled' => false,
            ])->save();

            $this->keptByEdit = ['products' => $oldItems->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->all(), 'customer' => $before->customer_id];
            try {
                $new = $this->create(array_merge($data, ['status' => 'draft']), $numbers, $wasPosted ? (float) $before->balance_amount : null, $settled);
            } finally {
                $this->keptByEdit = ['products' => [], 'customer' => null];
            }
            // The e-Way Bill made for this invoice stays with the corrected invoice.
            $new->forceFill($share + ['created_by' => $before->created_by] + $before->only(DispatchDetails::EWAY_FIELDS))->save();
            // The goods left at their old cost; editing the bill must not change past profit.
            foreach ($new->items as $item) {
                $old = $oldItems->first(fn ($o) => $o->product_id === $item->product_id && $o->product_variant_id === $item->product_variant_id && $o->batch_id === $item->batch_id);
                if ($old && $old->cost_rate !== null) {
                    $item->update(['cost_rate' => $old->cost_rate]);
                }
            }
            $edits->moveSaleReferences($voucher->id, $new->id);

            // Quantities this invoice already holds may be saved again even if stock has since gone short.
            $this->heldByEdit = $wasPosted ? $this->quantitiesByStockKey($before, $oldItems) : [];
            try {
                $new = $this->post($new->fresh(), $before->status === 'confirmed' ? 'confirmed' : 'approved');
            } finally {
                $this->heldByEdit = [];
            }

            if ($settled > 0) {
                $edits->applySettlement($new, SalesVoucher::class, $voucher->id, $settled);
            }

            AuditLogger::record([
                'module_name' => 'Sales', 'record_id' => $new->id, 'action_type' => 'Update', 'business_id' => $new->business_id,
                'summary' => "Invoice {$numbers['invoice_number']} edited (previous version archived as {$voucher->invoice_number})",
            ]);

            return $this->fresh($new);
        });
    }

    /** Dispatch details and e-Way Bill number only; the invoice's amounts, stock and accounts are not touched. */
    public function updateDispatch(SalesVoucher $voucher, array $data): SalesVoucher
    {
        return DB::transaction(function () use ($voucher, $data) {
            $this->assertBusiness($voucher);
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($voucher->status === 'cancelled' || preg_match('/-R\d+$/', (string) $voucher->voucher_number)) {
                throw ValidationException::withMessages(['status' => 'This invoice is cancelled or an old version; its dispatch details cannot change.']);
            }
            $voucher->forceFill(DispatchDetails::clean($data, [...DispatchDetails::FIELDS, ...DispatchDetails::EWAY_FIELDS]))->save();

            AuditLogger::record([
                'module_name' => 'Sales', 'record_id' => $voucher->id, 'action_type' => 'Update', 'business_id' => $voucher->business_id,
                'summary' => 'Dispatch details' . ($voucher->eway_bill_no ? ' / e-Way Bill ' . $voucher->eway_bill_no : '') . ' saved for ' . $voucher->invoice_number,
            ]);

            return $this->fresh($voucher);
        });
    }

    /** An invoice reversed the old way may already have a replacement; editing the original would bill twice. */
    private function assertNotReplaced(SalesVoucher $voucher): void
    {
        $replacement = SalesVoucher::query()->where('business_id', $voucher->business_id)->where('id', '!=', $voucher->id)
            ->whereNotIn('status', ['cancelled', 'reversed'])
            ->where('remarks', 'like', '%Revised from ' . $voucher->invoice_number . '%')->get(['invoice_number', 'remarks'])
            ->first(fn ($row) => (bool) preg_match('/Revised from ' . preg_quote($voucher->invoice_number, '/') . '(?=$|\s|\|)/', (string) $row->remarks));

        if ($replacement) {
            throw ValidationException::withMessages(['status' => "This invoice was already re-made as {$replacement->invoice_number}. Edit that invoice instead."]);
        }
    }

    private function stockKey(SalesVoucher $voucher, $item): string
    {
        return implode(':', [$voucher->branch_id, $voucher->warehouse_id, $item->product_id, $item->product_variant_id]);
    }

    private function quantitiesByStockKey(SalesVoucher $voucher, $items): array
    {
        $totals = [];
        foreach ($items as $item) {
            $key = $this->stockKey($voucher, $item);
            $totals[$key] = ($totals[$key] ?? 0) + (float) $item->quantity + (float) $item->free_quantity;
        }

        return $totals;
    }

    public function draftFromChallan(int $challanId): SalesVoucher
    {
        return DB::transaction(function () use ($challanId) {
            $documents = app(StockDocumentService::class);
            $challan = $documents->billable(DeliveryChallan::class, $challanId);
            $challan->load(['items.product', 'items.orderItem', 'customer', 'warehouse']);

            if ($challan->items->contains(fn ($item) => $item->serial_id)) {
                throw ValidationException::withMessages(['document' => 'This challan has serial-numbered goods; bill them from POS Billing after checking the serials.']);
            }

            $customer = $challan->customer;
            $walkIn = !$customer || $customer->customer_type === 'walk_in';
            $branchState = DB::table('companies')->where('id', $challan->business_id)->value('state');
            $stateId = $branchState ? DB::table('states')->where('name', $branchState)->value('id') : null;

            $voucher = $this->create([
                'branch_id' => $challan->branch_id ?: $challan->warehouse->branch_id, 'warehouse_id' => $challan->warehouse_id,
                'customer_id' => $challan->customer_id, 'invoice_date' => now()->toDateString(),
                'sale_type' => $walkIn ? 'cash' : 'credit', 'invoice_type' => $customer?->gstin ? 'tax_invoice' : 'retail_invoice',
                'tax_type' => $stateId && $customer?->state_id && (int) $customer->state_id !== (int) $stateId ? 'interstate' : 'intrastate',
                'status' => 'draft', 'remarks' => 'Delivery challan ' . $challan->challan_number,
                // The goods went on this challan; its transport details go on the invoice.
                'delivery_note_no' => $challan->challan_number, 'dispatch_doc_no' => mb_substr((string) $challan->dispatch_reference, 0, 100),
                'carrier_name' => mb_substr((string) $challan->transporter_name, 0, 120), 'vehicle_no' => mb_substr((string) $challan->vehicle_number, 0, 20),
                'items' => $challan->items->map(fn ($item) => [
                    'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id, 'batch_id' => $item->batch_id,
                    'quantity' => (float) $item->dispatch_quantity,
                    'selling_rate' => (float) ($item->orderItem?->unit_price ?: $item->product->selling_price ?: $item->product->sale_price),
                    'gst_rate' => (float) $item->product->gst_rate, 'cess_rate' => (float) $item->product->cess_rate,
                    'tax_inclusive' => (bool) $item->product->tax_inclusive,
                    'remarks' => $item->remarks ?: null,
                ] + $this->challanPack($item))->all(),
                'payments' => [],
            ]);
            $documents->attach($voucher, DeliveryChallan::class, $challan->id);

            return $this->fresh($voucher);
        });
    }

    /** Goods sent in packs are billed at the pack's price now. A pack no longer on the product is billed by its quantity. */
    private function challanPack($item): array
    {
        $sent = $item->package_snapshot;
        $pack = empty($sent['factor']) ? null : \App\Support\SalePacks::fixed($item->product->sale_packs, (float) $sent['factor'], (string) $sent['label'])
            ?? \App\Support\SalePacks::fixed($item->product->sale_packs, (float) $sent['factor'], '');

        return $pack ? ['mrp' => $pack['mrp'] ?? null, 'pack_snapshot' => ['factor' => $pack['quantity'], 'count' => (int) $sent['count'], 'price' => $pack['pack_price'], 'label' => $sent['label']]] : [];
    }

    public function duplicate(SalesVoucher $voucher): SalesVoucher
    {
        return DB::transaction(function () use ($voucher) {
            $this->assertBusiness($voucher);
            $numbers = $this->numbers->next($voucher->business_id, $voucher->branch_id);
            $copy = $voucher->replicate();
            $copy->voucher_number = $numbers['voucher_number'];
            $copy->invoice_number = $numbers['invoice_number'];
            $copy->status = 'draft';
            $copy->submission_key = null;
            $copy->completion_key = null;
            $copy->packing_override_reason = null;
            // A copy is a new consignment: it needs its own e-Way Bill.
            foreach (DispatchDetails::EWAY_FIELDS as $field) {
                $copy->{$field} = null;
            }
            $copy->paid_amount = 0;
            $copy->balance_amount = $voucher->grand_total;
            $copy->change_returned = 0;
            $copy->payment_status = 'unpaid';
            $copy->approved_by = null;
            $copy->approved_at = null;
            $copy->cancelled_by = null;
            $copy->cancelled_at = null;
            $copy->created_by = Auth::id();
            $copy->save();

            foreach ($voucher->items as $item) {
                // Without the loaded product/batch: they are not columns of sales_items.
                $copy->items()->create($item->withoutRelations()->replicate()->toArray());
            }

            return $this->fresh($copy);
        });
    }

    public function post(SalesVoucher $voucher, string $status = 'approved'): SalesVoucher
    {
        $voucher = DB::transaction(function () use ($voucher, $status) {
            $this->assertBusiness($voucher);
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if (in_array($voucher->status, ['approved', 'confirmed'], true)) {
                return $voucher;
            }
            if (!in_array($voucher->status, ['draft', 'hold'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft or held invoices can be posted.']);
            }
            if ($this->hasStockPosting($voucher)) {
                return $voucher;
            }

            // Serialize stock consumers and take a current read of each product's configuration.
            $voucher->setRelation('items', $voucher->items()->lockForUpdate()->get());
            $products = Product::query()->whereIn('id', $voucher->items->pluck('product_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($voucher->items as $item) {
                $item->setRelation('product', $products->get($item->product_id));
            }
            app(PackingService::class)->consume($voucher);
            // Goods already sent on a challan come back first, then leave again on the bill.
            $documents = app(StockDocumentService::class);
            $documents->beforePosting($voucher);
            $documents->release($voucher);
            $needed = $this->heldByEdit ? $this->quantitiesByStockKey($voucher, $voucher->items) : [];

            foreach ($voucher->items as $index => $item) {
                if ($item->product->product_type === 'service' || $item->product->item_type === 'non_stock' || !(bool) ($item->product->track_inventory ?? true)) {
                    continue;
                }

                $quantity = (float) $item->quantity + (float) $item->free_quantity;
                $scope = [
                    'business_id' => $voucher->business_id,
                    'branch_id' => $voucher->branch_id,
                    'warehouse_id' => $voucher->warehouse_id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'batch_id' => $item->batch_id,
                ];
                if (VoucherSerialService::tracked($item->product)) {
                    app(VoucherSerialService::class)->sell($voucher, $item, "items.$index.serials");
                    $this->consumeCustomerReservations($voucher, $item, $quantity);
                    continue;
                }
                if ($item->batch_id || $item->product->batch_required || in_array($item->product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true)) {
                    $allocations = app(SalesBatchAllocator::class)->allocate($scope, $quantity, true, fn ($batchScope) => $this->customerReservedQuantity($voucher, $batchScope, true));
                    foreach ($allocations as $allocation) {
                        $batchScope = array_merge($scope, ['batch_id' => $allocation['batch_id']]);
                        $this->stock->decreaseStock(array_merge($batchScope, [
                            'transaction_type' => 'sale',
                            'reference_type' => SalesVoucher::class,
                            'reference_id' => $voucher->id,
                            'quantity' => $allocation['quantity'],
                            'unit_cost' => $this->stock->getAverageCost($batchScope),
                            'transaction_date' => $voucher->invoice_date,
                            'remarks' => 'Sale ' . $voucher->invoice_number . ' item ' . $item->id,
                        ]));
                    }
                    foreach ($allocations as $allocation) {
                        $allocatedItem = clone $item;
                        $allocatedItem->batch_id = $allocation['batch_id'];
                        $this->consumeCustomerReservations($voucher, $allocatedItem, $allocation['quantity']);
                    }
                    $item->update(['batch_allocations' => $allocations]);
                    continue;
                }
                $key = $this->stockKey($voucher, $item);
                $alreadyHeld = isset($this->heldByEdit[$key]) && $needed[$key] <= $this->heldByEdit[$key] + 0.0005;
                if (!$alreadyHeld) {
                    $customerReserved = $this->customerReservedQuantity($voucher, $scope, true);
                    $this->stock->validateAvailableToSell($scope, max(0, $quantity - $customerReserved), null, true);
                }
                $this->stock->decreaseStock([
                    'allow_shortfall' => $alreadyHeld,
                    'business_id' => $voucher->business_id,
                    'branch_id' => $voucher->branch_id,
                    'warehouse_id' => $voucher->warehouse_id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'batch_id' => $item->batch_id,
                    'transaction_type' => 'sale',
                    'reference_type' => SalesVoucher::class,
                    'reference_id' => $voucher->id,
                    'quantity' => $quantity,
                    'unit_cost' => $item->cost_rate ?: $this->stock->getAverageCost([
                        'business_id' => $voucher->business_id,
                        'branch_id' => $voucher->branch_id,
                        'warehouse_id' => $voucher->warehouse_id,
                        'product_id' => $item->product_id,
                        'product_variant_id' => $item->product_variant_id,
                        'batch_id' => $item->batch_id,
                    ]),
                    'transaction_date' => $voucher->invoice_date,
                    'remarks' => 'Sale ' . $voucher->invoice_number,
                ]);
                $this->consumeCustomerReservations($voucher, $item, $quantity);
            }

            $voucher->update([
                'status' => $status === 'confirmed' ? 'confirmed' : 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            if (\Illuminate\Support\Facades\Schema::hasTable('journal_vouchers')) {
                app(AccountingPostingService::class)->postSalesVoucher($voucher->fresh(['items']));
            }

            return $voucher;
        });

        return $this->submissionResult($voucher);
    }

    public function hold(SalesVoucher $voucher): SalesVoucher
    {
        return DB::transaction(function () use ($voucher) {
            $this->assertBusiness($voucher);
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if (!in_array($voucher->status, ['draft', 'hold'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft invoices can be held.']);
            }

            $voucher->update(['status' => 'hold']);

            return $this->fresh($voucher);
        });
    }

    public function addPayment(SalesVoucher $voucher, array $payment): SalesVoucher
    {
        return DB::transaction(function () use ($voucher, $payment) {
            $this->assertBusiness($voucher);

            if (!in_array($voucher->status, ['confirmed', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'Payments can be added only after posting the invoice.']);
            }

            PaymentMethod::query()
                ->where('id', $payment['payment_method_id'])
                ->where(function (Builder $q) use ($voucher) {
                    $q->whereNull('business_id')->orWhere('business_id', $voucher->business_id);
                })
                ->firstOrFail();

            $amount = (float) $payment['amount'];
            if ($amount > (float) $voucher->balance_amount) {
                throw ValidationException::withMessages(['amount' => 'Payment cannot exceed the invoice balance.']);
            }

            $voucher->payments()->create([
                'business_id' => $voucher->business_id,
                'payment_method_id' => $payment['payment_method_id'],
                'amount' => $amount,
                'reference_number' => $payment['reference_number'] ?? null,
                'payment_date' => $payment['payment_date'] ?? now()->toDateString(),
                'notes' => $payment['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            $paid = round((float) $voucher->payments()->sum('amount'), 2);
            $creditNote = SalesReturnVoucher::invoiceAdjustmentTotal($voucher->business_id, $voucher->id);
            $balance = round(max(0, (float) $voucher->grand_total - $paid - $creditNote), 2);
            $voucher->update([
                'paid_amount' => min($paid, (float) $voucher->grand_total),
                'balance_amount' => $balance,
                'change_returned' => round(max(0, $paid - (float) $voucher->grand_total), 2),
                'payment_status' => $balance <= 0 && $creditNote > 0 ? 'paid' : ($paid <= 0 ? 'unpaid' : ($paid >= (float) $voucher->grand_total ? 'paid' : 'partial')),
            ]);

            return $this->fresh($voucher);
        });
    }

    public function cancel(SalesVoucher $voucher, ?string $reason = null): SalesVoucher
    {
        return DB::transaction(function () use ($voucher, $reason) {
            $this->assertBusiness($voucher);
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if (!in_array($voucher->status, ['draft', 'hold'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft or held invoices can be cancelled.']);
            }

            $voucher->update([
                'status' => 'cancelled',
                'cancelled_by' => Auth::id(),
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);
            app(StockDocumentService::class)->unlink(\App\Models\DeliveryChallan::class, $voucher->id);

            return $this->fresh($voucher);
        });
    }

    public function reverse(SalesVoucher $voucher, ?string $remarks = null): SalesVoucher
    {
        return DB::transaction(function () use ($voucher, $remarks) {
            $this->assertBusiness($voucher);
            $voucher = SalesVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if (!in_array($voucher->status, ['confirmed', 'approved'], true)) {
                throw ValidationException::withMessages(['status' => 'Only posted invoices can be reversed.']);
            }

            if ($voucher->items()->whereNotNull('serials')->get()->contains(fn ($item) => count($item->serials ?? []) > 0)) {
                throw ValidationException::withMessages(['serials' => 'Serial-tracked sales require a controlled serial return; invoice reversal is not supported.']);
            }
            if (SalesReturnVoucher::query()->where('business_id', $voucher->business_id)
                ->where('sales_voucher_id', $voucher->id)->whereIn('status', ['confirmed', 'approved'])
                ->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['status' => 'Reverse posted returns before reversing this invoice.']);
            }
            $this->stock->reverseTransaction(SalesVoucher::class, $voucher->id, $remarks ?: 'Sales reversal');
            if (\Illuminate\Support\Facades\Schema::hasTable('journal_vouchers')) {
                app(AccountingPostingService::class)->reverseSourceJournals(SalesVoucher::class, $voucher->id, $remarks ?: 'Sales reversal');
            }
            $voucher->update(['status' => 'reversed']);
            if (!$this->editing) {
                app(StockDocumentService::class)->restore($voucher);
            }

            return $this->fresh($voucher);
        });
    }

    /** Edit a posted invoice: reverse it (stock + accounts) and return an editable draft copy with the same items. */
    public function revise(SalesVoucher $voucher, ?string $remarks = null): SalesVoucher
    {
        return DB::transaction(function () use ($voucher, $remarks) {
            $original = $voucher->invoice_number;
            $this->reverse($voucher, $remarks ?: 'Edited: reversed for correction');
            $copy = $this->duplicate($voucher->fresh());
            $copy->update(['remarks' => trim(($copy->remarks ? $copy->remarks . ' | ' : '') . 'Revised from ' . $original)]);

            return $this->fresh($copy);
        });
    }

    public function references(): array
    {
        $businessId = AppController::businessId();
        $this->customers->defaultWalkIn();

        return [
            'customers' => Customer::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('customer_name')->limit(5000)->get(),
            'branches' => Branch::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'name', 'code']),
            'warehouses' => Warehouse::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('name')->get(['id', 'branch_id', 'name', 'code']),
            'units' => \App\Models\Unit::query()->where('status', 'active')->orderBy('code')->get(['id', 'code']),
            'payment_methods' => PaymentMethod::query()->where(function (Builder $q) use ($businessId) {
                $q->whereNull('business_id')->orWhere('business_id', $businessId);
            })->where('status', 'active')->orderBy('name')->get(['id', 'name', 'type']),
        ];
    }

    public function searchProducts(string $search, array $scope = [])
    {
        $businessId = AppController::businessId();
        $branchId = $scope['branch_id'] ?? null;
        $warehouseId = $scope['warehouse_id'] ?? null;
        $priceType = $scope['price_type'] ?? 'retail';

        return Product::query()
            ->with(['packingRules.material.unit', 'barcodes', 'variantItems', 'images', 'unit', 'batches' => fn ($q) => $q->where('status', 'active')->where(fn ($query) => $query->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', now()->toDateString()))->orderByRaw('expiry_date IS NULL')->orderBy('expiry_date')->orderBy('id')])
            ->where(function (Builder $q) use ($businessId) {
                $q->where('business_id', $businessId)->orWhere('company_id', $businessId);
            })
            ->where('status', 'active')
            ->where('is_packing_material', false)
            ->where(function (Builder $q) use ($search) {
                $like = '%' . $search . '%';
                $q->where('name', 'like', $like)
                    ->orWhere('short_name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('primary_barcode', 'like', $like)
                    ->orWhere('hsn_code', 'like', $like)
                    ->orWhere('hsn', 'like', $like)
                    ->orWhereHas('barcodes', fn (Builder $b) => $b->where('barcode', 'like', $like));
                \App\Support\ProductSearch::orWords($q, $search);
            })
            ->tap(fn ($q) => \App\Support\ProductSearch::order($q, $search))
            ->limit(\App\Support\ProductSearch::LIMIT)
            ->get()
            ->map(function (Product $product) use ($businessId, $branchId, $warehouseId, $priceType) {
                return $this->presentProduct($product, $businessId, $branchId, $warehouseId, $priceType);
            });
    }

    public function scanProduct(string $barcode, array $scope = []): array
    {
        $barcode = trim($barcode);
        $businessId = AppController::businessId();
        $branchId = $scope['branch_id'] ?? null;
        $warehouseId = $scope['warehouse_id'] ?? null;
        $priceType = $scope['price_type'] ?? 'retail';

        if (!$branchId || !$warehouseId) {
            throw ValidationException::withMessages(['barcode' => 'Please select branch and warehouse before scanning.']);
        }

        Branch::query()->where('business_id', $businessId)->where('status', 'active')->where('id', $branchId)->firstOrFail();
        Warehouse::query()
            ->where('business_id', $businessId)
            ->where('status', 'active')
            ->where('id', $warehouseId)
            ->where('branch_id', $branchId)
            ->firstOrFail();

        $variantId = null;
        $batchId = null;
        $hasExtraBarcodes = Schema::hasColumn('products', 'extra_barcodes');
        $sellable = Product::query()
            ->with([
                'barcodes' => fn ($q) => $q->where('business_id', $businessId)->where('is_active', 1)->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active')),
                'variantItems',
                'images',
                'unit',
                'batches' => fn ($q) => $q->where('status', 'active')->where(fn ($query) => $query->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', now()->toDateString()))->orderByRaw('expiry_date IS NULL')->orderBy('expiry_date')->orderBy('id'),
            ])
            ->where(function (Builder $q) use ($businessId) {
                $q->where('business_id', $businessId)->orWhere('company_id', $businessId);
            })
            ->where('status', 'active')
            ->where('is_packing_material', false)
            ->whereNull('deleted_at');
        $product = (clone $sellable)
            ->where(function (Builder $q) use ($barcode, $hasExtraBarcodes) {
                // A label printed for a product without a barcode carries its SKU.
                $q->where('barcode', $barcode)
                    ->orWhere('sku', $barcode)
                    ->orWhere('primary_barcode', $barcode)
                    ->orWhereHas('barcodes', function (Builder $b) use ($barcode) {
                        $b->where('barcode', $barcode)
                            ->where('business_id', AppController::businessId())
                            ->where('is_active', 1)
                            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active'));
                    })
                    ->orWhereHas('variantItems', fn (Builder $v) => $v->where('barcode', $barcode)->whereNull('deleted_at'));
                if ($hasExtraBarcodes) {
                    $q->orWhereRaw('FIND_IN_SET(?, REPLACE(COALESCE(extra_barcodes, ""), " ", ""))', [$barcode]);
                }
            })
            // A real barcode wins over an SKU that happens to be the same.
            ->orderByRaw('CASE WHEN sku = ? THEN 1 ELSE 0 END', [$barcode])
            ->first();

        // A packet's own label: 21, the product number and the packet size in thousandths (see packRates.js).
        $scannedPack = null;
        if (!$product && !empty($scope['packs']) && preg_match('/^21(\d{6})(\d{6})$/', $barcode, $code)) {
            $candidate = (clone $sellable)->where('id', (int) $code[1])->first();
            $pack = collect(\App\Support\SalePacks::clean($candidate?->sale_packs))
                ->first(fn (array $row) => isset($row['pack_price']) && (int) round($row['quantity'] * 1000) === (int) $code[2]);
            if ($pack) {
                $product = $candidate;
                $scannedPack = $pack['quantity'];
            }
        }

        if (!$product) {
            throw ValidationException::withMessages(['barcode' => 'Product not found']);
        }

        $variant = $product->variantItems->firstWhere('barcode', $barcode);
        if ($variant) {
            $variantId = $variant->id;
        }

        $mapped = $product->barcodes->firstWhere('barcode', $barcode);
        if ($mapped) {
            $variantId = $mapped->product_variant_id ?: $variantId;
            $batchId = $mapped->batch_id ?: null;
        }

        $presented = $this->presentProduct($product, $businessId, (int) $branchId, (int) $warehouseId, $priceType, $variantId, $batchId, $barcode);
        // Products that allow negative stock can be sold at zero / negative stock (same rule as StockService), unless a batch is chosen.
        $negativeOk = (bool) ($product->allow_negative_stock ?? false) && empty($presented['batch_id']);
        if ($this->requiresStock($product) && !$negativeOk && (float) ($presented['available_stock'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['barcode' => "Not enough stock of {$product->name}: 0 available. Add its stock with a Purchase or Opening Stock, then try again."]);
        }

        return $scannedPack ? $presented + ['scanned_pack' => $scannedPack] : $presented;
    }

    public function reports(array $filters = []): array
    {
        $businessId = AppController::businessId();
        // The GST screen sends from_date/to_date; other callers send date_from/date_to.
        $filters['date_from'] = $filters['date_from'] ?? ($filters['from_date'] ?? null);
        $filters['date_to'] = $filters['date_to'] ?? ($filters['to_date'] ?? null);
        $base = SalesVoucher::query()
            ->whereIn('status', ['confirmed', 'approved'])
            ->when(!empty($filters['date_from']), fn (Builder $q) => $q->whereDate('invoice_date', '>=', $filters['date_from']))
            ->when(!empty($filters['date_to']), fn (Builder $q) => $q->whereDate('invoice_date', '<=', $filters['date_to']));
        AppController::applyTenantScope($base, 'sales_vouchers');

        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        $gst = (clone $base)->selectRaw('COALESCE(SUM(taxable_amount),0) taxable, COALESCE(SUM(cgst_amount),0) cgst, COALESCE(SUM(sgst_amount),0) sgst, COALESCE(SUM(igst_amount),0) igst, COALESCE(SUM(cess_amount),0) cess')->first();

        return [
            'summary' => [
                'taxable_sales' => round((float) $gst->taxable, 2), 'cgst' => round((float) $gst->cgst, 2), 'sgst' => round((float) $gst->sgst, 2),
                'igst' => round((float) $gst->igst, 2), 'tax' => round((float) $gst->cgst + (float) $gst->sgst + (float) $gst->igst + (float) $gst->cess, 2),
            ],
            'daily_sales' => (clone $base)->selectRaw('invoice_date, COUNT(*) as invoices, SUM(grand_total) as total')->groupBy('invoice_date')->latest('invoice_date')->limit(30)->get(),
            'payment_modes' => DB::table('sales_payments')
                ->join('payment_methods', 'payment_methods.id', '=', 'sales_payments.payment_method_id')
                ->join('sales_vouchers', 'sales_vouchers.id', '=', 'sales_payments.sales_voucher_id')
                ->where('sales_payments.business_id', $businessId)
                ->whereNotIn('sales_vouchers.status', ['cancelled', 'reversed'])
                ->when(AppController::branchId(), fn ($q) => $q->where('sales_vouchers.branch_id', AppController::branchId()))
                ->selectRaw('payment_methods.name, SUM(sales_payments.amount) as amount')
                ->groupBy('payment_methods.name')
                ->get(),
            'tax_summary' => (clone $base)->selectRaw('tax_type, SUM(taxable_amount) as taxable, SUM(cgst_amount) as cgst, SUM(sgst_amount) as sgst, SUM(igst_amount) as igst, SUM(cess_amount) as cess')->groupBy('tax_type')->get(),
            'outstanding' => (clone $base)->where('balance_amount', '>', 0)->sum('balance_amount'),
            'cancelled' => AppController::applyTenantScope(SalesVoucher::query(), 'sales_vouchers')->where('status', 'cancelled')->whereBetween('invoice_date', [$monthStart, $monthEnd])->count(),
            'can_see_profit' => $this->mayHaveProfit(),
            'today_profit' => $this->mayHaveProfit() ? $this->profitOf((clone $base)->whereDate('invoice_date', $today)) : null,
            'today_total' => (clone $base)->whereDate('invoice_date', $today)->sum('grand_total'),
            'today_paid' => (clone $base)->whereDate('invoice_date', $today)->sum('paid_amount'),
            'today_balance' => (clone $base)->whereDate('invoice_date', $today)->sum('balance_amount'),
            'draft_count' => AppController::applyTenantScope(SalesVoucher::query(), 'sales_vouchers')->where('status', 'draft')->count(),
            'held_count' => AppController::applyTenantScope(SalesVoucher::query(), 'sales_vouchers')->where('status', 'hold')->count(),
        ];
    }

    /** Profit of the bills the query selects: their value without GST minus the cost of their goods. */
    private function profitOf(Builder $bills): float
    {
        $value = (float) (clone $bills)->sum('taxable_amount');
        $cost = (float) DB::table('sales_items')->whereIn('sales_voucher_id', (clone $bills)->select('sales_vouchers.id'))
            ->selectRaw('COALESCE(SUM(COALESCE(cost_rate, 0) * (COALESCE(quantity, 0) + COALESCE(free_quantity, 0))), 0) as cost')->value('cost');

        return round($value - $cost, 2);
    }

    public function exportRows(array $filters = []): array
    {
        return $this->list(array_merge($filters, ['per_page' => 1000]))
            ->getCollection()
            ->map(fn (SalesVoucher $voucher) => [
                $voucher->invoice_number,
                optional($voucher->invoice_date)->format('Y-m-d'),
                $voucher->customer_name_snapshot ?: optional($voucher->customer)->customer_name,
                $voucher->customer_gstin_snapshot,
                optional($voucher->branch)->name,
                optional($voucher->warehouse)->name,
                $voucher->invoice_type,
                (float) $voucher->taxable_amount,
                (float) $voucher->cgst_amount,
                (float) $voucher->sgst_amount,
                (float) $voucher->igst_amount,
                (float) $voucher->cess_amount,
                (float) $voucher->grand_total,
                (float) $voucher->paid_amount,
                (float) $voucher->balance_amount,
                $voucher->payment_status,
                $voucher->status,
            ])
            ->all();
    }

    public function present(SalesVoucher $voucher, bool $includeCost = false): array
    {
        $voucher->loadMissing('items.product.packingRules.material.unit');
        return [
            'id' => $voucher->id,
            'business_id' => $voucher->business_id,
            'voucher_number' => $voucher->voucher_number,
            'invoice_number' => $voucher->invoice_number,
            'profit' => $voucher->getAttribute('profit'),
            'invoice_date' => optional($voucher->invoice_date)->format('Y-m-d'),
            'invoice_datetime' => optional($voucher->approved_at ?: $voucher->created_at)->format('Y-m-d H:i'),
            'due_date' => optional($voucher->due_date)->format('Y-m-d'),
            'customer_id' => $voucher->customer_id,
            'customer' => $voucher->customer_name_snapshot ?: optional($voucher->customer)->customer_name,
            'customer_mobile' => $voucher->customer_mobile_snapshot,
            'customer_gstin' => $voucher->customer_gstin_snapshot ?: optional($voucher->customer)->gstin,
            'billing_address' => $voucher->billing_address_snapshot ?: optional($voucher->customer)->billing_address,
            'shipping_address' => $voucher->shipping_address_snapshot ?: optional($voucher->customer)->shipping_address,
            'branch_id' => $voucher->branch_id,
            'branch' => optional($voucher->branch)->name,
            'branch_address' => optional($voucher->branch)->address,
            'warehouse_id' => $voucher->warehouse_id,
            'warehouse' => optional($voucher->warehouse)->name,
            'sale_type' => $voucher->sale_type,
            'invoice_type' => $voucher->invoice_type,
            'tax_type' => $voucher->tax_type,
            'place_of_supply_state_id' => $voucher->place_of_supply_state_id,
            'subtotal' => (float) $voucher->subtotal,
            'item_discount_amount' => (float) $voucher->item_discount_amount,
            // Imported bills say "fixed" for a rupee discount.
            'voucher_discount_type' => $voucher->voucher_discount_type === 'fixed' ? 'amount' : $voucher->voucher_discount_type,
            'voucher_discount_value' => (float) $voucher->voucher_discount_value,
            'voucher_discount_amount' => (float) $voucher->voucher_discount_amount,
            'taxable_amount' => (float) $voucher->taxable_amount,
            'cgst_amount' => (float) $voucher->cgst_amount,
            'sgst_amount' => (float) $voucher->sgst_amount,
            'igst_amount' => (float) $voucher->igst_amount,
            'cess_amount' => (float) $voucher->cess_amount,
            'shipping_amount' => (float) $voucher->shipping_amount,
            'other_charges' => (float) $voucher->other_charges,
            'round_off' => (float) $voucher->round_off,
            'grand_total' => (float) $voucher->grand_total,
            'paid_amount' => (float) $voucher->paid_amount,
            'balance_amount' => (float) $voucher->balance_amount,
            'change_returned' => (float) $voucher->change_returned,
            'payment_status' => $voucher->payment_status,
            'status' => $voucher->status,
            'salesperson' => optional($voucher->salesperson)->name,
            'salesperson_id' => $voucher->salesperson_id,
            'created_by' => optional($voucher->creator)->name,
            'reference_number' => $voucher->reference_number,
            'remarks' => $voucher->remarks,
            'terms_and_conditions' => $voucher->terms_and_conditions,
            ...$this->presentDispatch($voucher),
            ...$this->presentCustomerPlace($voucher),
            'items' => $voucher->items->map(function ($item) use ($includeCost) {
                $productName = trim((string) $item->product_name_snapshot);
                $inventoryName = trim((string) ($item->product?->name ?? ''));
                if (mb_strlen($productName) <= 1 && $inventoryName !== '') {
                    $productName = $inventoryName;
                }

                $row = [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product' => $productName !== '' ? $productName : 'Item',
                    'serials' => $item->serials ?? [],
                    'serial_required' => VoucherSerialService::tracked($item->product),
                    'product_variant_id' => $item->product_variant_id,
                    'batch_id' => $item->batch_id,
                    'unit_id' => $item->unit_id,
                    // Invoices should use the unit code (PKT, PCS, NOS, etc.), not
                    // the descriptive name (Packet, Pieces, Numbers).
                    'unit' => optional($item->unit)->code ?: optional($item->unit)->unit_code ?: optional($item->unit)->name ?: optional($item->unit)->unit_name ?: 'PCS',
                    'barcode_snapshot' => $item->barcode_snapshot,
                    'sku_snapshot' => $item->sku_snapshot,
                    'hsn_code_snapshot' => $item->hsn_code_snapshot,
                    'pack_snapshot' => $item->pack_snapshot,
                    'packing_selection' => $item->packing_selection ?? [],
                    'packing_options' => $item->product ? app(PackingService::class)->options($item->product) : [],
                    'sale_packs' => \App\Support\SalePacks::forBilling($item->product?->sale_packs),
                    'usual_rate' => (float) ($item->product?->selling_price ?: $item->product?->sale_price ?: $item->product?->default_selling_price),
                    'usual_mrp' => $item->product?->mrp,
                    'quantity' => (float) $item->quantity,
                    'free_quantity' => (float) $item->free_quantity,
                    'selling_rate' => (float) $item->selling_rate,
                    'mrp' => $item->mrp !== null ? (float) $item->mrp : null,
                    // Older and imported bills did not save these; the printed bill takes them from the product.
                    'hsn_code' => (string) ($item->hsn_code_snapshot ?: ($item->product?->getAttributes()['hsn_code'] ?? '')),
                    'print_hsn' => $item->hsn_code_snapshot ?: ($item->product?->getAttributes()['hsn_code'] ?? null),
                    'print_mrp' => $this->printedMrp($item),
                    'discount_type' => $item->discount_type === 'fixed' ? 'amount' : $item->discount_type,
                    'discount_value' => (float) $item->discount_value,
                    'discount_amount' => (float) $item->discount_amount,
                    'taxable_amount' => (float) $item->taxable_amount,
                    'gst_rate' => (float) $item->gst_rate,
                    'cess_rate' => (float) $item->cess_rate,
                    'cgst_amount' => (float) $item->cgst_amount,
                    'sgst_amount' => (float) $item->sgst_amount,
                    'igst_amount' => (float) $item->igst_amount,
                    'cess_amount' => (float) $item->cess_amount,
                    'line_total' => (float) $item->line_total,
                    'remarks' => $item->remarks,
                    // Read from the saved amounts, so editing keeps the totals even if the product setting changed later.
                    'tax_inclusive' => $this->savedAsTaxInclusive($item),
                ];
                if ($includeCost) {
                    $row['cost_rate'] = $item->cost_rate !== null ? (float) $item->cost_rate : null;
                }

                return $row;
            })->values(),
            'payments' => $voucher->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'payment_method_id' => $payment->payment_method_id,
                'payment_method' => optional($payment->method)->name,
                'amount' => (float) $payment->amount,
                'reference_number' => $payment->reference_number,
                'payment_date' => optional($payment->payment_date)->format('Y-m-d'),
                'notes' => $payment->notes,
            ])->values(),
        ];
    }

    /** City, PIN and state of the customer for the printed "Bill To", from the customer master. */
    private function presentCustomerPlace(SalesVoucher $voucher): array
    {
        $customer = $voucher->customer;
        $stateId = $customer?->state_id ?: $voucher->place_of_supply_state_id;
        static $states = [];
        if ($stateId && !array_key_exists($stateId, $states)) {
            $states[$stateId] = Schema::hasTable('states') ? DB::table('states')->where('id', $stateId)->value('name') : null;
        }

        return [
            'customer_city' => $customer?->city,
            'customer_pincode' => $customer?->pincode,
            'customer_state' => $stateId ? $states[$stateId] : null,
        ];
    }

    private function presentDispatch(SalesVoucher $voucher): array
    {
        $date = fn ($value, string $format) => $value ? \Illuminate\Support\Carbon::parse($value)->format($format) : null;
        $row = [];
        foreach (DispatchDetails::FIELDS as $field) {
            $row[$field] = $voucher->{$field};
        }
        $row['lr_rr_date'] = $date($voucher->lr_rr_date, 'Y-m-d');
        $row['transport_distance_km'] = $voucher->transport_distance_km !== null ? (int) $voucher->transport_distance_km : null;
        $row['eway_bill_no'] = $voucher->eway_bill_no;
        $row['eway_bill_date'] = $date($voucher->eway_bill_date, 'Y-m-d H:i');
        $row['eway_bill_valid_until'] = $date($voucher->eway_bill_valid_until, 'Y-m-d H:i');

        return $row;
    }

    /** The MRP saved on the line, else the product's MRP when it is not below the price charged. */
    private function printedMrp($item): ?float
    {
        if ((float) $item->mrp > 0) {
            return (float) $item->mrp;
        }
        if ($item->pack_snapshot) {
            return null;
        }
        $mrp = (float) ($item->product?->mrp ?? 0);
        $price = (float) $item->quantity > 0 ? (float) $item->line_total / (float) $item->quantity : 0;

        return $mrp > 0 && $mrp + 0.005 >= $price ? $mrp : null;
    }

    private function savedAsTaxInclusive($item): bool
    {
        $net = $this->calculator->calculateLineSubtotal($item->toArray()) - (float) $item->discount_amount;
        $tax = (float) $item->cgst_amount + (float) $item->sgst_amount + (float) $item->igst_amount + (float) $item->cess_amount;

        return $tax > 0 && abs($net - ((float) $item->taxable_amount + $tax)) <= 0.05;
    }

    private function prepareCustomer(array &$data): void
    {
        if (empty($data['customer_id']) && ($data['sale_type'] ?? 'cash') === 'cash') {
            $data['customer_id'] = $this->customers->defaultWalkIn()->id;
        }
    }

    private function prepareItems(int $businessId, array &$data): void
    {
        $productIds = collect($data['items'] ?? [])
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return;
        }

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->where(function (Builder $q) use ($businessId) {
                $q->where('business_id', $businessId)->orWhere('company_id', $businessId);
            })
            ->get(['id', 'sale_packs', 'tax_inclusive'])->keyBy('id');

        foreach ($data['items'] as $index => &$item) {
            $product = $products->get($item['product_id'] ?? null);
            if (!$product) {
                continue;
            }

            $factor = app(PackingService::class)->configuredPackFactor($product, $item['pack_snapshot'] ?? null, $index);
            if ($factor !== null) {
                $item['pack_snapshot']['factor'] = $factor;
                $item['quantity'] = round($factor * (int) $item['pack_snapshot']['count'], 3);
                $item['selling_rate'] = round((float) $item['pack_snapshot']['price'] / $factor, 2);
            }

            if (!array_key_exists('tax_inclusive', $item)) {
                $item['tax_inclusive'] = (bool) $product->tax_inclusive;
            }
        }
        unset($item);
    }

    private function voucherAttributes(int $businessId, array $data, array $totals, array $extra = []): array
    {
        $customer = Customer::query()->where('business_id', $businessId)->where('id', $data['customer_id'])->first();

        return array_merge([
            'business_id' => $businessId,
            'branch_id' => $data['branch_id'],
            'warehouse_id' => $data['warehouse_id'],
            'customer_id' => $data['customer_id'] ?? null,
            'invoice_date' => $data['invoice_date'],
            'due_date' => $data['due_date'] ?? $this->dueDate($customer, $data['invoice_date']),
            'sale_type' => $data['sale_type'] ?? 'cash',
            'packing_override_reason' => (Auth::user()?->isAdmin() || Auth::user()?->isSuperAdmin())
                ? ($data['packing_override_reason'] ?? null) : null,
            'invoice_type' => $data['invoice_type'],
            'tax_type' => $data['invoice_type'] === 'bill_of_supply' ? 'exempt' : $data['tax_type'],
            'place_of_supply_state_id' => $data['place_of_supply_state_id'] ?? null,
            'customer_name_snapshot' => optional($customer)->customer_name,
            'customer_mobile_snapshot' => optional($customer)->whatsapp_number ?: optional($customer)->mobile ?: optional($customer)->normalized_mobile ?: optional($customer)->phone,
            'customer_gstin_snapshot' => optional($customer)->gstin,
            'billing_address_snapshot' => optional($customer)->billing_address,
            'shipping_address_snapshot' => optional($customer)->shipping_address,
            'subtotal' => $totals['subtotal'],
            'item_discount_amount' => $totals['item_discount_amount'],
            'voucher_discount_type' => $data['voucher_discount_type'] ?? null,
            'voucher_discount_value' => $data['voucher_discount_value'] ?? 0,
            'voucher_discount_amount' => $totals['voucher_discount_amount'],
            'taxable_amount' => $totals['taxable_amount'],
            'cgst_amount' => $totals['cgst_amount'],
            'sgst_amount' => $totals['sgst_amount'],
            'igst_amount' => $totals['igst_amount'],
            'cess_amount' => $totals['cess_amount'],
            'shipping_amount' => $data['shipping_amount'] ?? 0,
            'other_charges' => $data['other_charges'] ?? 0,
            'round_off' => $totals['round_off'],
            'grand_total' => $totals['grand_total'],
            'paid_amount' => $totals['paid_amount'],
            'balance_amount' => $totals['balance_amount'],
            'change_returned' => $totals['change_returned'],
            'payment_status' => $totals['payment_status'],
            'reference_number' => $data['reference_number'] ?? null,
            'salesperson_id' => $data['salesperson_id'] ?? null,
            'remarks' => $data['remarks'] ?? null,
            'terms_and_conditions' => $data['terms_and_conditions'] ?? null,
        ], DispatchDetails::clean($data), $extra);
    }

    private function syncItems(SalesVoucher $voucher, array $items): void
    {
        foreach ($items as $item) {
            $product = Product::query()->with(['hsn', 'hsnMaster', 'hsnTaxRate'])->findOrFail($item['product_id']);
            $productHsn = $product->hsnMaster ?: $product->hsn;
            $taxRule = $product->hsnTaxRate;
            $scope = [
                'business_id' => $voucher->business_id,
                'branch_id' => $voucher->branch_id,
                'warehouse_id' => $voucher->warehouse_id,
                'product_id' => $product->id,
                'product_variant_id' => $item['product_variant_id'] ?? null,
                'batch_id' => $item['batch_id'] ?? null,
            ];

            $voucher->items()->create([
                'serials' => $item['serials'] ?? [],
                'packing_selection' => $item['packing_selection'] ?? null,
                'product_id' => $product->id,
                'product_variant_id' => $item['product_variant_id'] ?? null,
                'batch_id' => $item['batch_id'] ?? null,
                'unit_id' => $item['unit_id'] ?? $product->unit_id,
                'barcode_snapshot' => $product->primary_barcode ?: $product->barcode,
                'product_name_snapshot' => self::printName($product),
                'sku_snapshot' => $product->sku,
                // A code typed on the bill is kept; otherwise the product's own.
                'hsn_code_snapshot' => trim((string) ($item['hsn_code'] ?? '')) ?: ($product->hsn_code ?: $product->hsn ?: optional($productHsn)->hsn_code),
                'hsn_code_type_snapshot' => optional($productHsn)->code_type ?: ($product->product_type === 'service' ? 'SAC' : 'HSN'),
                'hsn_description_snapshot' => optional($productHsn)->description,
                'hsn_tax_rate_id' => $product->hsn_tax_rate_id,
                'taxability_snapshot' => $product->taxability ?: (((float) $product->gst_rate > 0) ? 'taxable' : 'nil_rated'),
                'tax_source' => $product->tax_source ?: 'manual_confirmation',
                'notification_number' => optional($taxRule)->notification_number,
                'tax_rule_description' => optional($taxRule)->rule_description ?: optional($taxRule)->rule_name,
                'quantity' => $item['quantity'],
                'free_quantity' => $item['free_quantity'] ?? 0,
                'selling_rate' => $item['selling_rate'],
                'mrp' => $item['mrp'] ?? (empty($item['pack_snapshot']) ? $product->mrp : null),
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? 0,
                'discount_amount' => $item['discount_amount'],
                'taxable_amount' => $item['taxable_amount'],
                'gst_rate' => $item['gst_rate'],
                'cgst_rate' => $item['cgst_rate'],
                'sgst_rate' => $item['sgst_rate'],
                'igst_rate' => $item['igst_rate'],
                'cgst_amount' => $item['cgst_amount'],
                'sgst_amount' => $item['sgst_amount'],
                'igst_amount' => $item['igst_amount'],
                'cess_rate' => $item['cess_rate'],
                'cess_amount' => $item['cess_amount'],
                'line_total' => $item['line_total'],
                'cost_rate' => $this->stock->getAverageCost($scope),
                'salesperson_id' => $item['salesperson_id'] ?? $voucher->salesperson_id,
                'remarks' => $item['remarks'] ?? null,
                'sale_pack_snapshot' => $item['pack_snapshot'] ?? null,
            ]);

            $this->recordHsnUsage($voucher->business_id, $product);
        }
    }

    // The bill description, unless it is only the first letters of the name (saved so by an old form bug).
    private static function printName(Product $product): string
    {
        $description = trim((string) $product->invoice_description);
        $name = trim((string) $product->name);
        $stub = $description !== '' && mb_strlen($description) <= 2 && mb_strlen($name) > 3
            && mb_stripos($name, $description) === 0;

        return $description === '' || $stub ? $name : $description;
    }

    private function recordHsnUsage(int $businessId, Product $product): void
    {
        $hsnId = $product->hsn_master_id ?: $product->hsn_id;

        if (!$hsnId || !Schema::hasTable('business_hsn_usage')) {
            return;
        }

        $keys = [
            'business_id' => $businessId,
            'hsn_id' => $hsnId,
        ];

        if (Schema::hasColumn('business_hsn_usage', 'product_id')) {
            $keys['product_id'] = $product->id;
        }

        $existing = DB::table('business_hsn_usage')->where($keys)->first();
        $now = now();

        if ($existing) {
            DB::table('business_hsn_usage')
                ->where('id', $existing->id)
                ->update([
                    'usage_count' => DB::raw('COALESCE(usage_count, 0) + 1'),
                    'last_used_at' => $now,
                    'updated_at' => $now,
                ]);

            return;
        }

        DB::table('business_hsn_usage')->insert(array_merge($keys, [
            'usage_count' => 1,
            'last_used_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]));
    }

    private function syncPayments(SalesVoucher $voucher, array $payments): void
    {
        foreach ($payments as $payment) {
            $voucher->payments()->create([
                'business_id' => $voucher->business_id,
                'payment_method_id' => $payment['payment_method_id'],
                'amount' => $payment['amount'],
                'reference_number' => $payment['reference_number'] ?? null,
                'payment_date' => $payment['payment_date'] ?? $voucher->invoice_date,
                'notes' => $payment['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);
        }
    }

    private function validateOwnership(int $businessId, array $data, ?int $currentVoucherId = null): void
    {
        Branch::query()->where('business_id', $businessId)->where('id', $data['branch_id'])->firstOrFail();
        Warehouse::query()->where('business_id', $businessId)->where('id', $data['warehouse_id'])->firstOrFail();

        // A bill being edited keeps its own products and customer even if they were made inactive after it was made.
        $keptProducts = $this->keptByEdit['products'];
        $keptCustomer = $this->keptByEdit['customer'];
        if ($currentVoucherId) {
            $current = SalesVoucher::query()->whereKey($currentVoucherId)->first(['id', 'customer_id']);
            $keptProducts = array_merge($keptProducts, $current?->items()->pluck('product_id')->map(fn ($id) => (int) $id)->all() ?? []);
            $keptCustomer ??= $current?->customer_id;
        }

        $customer = null;
        if (!empty($data['customer_id'])) {
            $customer = Customer::query()->where('business_id', $businessId)->where('id', $data['customer_id'])->first();
            if (!$customer || ($customer->status !== 'active' && (int) $customer->id !== (int) $keptCustomer)) {
                throw ValidationException::withMessages(['customer_id' => $customer
                    ? "Customer {$customer->customer_name} is inactive. Make the customer active in Customers, or choose another customer."
                    : 'This customer was not found. Choose the customer again.']);
            }
        }

        if (($data['sale_type'] ?? 'cash') === 'credit' && $customer && $customer->customer_type === 'walk_in') {
            throw ValidationException::withMessages(['customer_id' => 'Walk-in customer cannot be used for credit sale.']);
        }

        // Goods billed from a challan left stock already; posting checks them after they are taken back.
        $fromChallan = $currentVoucherId && StockDocumentService::ready() && DeliveryChallan::query()->where('business_id', $businessId)->where('billed_voucher_id', $currentVoucherId)->exists();

        foreach ($data['items'] as $index => $item) {
            $product = Product::query()
                ->with(['variantItems', 'batches'])
                ->where('id', $item['product_id'] ?? null)
                ->where(function (Builder $q) use ($businessId) {
                    $q->where('business_id', $businessId)->orWhere('company_id', $businessId);
                })
                ->first();
            $line = 'Item ' . ($index + 1) . (empty($item['product_name']) ? '' : " ({$item['product_name']})");
            if (!$product) {
                throw ValidationException::withMessages(["items.$index.product_id" => "$line: this product was deleted or is not in this company. Remove the line and add the product again."]);
            }
            if ($product->status !== 'active' && !in_array((int) $product->id, $keptProducts, true)) {
                throw ValidationException::withMessages(["items.$index.product_id" => "$line: {$product->name} is inactive. Make it active in Product Master, or remove the line."]);
            }

            if ($product->is_packing_material) {
                throw ValidationException::withMessages(["items.$index.product_id" => 'Packing materials are for internal use.']);
            }

            $pack = $item['pack_snapshot'] ?? null;
            $mrp = (float) ($item['mrp'] ?? ($pack ? 0 : $product->mrp));
            $price = (float) ($pack['price'] ?? $item['selling_rate']);
            if ($mrp > 0 && $price > $mrp) {
                throw ValidationException::withMessages(["items.$index.selling_rate" => 'Selling price cannot exceed MRP.']);
            }

            if ($product->variantItems->count() > 0 && empty($item['product_variant_id'])) {
                throw ValidationException::withMessages(["items.$index.product_variant_id" => 'Variant is required for this product.']);
            }

            if (!empty($item['product_variant_id']) && !$product->variantItems->contains(
                fn (ProductVariantItem $variant) => (int) $variant->business_id === $businessId
                    && (int) $variant->id === (int) $item['product_variant_id'],
            )) {
                throw ValidationException::withMessages(["items.$index.product_variant_id" => 'Choose a valid variant for this product.']);
            }

            $batchRequired = $product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true);

            if (!empty($item['batch_id'])) {
                $batch = ProductBatch::query()->where('business_id', $businessId)->where('product_id', $product->id)->where('id', $item['batch_id'])->firstOrFail();
                if (!$batch->isSaleEligible()) {
                    throw ValidationException::withMessages(["items.$index.batch_id" => 'Blocked or quarantined batch cannot be sold.']);
                }
                if ($batch->expiry_date && $batch->expiry_date->lt(now()->startOfDay())) {
                    throw ValidationException::withMessages(["items.$index.batch_id" => 'Expired batch cannot be sold.']);
                }
            }

            if ($product->product_type !== 'service' && $product->item_type !== 'non_stock' && (bool) ($product->track_inventory ?? true) && !$fromChallan && in_array($data['status'], ['confirmed', 'approved'], true)) {
                $scope = [
                    'business_id' => $businessId,
                    'branch_id' => $data['branch_id'],
                    'warehouse_id' => $data['warehouse_id'],
                    'product_id' => $product->id,
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'batch_id' => $item['batch_id'] ?? null,
                ];
                if ($batchRequired || !empty($item['batch_id'])) {
                    app(SalesBatchAllocator::class)->allocate($scope, (float) $item['quantity'] + (float) ($item['free_quantity'] ?? 0), false, fn ($batchScope) => $this->customerReservedQuantityForData($businessId, $data, $batchScope));
                    continue;
                }
                $customerReserved = $this->customerReservedQuantityForData($businessId, $data, $scope);
                $this->stock->validateAvailableToSell($scope, max(0, (float) $item['quantity'] + (float) ($item['free_quantity'] ?? 0) - $customerReserved));
            }
        }

        foreach ($data['payments'] ?? [] as $index => $payment) {
            PaymentMethod::query()
                ->where('id', $payment['payment_method_id'])
                ->where(function (Builder $q) use ($businessId) {
                    $q->whereNull('business_id')->orWhere('business_id', $businessId);
                })
                ->firstOrFail();
        }
    }

    private function validateCreditLimit(int $businessId, array $data, array $totals, ?int $currentVoucherId = null): void
    {
        if (($data['sale_type'] ?? 'cash') !== 'credit' || empty($data['customer_id'])) {
            return;
        }

        $customer = Customer::query()->where('business_id', $businessId)->where('id', $data['customer_id'])->firstOrFail();
        if ($customer->credit_limit === null) {
            return;
        }

        $outstanding = (float) SalesVoucher::query()
            ->where('business_id', $businessId)
            ->where('customer_id', $customer->id)
            ->whereIn('status', ['confirmed', 'approved'])
            ->when($currentVoucherId, fn (Builder $q) => $q->where('id', '!=', $currentVoucherId))
            ->sum('balance_amount');

        if ($outstanding + (float) $totals['balance_amount'] > (float) $customer->credit_limit) {
            throw ValidationException::withMessages(['customer_id' => 'Customer credit limit exceeded.']);
        }
    }

    private function presentProduct(Product $product, int $businessId, ?int $branchId, ?int $warehouseId, string $priceType, ?int $variantId = null, ?int $batchId = null, ?string $scannedBarcode = null): array
    {
        $priceField = [
            'wholesale' => 'wholesale_price',
            'dealer' => 'dealer_price',
            'online' => 'online_price',
        ][$priceType] ?? 'selling_price';
        $stockScope = ['business_id' => $businessId, 'product_id' => $product->id];
        if ($variantId) {
            $stockScope['product_variant_id'] = $variantId;
        }
        if ($branchId) {
            $stockScope['branch_id'] = $branchId;
        }
        if ($warehouseId) {
            $stockScope['warehouse_id'] = $warehouseId;
        }

        $batches = app(SalesBatchAllocator::class)->eligible($stockScope);
        $selectedBatchId = $batchId;
        $batchTracked = $product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true);
        $availableStock = $product->product_type === 'service' ? null : ($batchTracked
            ? ($batchId ? (float) ($batches->firstWhere('id', $batchId)['available_stock'] ?? 0) : round($batches->sum('available_stock'), 3))
            : $this->stock->getAvailableToSell($stockScope));

        return [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $scannedBarcode ?: ($product->primary_barcode ?: $product->barcode),
            'image_url' => $this->imageUrl(optional($product->images->sortByDesc('is_primary')->first())->image_path),
            'unit_id' => \App\Support\ProductUnit::id($product),
            'unit' => \App\Support\ProductUnit::name($product),
            'hsn_code' => $product->hsn_code ?: $product->hsn,
            'selling_rate' => (float) ($product->{$priceField} ?: $product->selling_price ?: $product->sale_price ?: $product->default_selling_price),
            'wholesale_rate' => (float) $product->wholesale_price ?: null,
            'mrp' => $product->mrp !== null ? (float) $product->mrp : null,
            'sale_packs' => \App\Support\SalePacks::forBilling($product->sale_packs),
            'packing_options' => app(PackingService::class)->options($product),
            'gst_rate' => (float) $product->gst_rate,
            'cess_rate' => (float) $product->cess_rate,
            'tax_inclusive' => (bool) $product->tax_inclusive,
            'product_type' => $product->product_type,
            'item_type' => $product->item_type,
            'tracking_type' => $product->tracking_type ?: 'none',
            'batch_required' => (bool) $product->batch_required,
            'serial_required' => VoucherSerialService::tracked($product),
            'product_variant_id' => $variantId,
            'batch_id' => $selectedBatchId,
            'available_stock' => $availableStock,
            'allow_negative_stock' => (bool) ($product->allow_negative_stock ?? false),
            'variants' => $product->variantItems->map(fn ($variant) => ['id' => $variant->id, 'sku' => $variant->sku, 'barcode' => $variant->barcode])->values(),
            'batches' => $batches,
        ];
    }

    private function requiresStock(Product $product): bool
    {
        return $product->product_type !== 'service' && $product->item_type !== 'non_stock' && (bool) ($product->track_inventory ?? true);
    }

    private function imageUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return $path;
        }

        if (is_file(public_path($path))) {
            return asset($path);
        }

        if (is_file(storage_path('app/public/' . ltrim($path, '/')))) {
            return asset('storage/' . ltrim($path, '/'));
        }

        return asset($path);
    }

    private function dueDate(?Customer $customer, string $invoiceDate): ?string
    {
        if (!$customer || !$customer->credit_days) {
            return null;
        }

        return date('Y-m-d', strtotime($invoiceDate . ' +' . (int) $customer->credit_days . ' days'));
    }

    private function hasStockPosting(SalesVoucher $voucher): bool
    {
        return DB::table('stock_ledgers')
            ->where('business_id', $voucher->business_id)
            ->where('reference_type', SalesVoucher::class)
            ->where('reference_id', $voucher->id)
            ->where('transaction_type', 'sale')
            ->exists();
    }

    private function customerReservedQuantity(SalesVoucher $voucher, array $scope, bool $lock = false): float
    {
        if (!$voucher->customer_id) {
            return 0.0;
        }

        return (float) $this->customerReservationQuery($voucher->business_id, $voucher->customer_id, $scope, $lock)
            ->selectRaw('COALESCE(SUM(stock_reservations.reserved_quantity - stock_reservations.fulfilled_quantity - stock_reservations.released_quantity), 0) as quantity')
            ->value('quantity');
    }

    private function customerReservedQuantityForData(int $businessId, array $data, array $scope): float
    {
        if (empty($data['customer_id'])) {
            return 0.0;
        }

        return (float) $this->customerReservationQuery($businessId, (int) $data['customer_id'], $scope)
            ->selectRaw('COALESCE(SUM(stock_reservations.reserved_quantity - stock_reservations.fulfilled_quantity - stock_reservations.released_quantity), 0) as quantity')
            ->value('quantity');
    }

    private function consumeCustomerReservations(SalesVoucher $voucher, $item, float $quantity): void
    {
        if (!$voucher->customer_id || $quantity <= 0) {
            return;
        }

        $scope = [
            'business_id' => $voucher->business_id,
            'branch_id' => $voucher->branch_id,
            'warehouse_id' => $voucher->warehouse_id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'batch_id' => $item->batch_id,
        ];

        $remaining = $quantity;
        $reservations = $this->customerReservationQuery($voucher->business_id, $voucher->customer_id, $scope, true)
            ->orderBy('stock_reservations.expires_at')
            ->orderBy('stock_reservations.id')
            ->get(['stock_reservations.id', 'stock_reservations.reserved_quantity', 'stock_reservations.fulfilled_quantity', 'stock_reservations.released_quantity']);

        foreach ($reservations as $reservation) {
            if ($remaining <= 0) {
                break;
            }

            $open = max(0, (float) $reservation->reserved_quantity - (float) $reservation->fulfilled_quantity - (float) $reservation->released_quantity);
            $consume = min($open, $remaining);
            if ($consume <= 0) {
                continue;
            }

            DB::table('stock_reservations')
                ->where('id', $reservation->id)
                ->increment('fulfilled_quantity', $consume, ['updated_at' => now()]);
            $remaining = round($remaining - $consume, 3);
        }
    }

    private function customerReservationQuery(int $businessId, int $customerId, array $scope, bool $lock = false)
    {
        $query = DB::table('stock_reservations')
            ->join('sales_orders', function ($join) use ($businessId, $customerId) {
                $join->on('sales_orders.id', '=', 'stock_reservations.reference_id')
                    ->where('stock_reservations.reference_type', SalesOrder::class)
                    ->where('sales_orders.business_id', $businessId)
                    ->where('sales_orders.customer_id', $customerId);
            })
            ->where('stock_reservations.business_id', $businessId)
            ->where('stock_reservations.status', 'active')
            ->where('stock_reservations.product_id', $scope['product_id'])
            ->whereRaw('(stock_reservations.reserved_quantity - stock_reservations.fulfilled_quantity - stock_reservations.released_quantity) > 0')
            ->when(array_key_exists('branch_id', $scope), fn ($q) => $q->where('stock_reservations.branch_id', $scope['branch_id']))
            ->when(array_key_exists('warehouse_id', $scope), fn ($q) => $q->where('stock_reservations.warehouse_id', $scope['warehouse_id']))
            ->when(array_key_exists('product_variant_id', $scope), fn ($q) => $q->where('stock_reservations.product_variant_id', $scope['product_variant_id']))
            ->when(array_key_exists('batch_id', $scope), fn ($q) => $q->where('stock_reservations.batch_id', $scope['batch_id']));

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query;
    }

    private function assertBusiness(SalesVoucher $voucher): void
    {
        abort_unless((int) $voucher->business_id === AppController::businessId(), 404);
    }

    private function fresh(SalesVoucher $voucher): SalesVoucher
    {
        return $voucher->fresh(['customer', 'branch', 'warehouse', 'salesperson', 'creator', 'items.product', 'items.variant', 'items.batch', 'payments.method']);
    }

    private function submissionResult(SalesVoucher $voucher): SalesVoucher
    {
        // A MySQL consistent read inside the transaction may still see the pre-lock status.
        if (DB::transactionLevel() === 0) {
            return $this->fresh($voucher);
        }

        // A caller still owns the transaction. Preserve the status from the locking read or write.
        return $voucher->load(['customer', 'branch', 'warehouse', 'salesperson', 'creator', 'items.product', 'items.variant', 'items.batch', 'payments.method']);
    }
}
