<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\SalesVoucher;
use App\Models\Warehouse;
use App\Support\ProductUnit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Proforma invoices (quotations / estimates). They are offers: saving one never touches stock or accounts.
 * Only the sales invoice made from it does, and only when that invoice is posted.
 */
class ProformaService
{
    public const OPEN = ['sent', 'viewed', 'accepted'];

    public function __construct(private SalesCalculationService $calculator)
    {
    }

    public function list(array $filters): array
    {
        $businessId = AppController::businessId();
        $today = now()->toDateString();
        $this->reopenUnbilled($businessId);
        $base = Quotation::query()->where('business_id', $businessId);

        $count = fn ($query) => ['count' => (clone $query)->count(), 'amount' => round((float) (clone $query)->sum('grand_total'), 2)];
        $open = (clone $base)->whereIn('status', self::OPEN);

        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? '');

        $page = (clone $base)
            ->with(['customer', 'items'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('quotation_number', 'like', "%{$search}%")
                ->orWhereHas('customer', fn ($c) => $c->where('customer_name', 'like', "%{$search}%")->orWhere('mobile', 'like', "%{$search}%"))))
            ->when($status === 'open', fn ($q) => $q->whereIn('status', self::OPEN))
            ->when($status === 'expired', fn ($q) => $q->whereIn('status', self::OPEN)->whereDate('valid_until', '<', $today))
            ->when(in_array($status, ['draft', 'converted', 'cancelled', 'rejected'], true), fn ($q) => $q->where('status', $status))
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereDate('quotation_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereDate('quotation_date', '<=', $date))
            ->latest('id')
            ->paginate(min(100, max(5, (int) ($filters['per_page'] ?? 25))));

        $invoices = $this->linkedInvoices($businessId, collect($page->items())->pluck('quotation_number')->all());

        return [
            'proformas' => collect($page->items())->map(fn (Quotation $row) => $this->summary($row, $invoices->get($row->quotation_number)))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'cards' => [
                'open' => $count($open),
                'expired' => $count((clone $open)->whereDate('valid_until', '<', $today)),
                'converted' => $count((clone $base)->where('status', 'converted')),
                'month' => $count((clone $base)->whereNotIn('status', ['cancelled', 'rejected'])->whereDate('quotation_date', '>=', now()->startOfMonth()->toDateString())),
            ],
        ];
    }

    /** Builds the printable document from unsaved form data. Nothing is kept: the save is rolled back. */
    public function preview(array $data, ?int $id = null): array
    {
        DB::beginTransaction();
        try {
            $document = $this->document($this->save($data, $id));
        } finally {
            DB::rollBack();
        }
        $document['invoice_number'] = 'PREVIEW';

        return $document;
    }

    public function find(int $id): Quotation
    {
        return Quotation::query()
            ->with(['customer', 'branch', 'items.product'])
            ->where('business_id', AppController::businessId())
            ->findOrFail($id);
    }

    public function save(array $data, ?int $id = null): Quotation
    {
        return DB::transaction(function () use ($data, $id) {
            $businessId = AppController::businessId();
            $quotation = $id
                ? Quotation::query()->where('business_id', $businessId)->lockForUpdate()->findOrFail($id)
                : new Quotation(['business_id' => $businessId, 'created_by' => Auth::id()]);

            if ($quotation->exists && ($quotation->status === 'cancelled' || $this->isBilled($quotation))) {
                throw ValidationException::withMessages(['status' => 'A cancelled or already billed proforma cannot be edited. Make a copy instead.']);
            }

            $customer = Customer::query()->where('business_id', $businessId)->where('status', 'active')->find($data['customer_id']);
            if (!$customer) {
                throw ValidationException::withMessages(['customer_id' => 'Choose an active customer.']);
            }

            $branchId = $data['branch_id'] ?? $quotation->branch_id;
            if ($branchId) {
                Branch::query()->where('business_id', $businessId)->findOrFail($branchId);
            } else {
                $branchId = Branch::query()->where('business_id', $businessId)->where('status', 'active')->orderBy('id')->value('id');
            }

            $taxType = $data['tax_type'] ?? null;
            $taxType = in_array($taxType, ['intrastate', 'interstate'], true) ? $taxType : $this->taxTypeFor($businessId, $customer);

            $rows = array_values($data['items']);
            $products = $this->products($businessId, array_column($rows, 'product_id'));
            $lines = [];

            foreach ($rows as $index => $row) {
                $product = $products->get((int) $row['product_id']);
                if (!$product) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => 'This product is not available.']);
                }

                // The older order screen sends one flat discount per line.
                $discountType = $row['discount_type'] ?? null;
                $discountValue = (float) ($row['discount_value'] ?? 0);
                if (!$discountType && (float) ($row['discount'] ?? 0) > 0) {
                    $discountType = 'amount';
                    $discountValue = (float) $row['discount'];
                }

                $lines[] = [
                    'product' => $product,
                    'variant_id' => $row['variant_id'] ?? $row['product_variant_id'] ?? null,
                    'batch_id' => $row['batch_id'] ?? null,
                    'unit_id' => $row['unit_id'] ?? ProductUnit::id($product),
                    'description' => trim((string) ($row['description'] ?? '')) ?: null,
                    'quantity' => (float) $row['quantity'],
                    'selling_rate' => (float) $row['unit_price'],
                    'discount_type' => $discountType ?: null,
                    'discount_value' => $discountValue,
                    'gst_rate' => isset($row['gst_rate']) && $row['gst_rate'] !== '' ? (float) $row['gst_rate'] : (float) $product->gst_rate,
                    'cess_rate' => isset($row['cess_rate']) && $row['cess_rate'] !== '' ? (float) $row['cess_rate'] : (float) $product->cess_rate,
                    'tax_inclusive' => array_key_exists('tax_inclusive', $row) ? (bool) $row['tax_inclusive'] : (bool) $product->tax_inclusive,
                ];
            }

            $totals = $this->calculator->calculateVoucherTotals([
                'items' => $lines,
                'tax_type' => $taxType,
                'invoice_type' => 'tax_invoice',
                'voucher_discount_type' => $data['discount_type'] ?? null,
                'voucher_discount_value' => $data['discount_value'] ?? 0,
                'shipping_amount' => $data['shipping_amount'] ?? 0,
            ]);

            if (!$quotation->exists) {
                $quotation->quotation_number = $this->nextNumber($businessId);
            }

            $status = $data['status'] ?? 'sent';
            $approved = in_array($status, ['sent', 'accepted'], true);
            $validUntil = $data['valid_until'] ?? null;

            $quotation->fill([
                'branch_id' => $branchId,
                'quotation_date' => $data['quotation_date'],
                'valid_until' => $validUntil,
                'customer_id' => $customer->id,
                'customer_snapshot_json' => $customer->toArray(),
                'billing_address_snapshot' => $customer->billing_address,
                'shipping_address_snapshot' => $customer->shipping_address,
                'subtotal' => $totals['subtotal'],
                'discount_type' => $data['discount_type'] ?? null,
                'discount_value' => $data['discount_value'] ?? 0,
                'discount_amount' => round($totals['item_discount_amount'] + $totals['voucher_discount_amount'], 2),
                'taxable_amount' => $totals['taxable_amount'],
                'cgst' => $totals['cgst_amount'],
                'sgst' => $totals['sgst_amount'],
                'igst' => $totals['igst_amount'],
                'cess' => $totals['cess_amount'],
                'shipping_amount' => $data['shipping_amount'] ?? 0,
                'round_off' => $totals['round_off'],
                'grand_total' => $totals['grand_total'],
                'notes' => $data['notes'] ?? null,
                'terms_conditions' => $data['terms_conditions'] ?? null,
                'status' => $status,
                'approval_status' => $approved ? 'approved' : 'pending',
                'approved_by' => $approved ? Auth::id() : null,
                'approved_at' => $approved ? now() : null,
                'expiry_status' => $validUntil && $validUntil < now()->toDateString() ? 'expired' : 'valid',
            ])->save();

            $quotation->items()->delete();
            $quotation->items()->createMany(array_map(function (array $line) {
                $product = $line['product'];

                return [
                    'product_id' => $product->id,
                    'variant_id' => $line['variant_id'],
                    'batch_id' => $line['batch_id'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'unit_id' => $line['unit_id'],
                    'unit_price' => $line['selling_rate'],
                    'discount' => $line['discount_amount'],
                    'taxable_amount' => $line['taxable_amount'],
                    'gst_snapshot' => array_merge(
                        array_intersect_key($line, array_flip(['gst_rate', 'cess_rate', 'tax_inclusive', 'discount_type', 'discount_value', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'])),
                        [
                            'tax_amount' => round($line['cgst_amount'] + $line['sgst_amount'] + $line['igst_amount'] + $line['cess_amount'], 2),
                            'product_name' => $product->invoice_description ?: $product->name,
                            'hsn_code' => (string) ($product->hsn_code ?: $product->getAttributes()['hsn'] ?? ''),
                            'unit' => ProductUnit::name($product),
                        ]
                    ),
                    'total' => $line['line_total'],
                ];
            }, $totals['items']));

            DB::table('order_status_histories')->insert([
                'business_id' => $businessId, 'document_type' => 'quotation', 'document_id' => $quotation->id,
                'old_status' => null, 'new_status' => $status, 'remarks' => 'Proforma saved',
                'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->find($quotation->id);
        });
    }

    public function setStatus(int $id, string $status): Quotation
    {
        return DB::transaction(function () use ($id, $status) {
            $quotation = Quotation::query()->where('business_id', AppController::businessId())->lockForUpdate()->findOrFail($id);
            if ($this->isBilled($quotation)) {
                throw ValidationException::withMessages(['status' => 'This proforma is already billed. Cancel the sales invoice first.']);
            }
            $quotation->update(['status' => $status]);

            return $this->find($quotation->id);
        });
    }

    /** A draft sales invoice with the same items and prices. The user checks it and posts it. */
    public function convertToInvoice(int $id): SalesVoucher
    {
        return DB::transaction(function () use ($id) {
            $businessId = AppController::businessId();
            $quotation = Quotation::query()->where('business_id', $businessId)->with('items.product')->lockForUpdate()->findOrFail($id);

            if (in_array($quotation->status, ['cancelled', 'rejected'], true)) {
                throw ValidationException::withMessages(['document' => 'A cancelled proforma cannot be billed.']);
            }
            if ($existing = $this->linkedInvoices($businessId, [$quotation->quotation_number])->get($quotation->quotation_number)) {
                throw ValidationException::withMessages(['document' => "Invoice {$existing->invoice_number} is already made from this proforma."]);
            }
            if ($quotation->converted_sales_order_id) {
                throw ValidationException::withMessages(['document' => 'A sales order is already made from this proforma. Bill it from that order\'s delivery challan.']);
            }
            if ($quotation->items->contains(fn ($item) => $item->product && VoucherSerialService::tracked($item->product))) {
                throw ValidationException::withMessages(['document' => 'This proforma has serial-numbered goods; bill them from POS Billing so the serials can be picked.']);
            }

            $warehouse = Warehouse::query()->where('business_id', $businessId)->where('status', 'active')
                ->when($quotation->branch_id, fn ($q) => $q->where('branch_id', $quotation->branch_id))
                ->orderBy('id')->first();
            if (!$warehouse) {
                throw ValidationException::withMessages(['document' => 'Create an active warehouse for this branch first.']);
            }

            $customer = Customer::query()->where('business_id', $businessId)->findOrFail($quotation->customer_id);
            $walkIn = $customer->customer_type === 'walk_in';

            $sales = app(SalesService::class);
            $voucher = $sales->create([
                'branch_id' => $quotation->branch_id ?: $warehouse->branch_id,
                'warehouse_id' => $warehouse->id,
                'customer_id' => $customer->id,
                'invoice_date' => now()->toDateString(),
                'sale_type' => $walkIn ? 'cash' : 'credit',
                'invoice_type' => $customer->gstin ? 'tax_invoice' : 'retail_invoice',
                'tax_type' => $this->savedTaxType($quotation, $customer),
                'status' => 'draft',
                'reference_number' => $quotation->quotation_number,
                'remarks' => 'Proforma invoice ' . $quotation->quotation_number,
                'terms_and_conditions' => $quotation->terms_conditions,
                'voucher_discount_type' => (float) $quotation->discount_value > 0 ? $quotation->discount_type : null,
                'voucher_discount_value' => (float) $quotation->discount_value,
                'shipping_amount' => (float) $quotation->shipping_amount,
                'items' => $quotation->items->map(function ($item) {
                    $tax = $item->gst_snapshot ?: [];

                    return [
                        'product_id' => $item->product_id,
                        'product_variant_id' => $item->variant_id,
                        'batch_id' => $item->batch_id,
                        'unit_id' => $item->unit_id,
                        'quantity' => (float) $item->quantity,
                        'selling_rate' => (float) $item->unit_price,
                        'discount_type' => $tax['discount_type'] ?? ((float) $item->discount > 0 ? 'amount' : null),
                        'discount_value' => (float) ($tax['discount_value'] ?? $item->discount),
                        'gst_rate' => (float) ($tax['gst_rate'] ?? $item->product?->gst_rate),
                        'cess_rate' => (float) ($tax['cess_rate'] ?? $item->product?->cess_rate),
                        'tax_inclusive' => (bool) ($tax['tax_inclusive'] ?? false),
                        'remarks' => $this->lineDetail($item),
                    ];
                })->all(),
                'payments' => [],
            ]);

            $quotation->update(['status' => 'converted']);

            return $voucher;
        });
    }

    /** Data for the screen form. */
    public function present(Quotation $quotation): array
    {
        $invoice = $this->linkedInvoices($quotation->business_id, [$quotation->quotation_number])->get($quotation->quotation_number);

        return array_merge($this->summary($quotation, $invoice), [
            'branch_id' => $quotation->branch_id,
            'customer_id' => $quotation->customer_id,
            'customer' => $quotation->customer?->only(['id', 'customer_name', 'mobile', 'gstin', 'state_id', 'price_type']),
            // Filled only when it was chosen by hand, so changing the customer still picks the right tax.
            'tax_type' => $this->chosenTaxType($quotation),
            'discount_type' => $quotation->discount_type,
            'discount_value' => (float) $quotation->discount_value,
            'shipping_amount' => (float) $quotation->shipping_amount,
            'notes' => $quotation->notes,
            'terms_conditions' => $quotation->terms_conditions,
            'items' => $quotation->items->map(function ($item) {
                $tax = $item->gst_snapshot ?: [];

                return [
                    'product_id' => $item->product_id,
                    'product' => $item->product?->name ?: ($tax['product_name'] ?? 'Item'),
                    'sku' => $item->product?->sku,
                    'variant_id' => $item->variant_id,
                    'batch_id' => $item->batch_id,
                    'unit_id' => $item->unit_id,
                    'unit' => $tax['unit'] ?? 'PCS',
                    'description' => $this->lineDetail($item),
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'discount_type' => $tax['discount_type'] ?? ((float) $item->discount > 0 ? 'amount' : ''),
                    'discount_value' => (float) ($tax['discount_value'] ?? $item->discount),
                    'gst_rate' => (float) ($tax['gst_rate'] ?? $item->product?->gst_rate),
                    'cess_rate' => (float) ($tax['cess_rate'] ?? 0),
                    'tax_inclusive' => (bool) ($tax['tax_inclusive'] ?? false),
                ];
            })->values(),
        ]);
    }

    /** Data for the printed page, in the same shape as a sales invoice. */
    public function document(Quotation $quotation): array
    {
        $quotation->loadMissing(['customer', 'branch', 'items.product']);
        $customer = $quotation->customer;
        $items = $quotation->items->map(function ($item) {
            $tax = $item->gst_snapshot ?: [];

            return [
                'product' => $tax['product_name'] ?? ($item->product?->invoice_description ?: $item->product?->name ?: 'Item'),
                'remarks' => $this->lineDetail($item),
                'hsn_code_snapshot' => $tax['hsn_code'] ?? $item->product?->hsn_code,
                'quantity' => (float) $item->quantity,
                'unit' => $tax['unit'] ?? 'PCS',
                'selling_rate' => (float) $item->unit_price,
                'gst_rate' => (float) ($tax['gst_rate'] ?? 0),
                'taxable_amount' => (float) $item->taxable_amount,
                'line_total' => (float) $item->total,
            ];
        })->all();

        return [
            'business_id' => $quotation->business_id,
            'document_title' => 'Proforma Invoice',
            'invoice_number' => $quotation->quotation_number,
            'invoice_date' => $quotation->quotation_date?->toDateString(),
            'valid_until' => $quotation->valid_until?->toDateString(),
            'branch_address' => $quotation->branch?->address,
            'customer' => $customer?->customer_name,
            'customer_mobile' => $customer?->whatsapp_number ?: $customer?->mobile,
            'customer_gstin' => $customer?->gstin,
            'customer_city' => $customer?->city,
            'customer_pincode' => $customer?->pincode,
            'customer_state' => $customer?->state_id ? DB::table('states')->where('id', $customer->state_id)->value('name') : null,
            'billing_address' => $quotation->billing_address_snapshot ?: $customer?->billing_address,
            'shipping_address' => $quotation->shipping_address_snapshot ?: $customer?->shipping_address,
            'tax_type' => (float) $quotation->igst > 0 ? 'interstate' : 'intrastate',
            'subtotal' => (float) $quotation->subtotal,
            'discount_amount' => (float) $quotation->discount_amount,
            'shipping_amount' => (float) $quotation->shipping_amount,
            'round_off' => (float) $quotation->round_off,
            // Tax summary columns must add up even after a bill discount.
            'taxable_amount' => (float) $quotation->taxable_amount,
            'cgst_amount' => (float) $quotation->cgst,
            'sgst_amount' => (float) $quotation->sgst,
            'igst_amount' => (float) $quotation->igst,
            'cess_amount' => (float) $quotation->cess,
            'grand_total' => (float) $quotation->grand_total,
            'terms_and_conditions' => $quotation->terms_conditions,
            'notes' => $quotation->notes,
            'items' => $items,
            'tax_summary_items' => $this->afterBillDiscount($items, (float) $quotation->taxable_amount),
        ];
    }

    private function afterBillDiscount(array $items, float $taxable): array
    {
        $before = array_sum(array_column($items, 'taxable_amount'));
        $ratio = $before > 0 ? $taxable / $before : 1;

        return array_map(fn (array $item) => array_merge($item, [
            'taxable_amount' => round($item['taxable_amount'] * $ratio, 2),
            'line_total' => round($item['line_total'] * $ratio, 2),
        ]), $items);
    }

    private function summary(Quotation $quotation, ?object $invoice): array
    {
        $status = $quotation->status;
        if ($invoice) {
            $status = 'converted';
        } elseif ($status === 'converted' && !$quotation->converted_sales_order_id) {
            $status = 'sent'; // its invoice was cancelled, so it can be billed again
        }
        $expired = in_array($status, self::OPEN, true) && $quotation->valid_until && $quotation->valid_until->toDateString() < now()->toDateString();

        return [
            'id' => $quotation->id,
            'number' => $quotation->quotation_number,
            'quotation_date' => $quotation->quotation_date?->toDateString(),
            'valid_until' => $quotation->valid_until?->toDateString(),
            'customer_name' => $quotation->customer?->customer_name,
            'customer_mobile' => $quotation->customer?->mobile,
            'item_count' => $quotation->items->count(),
            'grand_total' => (float) $quotation->grand_total,
            'status' => $status,
            'expired' => $expired,
            'invoice' => $invoice ? ['id' => $invoice->id, 'number' => $invoice->invoice_number, 'status' => $invoice->status] : null,
            'sales_order_id' => $quotation->converted_sales_order_id,
        ];
    }

    /** A proforma whose invoice was cancelled is open again, in the list and its totals too. */
    private function reopenUnbilled(int $businessId): void
    {
        Quotation::query()
            ->where('business_id', $businessId)
            ->where('status', 'converted')
            ->whereNull('converted_sales_order_id')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('sales_vouchers')
                ->where('sales_vouchers.business_id', $businessId)
                ->whereColumn('sales_vouchers.reference_number', 'quotations.quotation_number')
                ->whereNotIn('sales_vouchers.status', ['cancelled', 'reversed']))
            ->update(['status' => 'sent']);
    }

    private function savedTaxType(Quotation $quotation, Customer $customer): string
    {
        if ((float) $quotation->igst > 0) {
            return 'interstate';
        }

        return (float) $quotation->cgst > 0 ? 'intrastate' : $this->taxTypeFor((int) $quotation->business_id, $customer);
    }

    private function chosenTaxType(Quotation $quotation): string
    {
        if (!$quotation->customer) {
            return '';
        }
        $saved = $this->savedTaxType($quotation, $quotation->customer);

        return $saved === $this->taxTypeFor((int) $quotation->business_id, $quotation->customer) ? '' : $saved;
    }

    private function isBilled(Quotation $quotation): bool
    {
        return (bool) $quotation->converted_sales_order_id
            || $this->linkedInvoices($quotation->business_id, [$quotation->quotation_number])->isNotEmpty();
    }

    /** Live sales invoices made from these proformas, keyed by proforma number. */
    private function linkedInvoices(int $businessId, array $numbers)
    {
        return DB::table('sales_vouchers')
            ->where('business_id', $businessId)
            ->whereIn('reference_number', $numbers ?: [''])
            ->whereNotIn('status', ['cancelled', 'reversed'])
            ->orderBy('id')
            ->get(['id', 'invoice_number', 'status', 'reference_number'])
            ->keyBy('reference_number');
    }

    /** Old quotations stored the product name as the description; that is not extra detail. */
    private function lineDetail($item): ?string
    {
        $detail = trim((string) $item->description);

        return $detail === '' || $detail === $item->product?->name ? null : $detail;
    }

    private function products(int $businessId, array $ids)
    {
        return Product::query()
            ->whereIn('id', $ids)
            ->where(fn ($q) => $q->where('business_id', $businessId)->orWhere('company_id', $businessId))
            ->where('status', 'active')
            ->get()
            ->keyBy('id');
    }

    private function taxTypeFor(int $businessId, Customer $customer): string
    {
        $state = DB::table('companies')->where('id', $businessId)->value('state');
        $stateId = $state ? DB::table('states')->where('name', $state)->value('id') : null;

        return $this->calculator->determineTaxType($stateId ? (int) $stateId : null, $customer->state_id ? (int) $customer->state_id : null);
    }

    private function nextNumber(int $businessId): string
    {
        $prefix = 'PI-' . date('Y') . '-';
        $last = Quotation::query()->where('business_id', $businessId)->where('quotation_number', 'like', $prefix . '%')
            ->lockForUpdate()->orderByDesc('quotation_number')->value('quotation_number');

        return $prefix . str_pad((string) ((int) substr((string) $last, strlen($prefix)) + 1), 5, '0', STR_PAD_LEFT);
    }
}
