<?php

namespace App\Services;

use App\Http\Requests\ProductMasterRequest;
use App\Http\Requests\PurchaseVoucherRequest;
use App\Http\Requests\SupplierRequest;
use App\Models\Product;
use App\Models\PurchaseImport;
use App\Models\PurchaseItem;
use App\Models\PurchaseVoucher;
use App\Models\Supplier;
use App\Support\PackPurchase;
use App\Support\ProductUnit;
use App\Support\SalePacks;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PurchaseImportService
{
    public const TOTALS = ['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'round_off', 'grand_total'];

    private function products(int $business)
    {
        return Product::where(fn ($q) => $q->where('business_id', $business)
            ->orWhere(fn ($q) => $q->whereNull('business_id')->where('company_id', $business)))
            ->where('status', 'active')->where('product_type', 'goods')->where('item_type', 'stock');
    }

    private function signature(array $row): string
    {
        return hash('sha256', mb_strtolower(trim($row['name']).'|'.trim($row['unit'] ?? '').'|'.trim($row['packing'] ?? '')));
    }

    private function factor(Product $product, array $row): ?float
    {
        $unit = mb_strtoupper(trim($row['unit'] ?? ''));
        if (! $unit) {
            return null;
        }
        $base = trim((string) $product->getRawOriginal('unit'));
        if (! $base && ! $product->unit_id) {
            return null;
        }
        if ($unit === mb_strtoupper(ProductUnit::name($product))) {
            return 1;
        }
        $factors = [];
        $pack = PackPurchase::of($product);
        if ($pack && in_array($unit, [$pack['code'], mb_strtoupper($pack['name'])], true)) {
            $factors[] = $pack['size'];
        }
        foreach (SalePacks::clean($product->sale_packs) as $sale) {
            $label = mb_strtoupper($sale['label']);
            if (isset($sale['pack_price']) && $label && ($unit === $label ||
                (in_array($unit, ['PACK', 'PKT', 'PACKET']) && mb_strtoupper(trim($row['packing'] ?? '')) === $label))) {
                $factors[] = $sale['quantity'];
            }
        }

        return count(array_unique($factors)) === 1 ? (float) $factors[0] : null;
    }

    public function matches(int $business, array $data, array $options): array
    {
        $suppliers = Supplier::where('business_id', $business)->where('status', 'active');
        $gst = strtoupper(trim($data['gstin'] ?? ''));
        $mobile = trim($data['mobile'] ?? '');
        $name = trim($data['supplier_name'] ?? '');
        $supplier = (int) ($data['supplier_id'] ?? 0);
        if (! $supplier && $options['recognize'] && ($gst || ($name && $mobile))) {
            $found = $gst ? (clone $suppliers)->where('gstin', $gst) : (clone $suppliers)->where('mobile', $mobile)->where('supplier_name', $name);
            $ids = $found->limit(2)->pluck('id');
            if ($ids->count() === 1) {
                $supplier = $ids->first();
            }
        }
        $suggestions = $name ? $suppliers->where('supplier_name', 'like', '%'.explode(' ', $name)[0].'%')->limit(8)->get(['id', 'supplier_name']) : [];
        $items = [];
        foreach ($data['items'] ?? [] as $row) {
            $term = trim($row['name'] ?? '');
            $productId = (int) ($row['product_id'] ?? 0);
            $signature = $this->signature($row + ['name' => '']);
            $learned = $supplier ? DB::table('purchase_import_aliases')->where(['business_id' => $business, 'supplier_id' => $supplier, 'signature' => $signature])->first() : null;
            $exact = $term ? $this->products($business)->where(fn ($q) => $q->where('name', $term)->orWhere('sku', $term))->limit(2)->pluck('id') : collect();
            $conflict = $learned && $exact->isNotEmpty() && ! $exact->contains($learned->product_id);
            $mapping = $learned ? json_decode($learned->mapping, true) : [];
            if (! $productId && ! $conflict && empty($row['create_product'])) {
                $productId = $learned->product_id ?? ($exact->count() === 1 ? $exact->first() : 0);
            }
            $candidates = $this->products($business)->where(function ($q) use ($productId, $term, $exact) {
                $q->whereKey($productId)->orWhereIn('id', $exact);
                if ($term !== '') {
                    $q->orWhere('name', 'like', '%'.explode(' ', $term)[0].'%');
                }
            })->orderByRaw('case when id = ? then 0 else 1 end', [$productId])->limit(8)->get();
            $product = $candidates->firstWhere('id', $productId);
            $variant = $row['product_variant_id'] ?? null;
            $previous = null;
            $variants = [];
            $factor = null;
            $unit = null;
            if ($product) {
                $unit = ProductUnit::name($product);
                $variants = $product->variantItems()->where('business_id', $business)->get(['id', 'sku', 'barcode']);
                if (! $variant && $learned && $product->id == $learned->product_id &&
                    $variants->contains('id', $mapping['product_variant_id'] ?? null)) {
                    $variant = $mapping['product_variant_id'];
                }
                if (! $variant && filled($row['packing'] ?? null)) {
                    $matching = $variants->filter(fn ($v) => in_array($row['packing'], [$v->sku, $v->barcode], true));
                    if ($matching->count() === 1) {
                        $variant = $matching->first()->id;
                    }
                }
                if ($options['convert']) {
                    $factor = $this->factor($product, $row);
                }
                $previous = DB::table('purchase_items as i')->join('purchase_vouchers as v', 'v.id', '=', 'i.purchase_voucher_id')
                    ->where('v.business_id', $business)->whereIn('v.status', ['approved', 'confirmed', 'posted'])
                    ->when($supplier, fn ($q) => $q->where('v.supplier_id', $supplier))
                    ->where('i.product_id', $product->id)->where('i.product_variant_id', $variant ?: null)
                    ->orderByDesc('v.purchase_date')->orderByDesc('v.id')->value('i.purchase_rate');
            }
            $items[] = [
                'product_id' => $product?->id, 'unit' => $unit, 'factor' => $factor, 'previous' => $previous, 'variants' => $variants, 'variant' => $variant,
                'previous_factor' => $mapping['factor'] ?? null,
                'conflict' => $conflict, 'learned' => (bool) $learned, 'suggestions' => $candidates->map->only(['id', 'name', 'sku'])->values(),
                'new' => $options['prepare_products'] && ! $product && ! $candidates->count(),
            ];
        }

        return ['supplier_id' => $supplier ?: null, 'suppliers' => $suggestions, 'items' => $items, 'duplicates' => $this->duplicates($business, $supplier, $data)];
    }

    private function duplicates(int $business, int $supplier, array $data)
    {
        if (! $supplier || empty($data['invoice_number'])) {
            return collect();
        }

        return PurchaseVoucher::where('business_id', $business)->where('supplier_id', $supplier)
            ->whereNotIn('status', ['cancelled', 'reversed'])->where(function ($q) use ($data) {
                $q->whereRaw('lower(trim(supplier_invoice_number)) = ?', [mb_strtolower(trim($data['invoice_number']))]);
                if (! empty($data['invoice_date']) && is_numeric($data['grand_total'] ?? null)) {
                    $q->orWhere(fn ($q) => $q->whereDate('supplier_invoice_date', $data['invoice_date'])->where('grand_total', $data['grand_total']));
                }
            })->limit(10)->get(['id', 'voucher_number', 'supplier_invoice_number', 'supplier_invoice_date', 'grand_total', 'status']);
    }

    private function validateForm(string $type, array $data): array
    {
        $form = $type::create('/', 'POST', $data);
        $form->setContainer(app())->setRedirector(app('redirect'))->setUserResolver(fn () => auth()->user());
        $form->validateResolved();

        return $form->validated();
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['review' => $message]);
        }
    }

    public function submit(int $business, int $id, array $data, array $permissions): int
    {
        return DB::transaction(function () use ($business, $id, $data, $permissions) {
            // Serialize imports for this business, including concurrent creation of the same new supplier.
            DB::table('companies')->where('id', $business)->lockForUpdate()->firstOrFail();
            $bill = PurchaseImport::where('business_id', $business)->lockForUpdate()->findOrFail($id);
            if ($bill->voucher_id) {
                return $bill->voucher_id;
            }
            $this->check(in_array($bill->status, ['ready', 'failed']) && ! $bill->purged_at, 'Wait for processing to finish.');
            if (! empty($bill->extraction['fields']['conflict'])) {
                $this->check(($data['confirm_single'] ?? false) === true, 'Verify that the original pages refer to a single invoice.');
            }
            $rules = [
                'reviewed' => 'accepted', 'invoice_number' => 'required|string|max:100', 'invoice_date' => 'required|date_format:Y-m-d',
                'items' => 'required|array|list|min:1|max:300', 'items.*' => 'array', 'items.*.name' => 'required|string|max:255',
                'items.*.unit' => 'required|string|max:30', 'items.*.packing' => 'nullable|string|max:100',
                'items.*.quantity' => 'required|numeric|gt:0|max:1000000', 'items.*.rate' => 'required|numeric|min:0|max:100000000',
                'items.*.factor' => 'required|numeric|gt:0|max:1000000', 'items.*.discount_value' => 'required|numeric|min:0',
                'items.*.gst_rate' => 'required|numeric|between:0,100', 'items.*.line_total' => 'nullable|numeric|min:0',
                'items.*.product_id' => 'nullable|integer', 'items.*.product_variant_id' => 'nullable|integer',
                'items.*.tax_inclusive' => 'nullable|boolean', 'items.*.create_product' => 'nullable|boolean',
                'items.*.confirm_new' => 'nullable|boolean', 'items.*.confirm_factor' => 'nullable|boolean',
                'items.*.learn' => 'nullable|boolean', 'items.*.replace_alias' => 'nullable|boolean',
                'items.*.new_product' => 'nullable|array', 'supplier_id' => 'nullable|integer', 'create_supplier' => 'nullable|boolean',
                'gstin' => 'nullable|string|max:15', 'duplicate_reason' => 'nullable|string|max:500', 'conversion_note' => 'nullable|string|max:500',
                'tax_type' => 'required|in:intrastate,interstate,exempt', 'purchase_type' => 'required|in:credit,cash',
            ];
            foreach (self::TOTALS as $key) {
                $rules[$key] = 'required|numeric|between:-1,999999999999';
            }
            Validator::make($data, $rules)->validate();
            $actor = auth()->id();
            if (! empty($data['create_supplier'])) {
                abort_unless(in_array('supplier', $permissions), 403);
                $supplier = app(SupplierService::class)->create($this->validateForm(SupplierRequest::class,
                    Arr::only($data, ['supplier_name', 'mobile', 'gstin', 'city', 'billing_address']) + ['status' => 'active', 'opening_balance_type' => 'credit']));
                PurchaseImport::record($business, $actor, 'Supplier created', $id, ['id' => $supplier->id]);
            } else {
                $supplier = Supplier::where('business_id', $business)->where('status', 'active')->lockForUpdate()->findOrFail($data['supplier_id'] ?? 0);
            }
            $this->check(empty($data['gstin']) || strtoupper($data['gstin']) === strtoupper((string) $supplier->gstin), 'Supplier GSTIN does not match.');
            $duplicates = $this->duplicates($business, $supplier->id, $data);
            $same = PurchaseImport::where('business_id', $business)->where('fingerprint', $bill->fingerprint)->whereNotNull('voucher_id')->exists();
            if ($same || $duplicates->count()) {
                $this->check(mb_strlen(trim($data['duplicate_reason'] ?? '')) >= 8, 'Possible duplicate bill. Verify the original and explain why another entry is needed.');
                PurchaseImport::record($business, $actor, 'Duplicate detected', $id, ['matches' => $duplicates->pluck('id')]);
            }
            $items = [];
            $new = 0;
            foreach ($data['items'] as $index => $row) {
                $line = 'Row '.($index + 1).': ';
                $factor = (float) $row['factor'];
                $quantity = round($row['quantity'] * $factor, 3);
                $rate = round($row['rate'] / $factor, 2);
                $this->check($quantity > 0 && abs($quantity - $row['quantity'] * $factor) < 0.000001
                    && round($quantity * $rate, 2) === round($row['quantity'] * $row['rate'], 2), $line.'Conversion loses quantity or value at stock precision.');
                $this->check($row['discount_value'] <= round($quantity * $rate, 2) && round($row['discount_value'], 2) == $row['discount_value'], $line.'Check discount value and precision.');
                $this->check($data['tax_type'] !== 'exempt' || (float) $row['gst_rate'] === 0.0, $line.'Exempt invoices require zero GST.');
                if (! empty($row['create_product'])) {
                    abort_unless(in_array('product', $permissions), 403);
                    $this->check(! empty($row['confirm_new']), $line.'Confirm new product creation.');
                    $this->check(! $this->products($business)->where('name', $row['name'])->exists(), $line.'Product name already exists. Map it or use a distinct name.');
                    $cost = (new PurchaseItem(['purchase_rate'=>$rate,'tax_inclusive'=>$row['tax_inclusive'] ?? false,'gst_rate'=>$row['gst_rate']]))->netRate();
                    $input = Arr::only($row['new_product'] ?? [], ['sku', 'unit', 'selling_price', 'taxability']) + [
                        'name' => $row['name'], 'cost_price' => $cost, 'product_type' => 'goods', 'item_type' => 'stock', 'status' => 'active',
                        'gst_rate' => $row['gst_rate'], 'hsn_code' => $row['hsn_code'] ?? null, 'tracking_type' => 'none', 'reverse_charge' => 'no',
                    ];
                    $this->check(($input['taxability'] ?? '') === 'taxable' || (float)$row['gst_rate'] === 0.0,
                        $line.'Verify the GST rate and new product taxability.');
                    $product = app(ProductMasterService::class)->create($this->validateForm(ProductMasterRequest::class, $input));
                    $new++;
                    PurchaseImport::record($business, $actor, 'Products created', $id, ['id' => $product->id]);
                } else {
                    $product = $this->products($business)->lockForUpdate()->findOrFail($row['product_id'] ?? 0);
                }
                $known = $this->factor($product, $row);
                $this->check(filled($product->getRawOriginal('unit')) || $product->unit_id, $line.'Set the stock unit in Product Master first.');
                $this->check($known !== null ? abs($known - $factor) < 0.000001 : (! empty($row['confirm_factor']) && filled($data['conversion_note'] ?? null)),
                    $line.'Verify the stock conversion against Product Master or document an unknown conversion.');
                $this->check(! $product->variantItems()->where('business_id', $business)->exists() || ! empty($row['product_variant_id']), $line.'Select a variant.');
                $this->check(! $product->expiry_required || ! empty($row['expiry_date']), $line.'Enter the expiry date.');
                $this->check(! $product->serial_required && ! in_array($product->tracking_type, ['serial', 'imei']), $line.'Use manual entry for serial-tracked goods.');
                $items[] = Arr::only($row, ['product_variant_id', 'hsn_code', 'batch_number', 'expiry_date', 'gst_rate', 'tax_inclusive', 'discount_value']) + [
                    // Read the saved unit on this transaction. An earlier rolled-back creation can leave a stale lookup ID.
                    'product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity' => $quantity, 'purchase_rate' => $rate, 'discount_type' => 'amount',
                ];
                $data['items'][$index]['product_id'] = $product->id;
                $data['items'][$index]['stock_unit'] = ProductUnit::name($product);
            }
            $payload = $this->validateForm(PurchaseVoucherRequest::class, Arr::only($data, ['branch_id', 'warehouse_id', 'purchase_type', 'tax_type']) + [
                'supplier_invoice_number' => trim($data['invoice_number']), 'supplier_invoice_date' => $data['invoice_date'],
                'purchase_date' => $data['invoice_date'], 'supplier_id' => $supplier->id, 'status' => 'approved', 'items' => $items,
            ]);
            if (! empty($payload['warehouse_id'])) {
                $this->check(DB::table('warehouses')->where('business_id', $business)->where('id', $payload['warehouse_id'])
                    ->where('branch_id', $payload['branch_id'] ?? null)->exists(), 'Warehouse does not belong to the selected branch.');
            }
            $state = app(PurchaseService::class)->businessStateId($business);
            if ($data['tax_type'] !== 'exempt' && $state && $supplier->state_id) {
                $this->check($data['tax_type'] === app(PurchaseCalculationService::class)->determineTaxType($state, $supplier->state_id),
                    'Tax split differs from the company and supplier states.');
            }
            $totals = app(PurchaseCalculationService::class)->calculateVoucherTotals($payload);
            foreach (self::TOTALS as $key) {
                $this->check(abs($totals[$key] - $data[$key]) < 0.005, "$key does not match the calculated amount ".$totals[$key]);
            }
            foreach ($totals['items'] as $i => $item) {
                $expected = $data['items'][$i]['line_total'] ?? null;
                $this->check($expected === null || abs($expected - $item['line_total']) < 0.005, 'Row '.($i + 1).' total differs from the invoice.');
            }
            $voucher = app(PurchaseService::class)->create($payload);
            $data['supplier_id'] = $supplier->id;
            $bill->update(['status' => 'submitted', 'voucher_id' => $voucher->id, 'supplier_id' => $supplier->id, 'supplier_name' => $supplier->supplier_name,
                'review' => $data, 'invoice_number' => $data['invoice_number'], 'amount' => $totals['grand_total'], 'new_products' => $new,
                'duplicate' => $bill->duplicate || $same || $duplicates->count(), 'completed_at' => now(), 'progress' => 100]);
            foreach ($data['items'] as $index => $row) {
                if (empty($row['learn']) || ! in_array('settings', $permissions)) {
                    continue;
                }
                $key = ['business_id' => $business, 'supplier_id' => $supplier->id, 'signature' => $this->signature($row)];
                $alias = DB::table('purchase_import_aliases')->where($key)->first();
                $this->check(! $alias || $alias->product_id == $row['product_id'] || ! empty($row['replace_alias']), 'Confirm replacement of conflicting supplier learning.');
                DB::table('purchase_import_aliases')->updateOrInsert($key, [
                    'product_id' => $row['product_id'], 'import_id' => $id,
                    'mapping' => json_encode(Arr::only($row,['unit', 'packing', 'factor', 'rate', 'product_variant_id']) + [
                        'columns' => $bill->extraction['pages'][0]['columns'] ?? [], 'invoice_pattern' => preg_replace('/\d+/','#',$data['invoice_number']),
                    ],JSON_THROW_ON_ERROR),
                ]);
            }
            PurchaseImport::record($business,$actor,'Submitted',$id,['voucher_id' => $voucher->id]);

            return $voucher->id;
        });
    }
}
