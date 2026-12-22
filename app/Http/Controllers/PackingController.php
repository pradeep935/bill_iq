<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\PurchaseVoucher;
use App\Models\SalesVoucher;
use App\Models\StockLedger;
use App\Services\StockService;
use App\Support\ProductUnit;
use App\Support\SalePacks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PackingController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeAdmin($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'low'])],
            'sort' => ['nullable', Rule::in(['name', 'available', 'consumed'])],
            'history' => ['nullable', 'integer', 'min:1'],
            'edits' => ['nullable', 'boolean'],
        ]);
        $business = AppController::businessId();
        $scope = $this->products()->where('is_packing_material', true);
        $stock = StockLedger::query()->where('business_id', $business)
            ->whereIn('product_id', (clone $scope)->select('products.id'))
            ->groupBy('product_id')->selectRaw("product_id,
                SUM(CASE WHEN stock_status = 'saleable' THEN quantity_in - quantity_out ELSE 0 END) AS on_hand,
                SUM(CASE WHEN transaction_type IN ('purchase', 'goods_receipt', 'purchase_reversal', 'goods_receipt_reversal') THEN quantity_in - quantity_out ELSE 0 END) AS purchased,
                SUM(CASE WHEN transaction_type IN ('packing_consumption', 'packing_consumption_reversal') THEN quantity_out - quantity_in ELSE 0 END) AS consumed");
        $reserved = DB::table('stock_reservations')->where('business_id', $business)->where('status', 'active')
            ->groupBy('product_id')->selectRaw('product_id, SUM(reserved_quantity - fulfilled_quantity - released_quantity) AS reserved');
        $available = '(COALESCE(packing_stock.on_hand, 0) - COALESCE(packing_reserved.reserved, 0))';
        $low = "$available <= COALESCE(NULLIF(products.reorder_stock, 0), products.reorder_level, 0)";
        $query = (clone $scope)->leftJoinSub($stock, 'packing_stock', 'packing_stock.product_id', '=', 'products.id')
            ->leftJoinSub($reserved, 'packing_reserved', 'packing_reserved.product_id', '=', 'products.id');

        $summary = (clone $query)->toBase()->selectRaw("COUNT(*) AS materials,
            SUM(CASE WHEN products.status = 'active' AND $low THEN 1 ELSE 0 END) AS low_stock")->first();
        $byUnit = (clone $query)->toBase()->selectRaw("products.unit, units.code, SUM($available) AS available,
            SUM(COALESCE(packing_stock.consumed, 0)) AS consumed")
            ->leftJoin('units', 'units.id', '=', 'products.unit_id')
            ->groupBy('products.unit', 'units.code')->orderBy('products.unit')->get();

        $materials = $query->with('unit')->select('products.*')
            ->selectRaw("$available AS available, COALESCE(packing_stock.on_hand, 0) AS on_hand, COALESCE(packing_stock.purchased, 0) AS purchased,
                COALESCE(packing_stock.consumed, 0) AS consumed, CASE WHEN $low THEN 1 ELSE 0 END AS low_stock")
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where(fn ($match) => $match
                ->where('products.name', 'like', "%$term%")->orWhere('products.sku', 'like', "%$term%")
                ->orWhere('products.packing_size', 'like', "%$term%")))
            ->when(($filters['status'] ?? null) === 'low', fn ($q) => $q->where('products.status', 'active')->whereRaw($low))
            ->when(in_array($filters['status'] ?? null, ['active', 'inactive'], true), fn ($q) => $q->where('products.status', $filters['status']))
            ->orderBy(match ($filters['sort'] ?? 'name') {
                'available' => 'available',
                'consumed' => 'consumed',
                default => 'products.name',
            }, ($filters['sort'] ?? 'name') === 'consumed' ? 'desc' : 'asc')
            ->orderBy('products.id')->paginate(15)->withQueryString()->through(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'size' => $product->packing_size,
                'unit' => ProductUnit::name($product),
                'sku' => $product->sku,
                'status' => $product->status,
                'available' => (float) $product->available,
                'on_hand' => (float) $product->on_hand,
                'purchased' => (float) $product->purchased,
                'consumed' => (float) $product->consumed,
                'low_stock' => (bool) $product->low_stock,
            ]);

        $movements = StockLedger::query()->where('business_id', $business)
            ->whereIn('product_id', (clone $scope)->select('products.id'))
            ->when($filters['history'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            // Editing a purchase reverses the old version ("<no>-R1") and posts it again. Those old lines cancel each
            // other out, so they are left out unless asked for.
            ->unless($filters['edits'] ?? false, fn ($q) => $q->whereNotExists(fn ($old) => $old->selectRaw('1')
                ->from('purchase_vouchers as edited')
                ->whereColumn('edited.id', 'stock_ledgers.reference_id')
                ->where('stock_ledgers.reference_type', PurchaseVoucher::class)
                ->where('edited.voucher_number', 'like', '%-R_%')
                ->whereRaw('(SELECT ABS(SUM(pair.quantity_in - pair.quantity_out)) FROM stock_ledgers AS pair
                    WHERE pair.reference_type = stock_ledgers.reference_type AND pair.reference_id = stock_ledgers.reference_id
                    AND pair.product_id = stock_ledgers.product_id) < 0.0005')))
            ->whereIn('transaction_type', ['purchase', 'purchase_reversal', 'goods_receipt', 'goods_receipt_reversal',
                'purchase_return', 'purchase_return_reversal', 'packing_consumption', 'packing_consumption_reversal'])
            ->with(['product:id,name', 'creator:id,name'])->latest('id')->paginate(20, ['*'], 'movement_page')->withQueryString();
        $references = app(StockService::class)->stockReferenceNumbers($movements->getCollection());
        $movements->through(fn ($row) => [
            'id' => $row->id,
            'material' => $row->product?->name,
            'type' => $row->transaction_type,
            'quantity' => (float) $row->quantity_in - (float) $row->quantity_out,
            'reference' => $references[$row->reference_type . ':' . $row->reference_id] ?? "#{$row->reference_id}",
            'sale_id' => $row->reference_type === SalesVoucher::class ? $row->reference_id : null,
            'date' => $row->transaction_date?->format('Y-m-d'),
            'recorded_at' => $row->created_at?->format('Y-m-d H:i'),
            'user' => $row->creator?->name,
        ]);

        return Inertia::render('Inventory/Packing', [
            'page' => 'packing-management',
            'title' => 'Packing Management',
            'filters' => $filters,
            'materials' => $materials,
            'summary' => $summary,
            'byUnit' => $byUnit,
            'movements' => $movements,
        ]);
    }

    public function lookup(Request $request)
    {
        $this->authorizeAdmin($request);
        $input = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'materials' => ['boolean']]);
        $materials = (bool) ($input['materials'] ?? false);

        return $this->products()->where('is_packing_material', $materials)->with('unit')
            ->where(fn ($q) => $q->where('name', 'like', '%' . ($input['search'] ?? '') . '%')
                ->orWhere('sku', 'like', '%' . ($input['search'] ?? '') . '%'))
            ->orderBy('name')->limit(30)->get()->map(fn (Product $product) => [
                'id' => $product->id, 'name' => $product->name, 'sku' => $product->sku,
                'size' => $product->packing_size, 'unit' => ProductUnit::name($product),
            ]);
    }

    public function rules(Request $request, int $product)
    {
        $this->authorizeAdmin($request);
        $item = $this->products()->where('is_packing_material', false)->with(['variantItems', 'packingRules.material.unit'])->findOrFail($product);

        return [
            'automatic' => (bool) $item->auto_consume_packing,
            'variants' => $item->variantItems->map->only(['id', 'sku']),
            'packs' => collect(SalePacks::clean($item->sale_packs))->filter(fn ($pack) => isset($pack['pack_price']))->values(),
            'rules' => $item->packingRules->map(fn ($rule) => $rule->only(['material_id', 'product_variant_id', 'pack_factor', 'quantity', 'capacity', 'enabled']) + [
                'name' => $rule->material->name,
                'unit' => ProductUnit::name($rule->material),
            ]),
        ];
    }

    public function saveRules(Request $request, int $product)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'automatic' => ['required', 'boolean'],
            'rules' => ['present', 'array', 'max:100'],
            'rules.*.material_id' => ['required', 'integer', 'min:1'],
            'rules.*.product_variant_id' => ['nullable', 'integer', 'min:1'],
            'rules.*.pack_factor' => ['nullable', 'numeric', 'min:0.001', 'decimal:0,3'],
            'rules.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:1000000', 'decimal:0,3'],
            'rules.*.capacity' => ['nullable', 'numeric', 'min:0.001', 'max:1000000', 'decimal:0,3'],
            'rules.*.enabled' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($product, $data) {
            $item = $this->products()->where('is_packing_material', false)->lockForUpdate()->findOrFail($product);
            $variants = $item->variantItems()->pluck('id')->all();
            $factors = collect(SalePacks::clean($item->sale_packs))->filter(fn ($pack) => isset($pack['pack_price']))
                ->pluck('quantity')->map(fn ($factor) => (float) $factor)->all();
            $materials = $this->products()->where('is_packing_material', true)
                ->whereIn('id', array_column($data['rules'], 'material_id'))->pluck('id')->all();
            $seen = [];
            foreach ($data['rules'] as $index => $rule) {
                $variant = (int) ($rule['product_variant_id'] ?? 0);
                $factor = (float) ($rule['pack_factor'] ?? 0);
                $material = (int) $rule['material_id'];
                $key = "$variant:$factor:$material";
                if (isset($seen[$key]) || !in_array($material, $materials)
                    || ($variant && !in_array($variant, $variants)) || ($factor && !in_array($factor, $factors, true))) {
                    throw ValidationException::withMessages(["rules.$index.material_id" => 'Choose a valid material, variant and sale pack. Use each material once per variant and pack.']);
                }
                $seen[$key] = true;
            }

            $item->update(['auto_consume_packing' => $data['automatic']]);
            $item->packingRules()->delete();
            $item->packingRules()->createMany($data['rules']);
        });

        return ['message' => 'Packing configuration saved.'];
    }

    private function products()
    {
        $business = AppController::businessId();

        return Product::query()->where(fn ($q) => $q->where('products.business_id', $business)
            ->orWhere('products.company_id', $business));
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin() || $request->user()?->isSuperAdmin(), 403);
    }
}
