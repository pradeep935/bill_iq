<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Branch;
use App\Models\DeliveryChallan;
use App\Models\GoodsReceipt;
use App\Models\LocationTransferVoucher;
use App\Models\OpeningStockVoucher;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariantItem;
use App\Models\ProductionOrder;
use App\Models\PurchaseReturnVoucher;
use App\Models\PurchaseVoucher;
use App\Models\SalesReturnVoucher;
use App\Models\SalesVoucher;
use App\Models\StockAdjustmentVoucher;
use App\Models\StockCountSession;
use App\Models\StockLedger;
use App\Models\StockTransferVoucher;
use App\Models\Warehouse;
use App\Models\WarehouseLocation;
use App\Models\WarehouseProductStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class StockService
{
    public const TYPES = [
        'opening_stock',
        'opening_stock_reversal',
        'purchase',
        'sale',
        'packing_consumption',
        'purchase_return',
        'sales_return',
        'stock_adjustment_in',
        'stock_adjustment_out',
        'physical_count_gain',
        'physical_count_shortage',
        'stock_transfer_in',
        'stock_transfer_out',
        'batch_transfer_in',
        'batch_transfer_out',
        'stock_in_transit_in',
        'stock_in_transit_out',
        'damaged_stock',
        'expired_stock',
        'lost_stock',
        'theft_stock',
        'stock_reclassification_in',
        'stock_reclassification_out',
        'location_transfer',
        'delivery_challan',
        'goods_receipt',
        'production_consumption',
        'production_output',
        'manufacturing_consumption',
        'manufacturing_output',
        'manufacturing_wastage',
    ];

    public function getCurrentStock(array $scope): float
    {
        return $this->getConditionStock($scope, $scope['stock_status'] ?? 'saleable');
    }

    public function getConditionStock(array $scope, string $condition): float
    {
        // Posting must read committed quantities even if its transaction already
        // performed a non-locking read (MySQL REPEATABLE READ).
        if (DB::transactionLevel() > 0) {
            return (float) $this->baseLedgerQuery(array_merge($scope, ['stock_status' => $condition]))
                ->lockForUpdate()->get(['quantity_in', 'quantity_out'])
                ->sum(fn ($row) => (float) $row->quantity_in - (float) $row->quantity_out);
        }
        return $this->quantityQuery(array_merge($scope, ['stock_status' => $condition]))->value('available_quantity') ?: 0.0;
    }

    public function getPhysicalStock(array $scope): float
    {
        $scopeWithoutCondition = $scope;
        unset($scopeWithoutCondition['stock_status']);

        return $this->quantityQuery(array_merge($scopeWithoutCondition, ['exclude_stock_statuses' => ['lost']]))->value('available_quantity') ?: 0.0;
    }

    public function getActiveReservedQuantity(array $scope, ?int $excludeReferenceId = null, bool $lock = false): float
    {
        $query = DB::table('stock_reservations')
            ->where('business_id', (int) ($scope['business_id'] ?? AppController::businessId()))
            ->where('status', 'active')
            ->where('product_id', $scope['product_id'])
            ->when(array_key_exists('branch_id', $scope), fn ($q) => $q->where('branch_id', $scope['branch_id']))
            ->when(array_key_exists('warehouse_id', $scope), fn ($q) => $q->where('warehouse_id', $scope['warehouse_id']))
            ->when(array_key_exists('product_variant_id', $scope), fn ($q) => $q->where('product_variant_id', $scope['product_variant_id']))
            ->when(array_key_exists('batch_id', $scope), fn ($q) => $q->where('batch_id', $scope['batch_id']))
            // The excluded document is a sales order; an online order with the same number still holds its stock.
            ->when($excludeReferenceId, fn ($q) => $q->where(fn ($other) => $other
                ->where('reference_id', '!=', $excludeReferenceId)->orWhere('reference_type', '!=', \App\Models\SalesOrder::class)));

        if ($lock) {
            return (float) $query->lockForUpdate()->get(['reserved_quantity', 'fulfilled_quantity', 'released_quantity'])
                ->sum(fn ($row) => (float) $row->reserved_quantity - (float) $row->fulfilled_quantity - (float) $row->released_quantity);
        }

        return (float) $query
            ->selectRaw('COALESCE(SUM(reserved_quantity - fulfilled_quantity - released_quantity), 0) as quantity')
            ->value('quantity');
    }

    public function getAvailableToSell(array $scope, ?int $excludeReservationReferenceId = null, bool $lockReservations = false): float
    {
        $eligibleScope = $scope;
        $eligibleScope['sale_eligible'] = true;
        $eligibleScope['stock_status'] = 'saleable';
        // A locking read must reach the ledger rows, even under an earlier
        // repeatable-read snapshot. An aggregate over a derived table is insufficient.
        $onHand = $lockReservations && DB::transactionLevel() > 0
            ? $this->baseLedgerQuery($eligibleScope)->lockForUpdate()->get(['quantity_in', 'quantity_out'])
                ->sum(fn ($row) => (float) $row->quantity_in - (float) $row->quantity_out)
            : $this->quantityQuery($eligibleScope)->value('available_quantity');
        return max(0, round(
            (float) $onHand
                - $this->getActiveReservedQuantity($scope, $excludeReservationReferenceId, $lockReservations), 3
        ));

    }

    /** Available to sell for many products in two queries, for lists. @return array<int, float> by product id */
    public function availableToSellMany(array $scope, array $productIds): array
    {
        if (!$productIds) {
            return [];
        }
        unset($scope['product_id']);
        $onHand = $this->baseLedgerQuery($scope + ['sale_eligible' => true, 'stock_status' => 'saleable'])
            ->whereIn('product_id', $productIds)->groupBy('product_id')
            ->selectRaw('product_id, COALESCE(SUM(quantity_in), 0) - COALESCE(SUM(quantity_out), 0) as quantity')->pluck('quantity', 'product_id');
        $reserved = DB::table('stock_reservations')->where('business_id', $scope['business_id'])->where('status', 'active')
            ->when(isset($scope['branch_id']), fn ($q) => $q->where('branch_id', $scope['branch_id']))
            ->when(isset($scope['warehouse_id']), fn ($q) => $q->where('warehouse_id', $scope['warehouse_id']))
            ->whereIn('product_id', $productIds)->groupBy('product_id')
            ->selectRaw('product_id, SUM(reserved_quantity - fulfilled_quantity - released_quantity) as quantity')->pluck('quantity', 'product_id');

        return collect($productIds)->mapWithKeys(fn ($id) => [(int) $id => max(0, round((float) ($onHand[$id] ?? 0) - (float) ($reserved[$id] ?? 0), 3))])->all();
    }

    public function getBranchStock(int $businessId, int $branchId, int $productId): float
    {
        return $this->getCurrentStock([
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'product_id' => $productId,
        ]);
    }

    public function getWarehouseStock(int $businessId, ?int $branchId, int $warehouseId, int $productId): float
    {
        return $this->getCurrentStock([
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
        ]);
    }

    public function getVariantStock(int $businessId, int $productId, int $variantId): float
    {
        return $this->getCurrentStock([
            'business_id' => $businessId,
            'product_id' => $productId,
            'product_variant_id' => $variantId,
        ]);
    }

    public function getBatchStock(int $businessId, int $productId, int $batchId): float
    {
        return $this->getCurrentStock([
            'business_id' => $businessId,
            'product_id' => $productId,
            'batch_id' => $batchId,
        ]);
    }

    public function increaseStock(array $data): StockLedger
    {
        return DB::transaction(function () use ($data) {
            $data['quantity_in'] = (float) ($data['quantity'] ?? $data['quantity_in'] ?? 0);
            $data['quantity_out'] = 0;

            return $this->createLedgerEntry($data);
        });
    }

    public function decreaseStock(array $data): StockLedger
    {
        return DB::transaction(function () use ($data) {
            $this->productForScope($data);
            $data['quantity_out'] = (float) ($data['quantity'] ?? $data['quantity_out'] ?? 0);
            $data['quantity_in'] = 0;

            // allow_shortfall: an edited invoice putting back the quantity it already held.
            if (empty($data['allow_shortfall'])) {
                $this->validateAvailableStock($data, $data['quantity_out']);
            }

            return $this->createLedgerEntry($data);
        });
    }

    public function validateAvailableStock(array $scope, float $requiredQuantity): void
    {
        $product = $this->productForScope($scope);

        if (empty($scope['batch_id']) && !$product->is_packing_material && (bool) ($product->allow_negative_stock ?? false)) {
            return;
        }

        $available = $this->getCurrentStock($scope);

        if ($available < $requiredQuantity) {
            throw new StockShortfallException($this->shortStockMessage($product, $available, $requiredQuantity),
                $this->shortfallDetails($scope, $product, $available, $requiredQuantity, 'saleable_on_hand'));
        }
    }

    public function validateAvailableToSell(array $scope, float $requiredQuantity, ?int $excludeReservationReferenceId = null, bool $lockReservations = false): void
    {
        $product = $this->productForScope($scope);

        if (empty($scope['batch_id']) && !$product->is_packing_material && (bool) ($product->allow_negative_stock ?? false)) {
            return;
        }

        $lockReservations = $lockReservations || DB::transactionLevel() > 0;
        $available = $this->getAvailableToSell($scope, $excludeReservationReferenceId, $lockReservations);

        if ($available < $requiredQuantity) {
            $reserved = $this->getActiveReservedQuantity($scope, $excludeReservationReferenceId, $lockReservations);

            throw new StockShortfallException($this->shortStockMessage($product, $available, $requiredQuantity, $reserved),
                $this->shortfallDetails($scope, $product, $available, $requiredQuantity, 'available_to_sell'));
        }
    }

    private function shortfallDetails(array $scope, Product $product, float $available, float $required, string $measure): array
    {
        return [
            'product_id' => (int) $product->id, 'product' => $product->name,
            'product_variant_id' => isset($scope['product_variant_id']) ? (int) $scope['product_variant_id'] : null,
            'batch_id' => isset($scope['batch_id']) ? (int) $scope['batch_id'] : null,
            'available_quantity' => $available, 'required_for_check' => $required, 'measure' => $measure,
        ];
    }

    // Says which item is short and by how much, so that the person knows what to do.
    private function shortStockMessage($product, float $available, float $needed, float $reserved = 0): string
    {
        $number = fn (float $value) => rtrim(rtrim(number_format(max(0, $value), 3, '.', ''), '0'), '.');
        $held = $reserved > 0 ? " ({$number($reserved)} is held for sales orders.)" : '';

        return "Not enough stock of {$product->name}: {$number($available)} available, {$number($needed)} needed.{$held} Add its stock with a Purchase or Opening Stock, then try again.";
    }

    public function getAverageCost(array $scope): float
    {
        $costScope = array_key_exists('stock_status', $scope) ? $scope : array_merge($scope, ['stock_status' => 'saleable']);
        $query = $this->baseLedgerQuery($costScope)
            ->where('quantity_in', '>', 0);

        $totalQty = (float) $query->sum('quantity_in');

        if ($totalQty <= 0) {
            return 0.0;
        }

        $totalCost = (float) $this->baseLedgerQuery($costScope)
            ->where('quantity_in', '>', 0)
            ->selectRaw('COALESCE(SUM(quantity_in * unit_cost), 0) as total_cost')
            ->value('total_cost');

        return round($totalCost / $totalQty, 2);
    }

    public function getStockValue(array $scope): float
    {
        return round($this->getCurrentStock($scope) * $this->getAverageCost($scope), 2);
    }

    public function reverseTransaction(string $referenceType, int $referenceId, ?string $remarks = null): int
    {
        return DB::transaction(function () use ($referenceType, $referenceId, $remarks) {
            $businessId = AppController::businessId();
            $entries = StockLedger::query()
                ->where('business_id', $businessId)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->where('transaction_type', '!=', 'opening_stock_reversal')
                ->get();

            $count = 0;

            foreach ($entries as $entry) {
                $reversalType = $entry->transaction_type === 'opening_stock'
                    ? 'opening_stock_reversal'
                    : $entry->transaction_type . '_reversal';

                $this->createLedgerEntry([
                    'business_id' => $entry->business_id,
                    'branch_id' => $entry->branch_id,
                    'warehouse_id' => $entry->warehouse_id,
                    'product_id' => $entry->product_id,
                    'product_variant_id' => $entry->product_variant_id,
                    'batch_id' => $entry->batch_id,
                    'serial_id' => $entry->serial_id ?: $entry->serial_number_id,
                    'transaction_type' => $reversalType,
                    'reference_type' => $referenceType,
                    'reference_id' => $referenceId,
                    'quantity_in' => (float) $entry->quantity_out,
                    'quantity_out' => (float) $entry->quantity_in,
                    'unit_cost' => (float) $entry->unit_cost,
                    'warehouse_location_id' => $entry->warehouse_location_id ?? null,
                    'warehouse_location' => $entry->warehouse_location ?? null,
                    'stock_status' => $entry->stock_status ?: 'saleable',
                    'transaction_date' => now(),
                    'remarks' => $remarks ?: 'Reversal for ledger #' . $entry->id,
                ], false);

                $count++;
            }

            return $count;
        });
    }

    public function summary(array $filters = [], int $maxPerPage = 100)
    {
        $businessId = AppController::businessId();
        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), $maxPerPage);
        $viewMode = ($filters['view_mode'] ?? 'summary') === 'detailed' ? 'detailed' : 'summary';
        $sort = in_array($filters['sort'] ?? '', ['product_name', 'sku', 'quantity_on_hand', 'quantity_available', 'average_cost', 'stock_value', 'last_updated'], true)
            ? $filters['sort']
            : 'product_name';
        $direction = ($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $imageSelect = DB::connection()->getDriverName() === 'mysql'
            ? "product_id, SUBSTRING_INDEX(GROUP_CONCAT(image_path ORDER BY is_primary DESC, sort_order ASC, id DESC SEPARATOR '|'), '|', 1) as image_path"
            : 'product_id, MIN(image_path) as image_path';

        $eligibleBatch = Schema::hasColumn('product_batches', 'status') ? "(stock_ledgers.batch_id IS NULL OR (product_batches.status = 'active' AND COALESCE(product_batches.condition_status, 'saleable') = 'saleable' AND (product_batches.expiry_date IS NULL OR product_batches.expiry_date >= '".now()->toDateString()."')))" : '1=1';
        $query = StockLedger::query()
            ->join('products', 'products.id', '=', 'stock_ledgers.product_id')
            ->leftJoin('branches', 'branches.id', '=', 'stock_ledgers.branch_id')
            ->leftJoin('warehouses', 'warehouses.id', '=', 'stock_ledgers.warehouse_id')
            ->leftJoin('product_batches', 'product_batches.id', '=', 'stock_ledgers.batch_id')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->leftJoinSub(
                DB::table('stock_reservations')
                    ->selectRaw('business_id, branch_id, warehouse_id, product_id, product_variant_id, batch_id, COALESCE(SUM(reserved_quantity - fulfilled_quantity - released_quantity), 0) as reserved_quantity')
                    ->where('status', 'active')
                    ->groupBy('business_id', 'branch_id', 'warehouse_id', 'product_id', 'product_variant_id', 'batch_id'),
                'reservations',
                function ($join) {
                    $join->on('reservations.business_id', '=', 'stock_ledgers.business_id')
                        ->on('reservations.product_id', '=', 'stock_ledgers.product_id')
                        ->whereRaw('COALESCE(reservations.branch_id, 0) = COALESCE(stock_ledgers.branch_id, 0)')
                        ->whereRaw('COALESCE(reservations.warehouse_id, 0) = COALESCE(stock_ledgers.warehouse_id, 0)')
                        ->whereRaw('COALESCE(reservations.product_variant_id, 0) = COALESCE(stock_ledgers.product_variant_id, 0)')
                        ->whereRaw('COALESCE(reservations.batch_id, 0) = COALESCE(stock_ledgers.batch_id, 0)');
                }
            )
            ->leftJoinSub(
                DB::table('product_images')
                    ->selectRaw($imageSelect)
                    ->whereNull('deleted_at')
                    ->groupBy('product_id'),
                'product_images',
                'product_images.product_id',
                '=',
                'products.id'
            )
            ->where('stock_ledgers.business_id', $businessId)
            ->when(!empty($filters['search']), function (Builder $q) use ($filters) {
                $search = '%' . $filters['search'] . '%';
                $q->where(function (Builder $query) use ($search) {
                    $query->where('products.name', 'like', $search)
                        ->orWhere('products.sku', 'like', $search)
                        ->orWhere('products.primary_barcode', 'like', $search)
                        ->orWhere('products.barcode', 'like', $search)
                        ->orWhere('products.hsn', 'like', $search)
                        ->orWhere('products.hsn_code', 'like', $search)
                        ->orWhere('products.brand', 'like', $search)
                        ->orWhere('brands.name', 'like', $search);
                });
            })
            ->when(!empty($filters['branch_id']), fn (Builder $q) => $q->where('stock_ledgers.branch_id', $filters['branch_id']))
            ->when(!empty($filters['warehouse_id']), fn (Builder $q) => $q->where('stock_ledgers.warehouse_id', $filters['warehouse_id']))
            ->when(!empty($filters['product_id']), fn (Builder $q) => $q->where('stock_ledgers.product_id', $filters['product_id']))
            ->when(array_key_exists('product_variant_id', $filters) && $filters['product_variant_id'] !== '', fn (Builder $q) => $q->where('stock_ledgers.product_variant_id', $filters['product_variant_id']))
            ->when(array_key_exists('batch_id', $filters) && $filters['batch_id'] !== '', fn (Builder $q) => $q->where('stock_ledgers.batch_id', $filters['batch_id']))
            ->when(!empty($filters['category']), fn (Builder $q) => $q->where(fn (Builder $query) => $query->where('products.category_id', $filters['category'])->orWhere('products.category', $filters['category'])))
            ->when(!empty($filters['brand']), fn (Builder $q) => $q->where(fn (Builder $query) => $query->where('products.brand_id', $filters['brand'])->orWhere('products.brand', $filters['brand'])))
            ->when(!empty($filters['batch']), fn (Builder $q) => $q->where('product_batches.batch_no', 'like', '%' . $filters['batch'] . '%'))
            ->when(($filters['expiry_status'] ?? '') === 'expired', fn (Builder $q) => $q->whereDate('product_batches.expiry_date', '<', now()))
            ->when(($filters['expiry_status'] ?? '') === 'expiring', fn (Builder $q) => $q->whereBetween('product_batches.expiry_date', [now(), now()->addDays(30)]))
            ->groupBy([
                'stock_ledgers.business_id',
                'stock_ledgers.branch_id',
                'stock_ledgers.warehouse_id',
                'stock_ledgers.product_id',
                'stock_ledgers.product_variant_id',
                'stock_ledgers.batch_id',
                'products.name',
                'products.sku',
                'products.unit',
                'products.category',
                'products.brand',
                'products.hsn',
                'products.hsn_code',
                'products.primary_barcode',
                'products.barcode',
                'products.reorder_stock',
                'products.minimum_stock',
                'products.maximum_stock',
                'products.batch_required',
                'products.serial_required',
                'branches.name',
                'warehouses.name',
                'brands.name',
                'product_categories.name',
                'product_images.image_path',
                'product_batches.batch_no',
                'product_batches.expiry_date',
                ...((Schema::hasColumn('product_batches', 'status') && Schema::hasColumn('product_batches', 'condition_status')) ? ['product_batches.status', 'product_batches.condition_status'] : []),
            ])
            ->selectRaw('
                stock_ledgers.business_id,
                stock_ledgers.branch_id,
                stock_ledgers.warehouse_id,
                stock_ledgers.product_id,
                stock_ledgers.product_variant_id,
                stock_ledgers.batch_id,
                products.name as product_name,
                products.sku,
                products.unit,
                products.category as category_text,
                products.brand as brand_text,
                COALESCE(product_categories.name, products.category) as category_name,
                COALESCE(brands.name, products.brand) as brand_name,
                COALESCE(products.primary_barcode, products.barcode) as barcode,
                products.barcode as barcode_fallback,
                COALESCE(products.hsn_code, products.hsn) as hsn,
                product_images.image_path,
                products.reorder_stock,
                products.minimum_stock as reorder_level,
                products.maximum_stock,
                products.batch_required,
                products.serial_required,
                branches.name as branch_name,
                warehouses.name as warehouse_name,
                product_batches.batch_no,
                product_batches.expiry_date,
                MAX(stock_ledgers.updated_at) as last_updated,
                MAX(stock_ledgers.created_by) as created_by_id,
                NULL as updated_by_id,
                COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") <> "lost" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as physical_quantity,
                COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") = "saleable" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as saleable_quantity,
                COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") NOT IN ("saleable", "lost") THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as non_saleable_quantity,
                COALESCE(SUM(CASE WHEN stock_ledgers.stock_status = "damaged" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as damaged_quantity,
                COALESCE(SUM(CASE WHEN stock_ledgers.stock_status = "expired" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as expired_quantity,
                COALESCE(SUM(CASE WHEN stock_ledgers.stock_status = "defective" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as defective_quantity,
                COALESCE(SUM(CASE WHEN stock_ledgers.stock_status = "quarantined" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as quarantined_quantity,
                COALESCE(SUM(CASE WHEN stock_ledgers.stock_status = "lost" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as lost_quantity,
                COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") = "saleable" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) as quantity_on_hand,
                COALESCE(MAX(reservations.reserved_quantity), 0) as reserved_quantity,
                CASE WHEN ' . $eligibleBatch . ' THEN COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") = "saleable" THEN stock_ledgers.quantity_in - stock_ledgers.quantity_out ELSE 0 END), 0) - COALESCE(MAX(reservations.reserved_quantity), 0) ELSE 0 END as quantity_available,
                CASE
                    WHEN COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") = "saleable" AND stock_ledgers.quantity_in > 0 THEN stock_ledgers.quantity_in ELSE 0 END), 0) = 0
                    THEN 0
                    ELSE COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") = "saleable" AND stock_ledgers.quantity_in > 0 THEN stock_ledgers.quantity_in * stock_ledgers.unit_cost ELSE 0 END), 0)
                        / COALESCE(SUM(CASE WHEN COALESCE(stock_ledgers.stock_status, "saleable") = "saleable" AND stock_ledgers.quantity_in > 0 THEN stock_ledgers.quantity_in ELSE 0 END), 1)
                END as average_cost
            ');

        $detailed = DB::query()
            ->fromSub($query, 'stock_summary')
            ->selectRaw('stock_summary.*, quantity_on_hand * average_cost as stock_value')
            ->when(!empty($filters['stock_status']), function ($q) use ($filters) {
                $this->applyStockStatusFilter($q, $filters['stock_status']);
            });

        $resultQuery = $viewMode === 'summary'
            ? $this->summaryModeQuery($detailed)
            : $detailed;

        // "Out of stock or minus" is judged on the shown row: the product total in summary view.
        if (($filters['stock_status'] ?? '') === 'unavailable') {
            $resultQuery = DB::query()->fromSub($resultQuery, 'unavailable_stock')->where('quantity_on_hand', '<=', 0);
        }

        $paginator = $resultQuery->orderBy($sort, $direction)->paginate($perPage);

        $paginator->getCollection()->transform(function ($row) {
            $quantity = (float) $row->quantity_available;
            $reorder = (float) ($row->reorder_stock ?: $row->reorder_level ?: 0);
            $maximum = (float) ($row->maximum_stock ?: 0);

            $row->stock_status = $this->stockStatus(
                (float) ($row->quantity_on_hand ?? 0),
                $quantity,
                (float) ($row->reserved_quantity ?? 0),
                $reorder,
                $maximum
            );

            return $row;
        });

        return $paginator;
    }

    private function summaryModeQuery($detailed)
    {
        return DB::query()
            ->fromSub($detailed, 'detailed_stock')
            ->selectRaw('
                business_id,
                NULL as branch_id,
                NULL as warehouse_id,
                product_id,
                NULL as product_variant_id,
                NULL as batch_id,
                product_name,
                sku,
                unit,
                category_text,
                brand_text,
                category_name,
                brand_name,
                barcode,
                hsn,
                image_path,
                reorder_stock,
                reorder_level,
                maximum_stock,
                batch_required,
                serial_required,
                barcode_fallback,
                NULL as branch_name,
                NULL as warehouse_name,
                NULL as batch_no,
                NULL as expiry_date,
                MAX(last_updated) as last_updated,
                MAX(created_by_id) as created_by_id,
                NULL as updated_by_id,
                SUM(physical_quantity) as physical_quantity,
                SUM(saleable_quantity) as saleable_quantity,
                SUM(non_saleable_quantity) as non_saleable_quantity,
                SUM(damaged_quantity) as damaged_quantity,
                SUM(expired_quantity) as expired_quantity,
                SUM(defective_quantity) as defective_quantity,
                SUM(quarantined_quantity) as quarantined_quantity,
                SUM(lost_quantity) as lost_quantity,
                SUM(quantity_on_hand) as quantity_on_hand,
                SUM(reserved_quantity) as reserved_quantity,
                SUM(quantity_available) as quantity_available,
                CASE WHEN SUM(quantity_on_hand) = 0 THEN 0 ELSE SUM(stock_value) / SUM(quantity_on_hand) END as average_cost,
                SUM(stock_value) as stock_value,
                COUNT(DISTINCT COALESCE(branch_id, 0)) as branch_count
            ')
            ->groupBy(
                'business_id',
                'product_id',
                'product_name',
                'sku',
                'unit',
                'category_text',
                'brand_text',
                'category_name',
                'brand_name',
                'barcode',
                'barcode_fallback',
                'hsn',
                'image_path',
                'reorder_stock',
                'reorder_level',
                'maximum_stock'
                ,
                'batch_required',
                'serial_required'
            );
    }

    public function dashboard(array $filters = []): array
    {
        // KPI cards must cover every product, not just the first page of 100.
        $rows = $this->summary(array_merge($filters, ['per_page' => 20000, 'page' => 1]), 20000)->getCollection();

        $physicalQuantity = round((float) $rows->sum('physical_quantity'), 3);

        return [
            'total_products' => $rows->pluck('product_id')->unique()->count(),
            'total_quantity' => $physicalQuantity,
            'physical_quantity' => $physicalQuantity,
            'saleable_quantity' => round((float) $rows->sum('quantity_on_hand'), 3),
            'available_quantity' => round((float) $rows->sum('quantity_available'), 3),
            'non_saleable_quantity' => round((float) $rows->sum('non_saleable_quantity'), 3),
            'damaged_quantity' => round((float) $rows->sum('damaged_quantity'), 3),
            'expired_quantity' => round((float) $rows->sum('expired_quantity'), 3),
            'defective_quantity' => round((float) $rows->sum('defective_quantity'), 3),
            'quarantined_quantity' => round((float) $rows->sum('quarantined_quantity'), 3),
            'lost_quantity' => round((float) $rows->sum('lost_quantity'), 3),
            'inventory_value' => round((float) $rows->sum('stock_value'), 2),
            'low_stock_products' => $rows->where('stock_status', 'Low Stock')->pluck('product_id')->unique()->count(),
            'out_of_stock_products' => $rows->where('stock_status', 'Out of Stock')->pluck('product_id')->unique()->count(),
        ];
    }

    public function productInventoryDetail(int $productId, array $filters = []): array
    {
        $businessId = AppController::businessId();
        $rows = $this->summary(array_merge($filters, ['product_id' => $productId, 'per_page' => 1000, 'view_mode' => 'detailed']))->getCollection();
        $product = Product::query()->with(['category', 'brand', 'images'])->where('id', $productId)->where(fn (Builder $query) => $this->scopeProductBusiness($query, $businessId))->firstOrFail();

        $ledger = StockLedger::query()
            ->with(['branch', 'warehouse', 'batch'])
            ->where('business_id', $businessId)
            ->where('product_id', $productId)
            ->when(!empty($filters['branch_id']), fn (Builder $q) => $q->where('branch_id', $filters['branch_id']))
            ->when(!empty($filters['warehouse_id']), fn (Builder $q) => $q->where('warehouse_id', $filters['warehouse_id']))
            ->when(array_key_exists('product_variant_id', $filters) && $filters['product_variant_id'] !== '', fn (Builder $q) => $q->where('product_variant_id', $filters['product_variant_id']))
            ->when(array_key_exists('batch_id', $filters) && $filters['batch_id'] !== '', fn (Builder $q) => $q->where('batch_id', $filters['batch_id']))
            ->orderByDesc(DB::raw('COALESCE(stock_ledgers.posted_at, stock_ledgers.created_at)'))
            ->latest('id')
            ->limit(100)
            ->get();

        $recentMovements = $this->recentStockMovements($productId, $filters, 100);
        $lastAdjustment = $ledger->first(fn (StockLedger $entry) => $this->isAdjustmentTransaction($entry->transaction_type));

        return [
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->primary_barcode ?: $product->barcode,
                'category' => optional($product->category)->name ?: $product->category,
                'brand' => optional($product->brand)->name ?: $product->brand,
                'unit' => $product->unit ?: 'PCS',
                'image' => optional($product->images->sortByDesc('is_primary')->first())->image_path,
            ],
            'branch_stock' => $rows->groupBy('branch_id')->map(fn ($group) => [
                'branch_id' => $group->first()->branch_id,
                'branch' => $group->first()->branch_name ?: 'Default',
                'quantity' => round((float) $group->sum('quantity_on_hand'), 3),
                'physical_quantity' => round((float) $group->sum('physical_quantity'), 3),
                'saleable_quantity' => round((float) $group->sum('saleable_quantity'), 3),
                'reserved_quantity' => round((float) $group->sum('reserved_quantity'), 3),
                'available_quantity' => round((float) $group->sum('quantity_available'), 3),
                'non_saleable_quantity' => round((float) $group->sum('non_saleable_quantity'), 3),
                'condition_stock' => $this->conditionBreakdownFromRows($group),
                'value' => round((float) $group->sum('stock_value'), 2),
            ])->values(),
            'warehouse_stock' => $rows->groupBy(fn ($row) => ($row->branch_id ?: 0) . '-' . ($row->warehouse_id ?: 0))->map(fn ($group) => [
                'branch' => $group->first()->branch_name ?: 'Default',
                'warehouse' => $group->first()->warehouse_name ?: 'Default',
                'quantity' => round((float) $group->sum('quantity_on_hand'), 3),
                'physical_quantity' => round((float) $group->sum('physical_quantity'), 3),
                'saleable_quantity' => round((float) $group->sum('saleable_quantity'), 3),
                'reserved_quantity' => round((float) $group->sum('reserved_quantity'), 3),
                'available_quantity' => round((float) $group->sum('quantity_available'), 3),
                'non_saleable_quantity' => round((float) $group->sum('non_saleable_quantity'), 3),
                'condition_stock' => $this->conditionBreakdownFromRows($group),
                'value' => round((float) $group->sum('stock_value'), 2),
            ])->values(),
            'batch_stock' => $rows->whereNotNull('batch_id')->map(fn ($row) => [
                'batch' => $row->batch_no,
                'expiry_date' => $row->expiry_date,
                'quantity' => (float) $row->quantity_on_hand,
                'physical_quantity' => (float) $row->physical_quantity,
                'saleable_quantity' => (float) $row->saleable_quantity,
                'reserved_quantity' => (float) $row->reserved_quantity,
                'available_quantity' => (float) $row->quantity_available,
                'non_saleable_quantity' => (float) $row->non_saleable_quantity,
                'condition_stock' => $this->conditionBreakdownFromRows(collect([$row])),
                'value' => round((float) $row->stock_value, 2),
            ])->values(),
            'serial_numbers' => Schema::hasTable('product_serial_numbers')
                ? DB::table('product_serial_numbers')->where('business_id', $businessId)->where('product_id', $productId)->get(['serial_number', 'status', 'batch_id'])->toArray()
                : [],
            'valuation' => [
                'quantity' => round((float) $rows->sum('quantity_on_hand'), 3),
                'physical_quantity' => round((float) $rows->sum('physical_quantity'), 3),
                'saleable_quantity' => round((float) $rows->sum('saleable_quantity'), 3),
                'non_saleable_quantity' => round((float) $rows->sum('non_saleable_quantity'), 3),
                'damaged_quantity' => round((float) $rows->sum('damaged_quantity'), 3),
                'reserved' => round((float) $rows->sum('reserved_quantity'), 3),
                'available' => round((float) $rows->sum('quantity_available'), 3),
                'value' => round((float) $rows->sum('stock_value'), 2),
            ],
            'condition_stock' => $this->conditionBreakdownFromRows($rows),
            'last_movement' => $this->ledgerTimestamp($ledger->first()),
            'last_purchase' => $this->ledgerTimestamp($ledger->firstWhere('transaction_type', 'purchase') ?: $ledger->firstWhere('transaction_type', 'goods_receipt')),
            'last_sale' => $this->ledgerTimestamp($ledger->firstWhere('transaction_type', 'sale') ?: $ledger->firstWhere('transaction_type', 'delivery_challan')),
            'last_adjustment' => $this->ledgerTimestamp($lastAdjustment),
            'last_adjustment_reference' => $lastAdjustment ? ($this->stockReferenceNumbers(collect([$lastAdjustment]))[$lastAdjustment->reference_type . ':' . $lastAdjustment->reference_id] ?? (string) $lastAdjustment->reference_id) : null,
            'ledger' => $ledger->map(fn ($entry) => [
                'date' => optional($entry->transaction_date)->format('Y-m-d'),
                'type' => $entry->transaction_type,
                'branch' => optional($entry->branch)->name,
                'warehouse' => optional($entry->warehouse)->name,
                'batch' => optional($entry->batch)->batch_no,
                'in' => (float) $entry->quantity_in,
                'out' => (float) $entry->quantity_out,
                'unit_cost' => (float) $entry->unit_cost,
                'value' => (float) $entry->stock_value,
            ])->values(),
            'recent_movements' => $recentMovements,
        ];
    }

    private function conditionBreakdownFromRows($rows): array
    {
        return collect([
            'saleable' => $rows->sum('saleable_quantity'),
            'damaged' => $rows->sum('damaged_quantity'),
            'expired' => $rows->sum('expired_quantity'),
            'defective' => $rows->sum('defective_quantity'),
            'quarantined' => $rows->sum('quarantined_quantity'),
            'lost' => $rows->sum('lost_quantity'),
        ])->map(fn ($quantity, $condition) => [
            'condition' => $condition,
            'label' => str($condition)->replace('_', ' ')->title()->toString(),
            'quantity' => round((float) $quantity, 3),
        ])->filter(fn ($row) => abs($row['quantity']) > 0.0004)->values()->all();
    }

    private function recentStockMovements(int $productId, array $filters, int $limit = 100)
    {
        $businessId = AppController::businessId();
        $entries = StockLedger::query()
            ->with(['branch', 'warehouse'])
            ->where('business_id', $businessId)
            ->where('product_id', $productId)
            ->when(!empty($filters['branch_id']), fn (Builder $q) => $q->where('branch_id', $filters['branch_id']))
            ->when(!empty($filters['warehouse_id']), fn (Builder $q) => $q->where('warehouse_id', $filters['warehouse_id']))
            ->when(array_key_exists('product_variant_id', $filters) && $filters['product_variant_id'] !== '', fn (Builder $q) => $q->where('product_variant_id', $filters['product_variant_id']))
            ->when(array_key_exists('batch_id', $filters) && $filters['batch_id'] !== '', fn (Builder $q) => $q->where('batch_id', $filters['batch_id']))
            ->orderBy(DB::raw('COALESCE(stock_ledgers.posted_at, stock_ledgers.created_at)'))
            ->orderBy('id')
            ->get();

        $references = $this->stockReferenceNumbers($entries);
        $countSources = $this->stockCountSourcesForLedgerEntries($entries);
        $countItems = $this->stockCountItemsForLedgerEntries($entries, $countSources);
        $runningSaleable = 0.0;
        $runningPhysical = 0.0;
        $rows = [];

        foreach ($entries as $entry) {
            $net = (float) $entry->quantity_in - (float) $entry->quantity_out;
            if (($entry->stock_status ?: 'saleable') === 'saleable') {
                $runningSaleable += $net;
            }
            $runningPhysical += $net;
            $referenceKey = $entry->reference_type . ':' . $entry->reference_id;
            $countSource = $countSources[$referenceKey] ?? null;
            $isCountMovement = $entry->reference_type === StockCountSession::class || $countSource;
            $countItemKey = ($countSource['reference_key'] ?? $referenceKey) . ':' . $this->ledgerItemKey($entry);
            $countItem = $isCountMovement ? ($countItems[$countItemKey] ?? null) : null;
            $net = round($net, 3);

            $rows[] = [
                'id' => $entry->id,
                'date_time' => $this->ledgerTimestamp($entry),
                'transaction_date' => optional($entry->transaction_date)->format('Y-m-d'),
                'posted_at' => $this->ledgerTimestamp($entry),
                'transaction_type' => $entry->transaction_type,
                'transaction_label' => $isCountMovement
                    ? ($net < 0 ? 'Physical Count Shortage' : 'Physical Count Gain')
                    : $this->stockTransactionLabel($entry->transaction_type),
                'reference_type' => class_basename((string) $entry->reference_type),
                'reference_id' => $entry->reference_id,
                'reference_number' => $countSource['number'] ?? ($references[$referenceKey] ?? (string) $entry->reference_id),
                'stock_status' => $entry->stock_status ?: 'saleable',
                'movement' => $isCountMovement ? 'Count Adjustment -> Saleable' : null,
                'stock_in' => (float) $entry->quantity_in,
                'stock_out' => (float) $entry->quantity_out,
                'quantity' => $isCountMovement ? $net : null,
                'running_balance' => round($runningSaleable, 3),
                'saleable_balance' => round($runningSaleable, 3),
                'physical_balance' => round($runningPhysical, 3),
                'branch' => optional($entry->branch)->name,
                'warehouse' => optional($entry->warehouse)->name,
                'system_quantity' => $countItem?->system_quantity,
                'physical_quantity' => $countItem?->counted_quantity,
                'variance_quantity' => $countItem?->variance_quantity ?? ($isCountMovement ? $net : null),
                'variance_reason' => $isCountMovement ? ($countItem?->reviewer_notes ?: ($net < 0 ? 'Physical Count Shortage' : 'Physical Count Gain')) : null,
                'linked_adjustment_number' => $countSource['linked_adjustment_number'] ?? null,
                'posted_by' => optional($entry->creator)->name ?: 'System',
            ];
        }

        return collect($this->mergeReclassificationMovements($rows))->reverse()->take($limit)->values();
    }

    private function stockCountSourcesForLedgerEntries($entries): array
    {
        $sources = [];

        $directCountIds = $entries
            ->filter(fn ($entry) => $entry->reference_type === StockCountSession::class && $entry->reference_id)
            ->pluck('reference_id')
            ->unique()
            ->values();

        StockCountSession::query()
            ->where('business_id', AppController::businessId())
            ->whereIn('id', $directCountIds)
            ->get(['id', 'session_number'])
            ->each(function (StockCountSession $count) use (&$sources) {
                $referenceKey = StockCountSession::class . ':' . $count->id;
                $sources[$referenceKey] = ['number' => $count->session_number, 'reference_key' => $referenceKey];
            });

        $adjustmentIds = $entries
            ->filter(fn ($entry) => $entry->reference_type === StockAdjustmentVoucher::class && $entry->reference_id)
            ->pluck('reference_id')
            ->unique()
            ->values();

        if ($adjustmentIds->isEmpty()) {
            return $sources;
        }

        $adjustments = StockAdjustmentVoucher::query()
            ->where('business_id', AppController::businessId())
            ->whereIn('id', $adjustmentIds)
            ->where('source', 'physical_count')
            ->get(['id', 'voucher_number', 'remarks']);
        $countNumbers = $adjustments
            ->map(fn ($adjustment) => $this->countNumberFromText((string) $adjustment->remarks))
            ->filter()
            ->unique()
            ->values();
        $counts = StockCountSession::query()
            ->where('business_id', AppController::businessId())
            ->whereIn('session_number', $countNumbers)
            ->get(['id', 'session_number'])
            ->keyBy('session_number');

        foreach ($adjustments as $adjustment) {
            $number = $this->countNumberFromText((string) $adjustment->remarks);
            $count = $number ? $counts->get($number) : null;
            $referenceKey = $count ? StockCountSession::class . ':' . $count->id : StockAdjustmentVoucher::class . ':' . $adjustment->id;
            $sources[StockAdjustmentVoucher::class . ':' . $adjustment->id] = [
                'number' => $number,
                'reference_key' => $referenceKey,
                'linked_adjustment_number' => $adjustment->voucher_number,
            ];
        }

        return $sources;
    }

    private function stockCountItemsForLedgerEntries($entries, array $countSources): array
    {
        $countIds = $entries
            ->filter(fn ($entry) => $entry->reference_type === StockCountSession::class && $entry->reference_id)
            ->pluck('reference_id')
            ->merge(collect($countSources)->map(fn ($source) => str_starts_with($source['reference_key'] ?? '', StockCountSession::class . ':') ? (int) str_replace(StockCountSession::class . ':', '', $source['reference_key']) : null))
            ->filter()
            ->unique()
            ->values();

        if ($countIds->isEmpty()) {
            return [];
        }

        $items = [];
        StockCountSession::query()
            ->where('business_id', AppController::businessId())
            ->whereIn('id', $countIds)
            ->with('items')
            ->get()
            ->each(function (StockCountSession $count) use (&$items) {
                foreach ($count->items as $item) {
                    $items[StockCountSession::class . ':' . $count->id . ':' . $this->countItemKey($item)] = $item;
                }
            });

        return $items;
    }

    private function countNumberFromText(string $text): ?string
    {
        if (preg_match('/CNT-\d{4}-\d+/i', $text, $matches)) {
            return strtoupper($matches[0]);
        }

        return null;
    }

    private function ledgerItemKey(StockLedger $entry): string
    {
        return implode(':', [
            (int) $entry->product_id,
            (int) ($entry->product_variant_id ?? 0),
            (int) ($entry->batch_id ?? 0),
        ]);
    }

    private function countItemKey($item): string
    {
        return implode(':', [
            (int) $item->product_id,
            (int) ($item->product_variant_id ?? 0),
            (int) ($item->batch_id ?? 0),
        ]);
    }

    private function mergeReclassificationMovements(array $rows): array
    {
        $merged = [];
        $skip = [];

        foreach ($rows as $index => $row) {
            if (isset($skip[$index])) {
                continue;
            }

            $pairIndex = null;
            if ($this->isAdjustmentTransaction($row['transaction_type']) && $row['reference_type'] === 'StockAdjustmentVoucher') {
                foreach ($rows as $candidateIndex => $candidate) {
                    if ($candidateIndex === $index || isset($skip[$candidateIndex])) {
                        continue;
                    }
                    if ($candidate['reference_type'] !== $row['reference_type'] || (int) $candidate['reference_id'] !== (int) $row['reference_id']) {
                        continue;
                    }
                    if ($this->isReclassificationPair($row, $candidate)) {
                        $pairIndex = $candidateIndex;
                        break;
                    }
                }
            }

            if ($pairIndex === null) {
                $merged[] = $row;
                continue;
            }

            $pair = $rows[$pairIndex];
            $out = ((float) $row['stock_out'] > 0) ? $row : $pair;
            $in = ((float) $row['stock_in'] > 0) ? $row : $pair;
            $fromCondition = $out['stock_status'] ?: 'saleable';
            $toCondition = $in['stock_status'] ?: 'saleable';
            $condition = $toCondition === 'saleable' ? $fromCondition : $toCondition;
            $skip[$pairIndex] = true;

            $merged[] = [
                ...$row,
                'transaction_label' => $toCondition === 'saleable'
                    ? 'Stock Adjustment / Recovery'
                    : $this->stockTransactionLabel($condition === 'damaged' ? 'damaged_stock' : 'stock_reclassification_out'),
                'movement' => str($fromCondition)->replace('_', ' ')->title() . ' -> ' . str($toCondition)->replace('_', ' ')->title(),
                'stock_in' => 0,
                'stock_out' => max((float) $out['stock_out'], (float) $in['stock_in']),
                'quantity' => max((float) $out['stock_out'], (float) $in['stock_in']),
                'running_balance' => $toCondition === 'saleable' ? $in['saleable_balance'] : $out['saleable_balance'],
                'saleable_balance' => $toCondition === 'saleable' ? $in['saleable_balance'] : $out['saleable_balance'],
                'physical_balance' => max($row['physical_balance'], $pair['physical_balance']),
            ];
        }

        return $merged;
    }

    public function stockReferenceNumbers($entries): array
    {
        $map = [
            OpeningStockVoucher::class => ['table' => 'opening_stock_vouchers', 'column' => 'voucher_number'],
            PurchaseVoucher::class => ['table' => 'purchase_vouchers', 'column' => 'voucher_number'],
            SalesVoucher::class => ['table' => 'sales_vouchers', 'column' => 'invoice_number', 'fallback' => 'voucher_number'],
            PurchaseReturnVoucher::class => ['table' => 'purchase_return_vouchers', 'column' => 'voucher_number'],
            SalesReturnVoucher::class => ['table' => 'sales_return_vouchers', 'column' => 'credit_note_number', 'fallback' => 'voucher_number'],
            StockAdjustmentVoucher::class => ['table' => 'stock_adjustment_vouchers', 'column' => 'voucher_number'],
            StockCountSession::class => ['table' => 'stock_count_sessions', 'column' => 'session_number'],
            StockTransferVoucher::class => ['table' => 'stock_transfer_vouchers', 'column' => 'voucher_number'],
            LocationTransferVoucher::class => ['table' => 'location_transfer_vouchers', 'column' => 'voucher_number'],
            DeliveryChallan::class => ['table' => 'delivery_challans', 'column' => 'challan_number'],
            GoodsReceipt::class => ['table' => 'goods_receipts', 'column' => 'grn_number'],
            ProductionOrder::class => ['table' => 'production_orders', 'column' => 'order_number'],
        ];
        $references = [];

        foreach ($entries->groupBy('reference_type') as $referenceType => $group) {
            if (!isset($map[$referenceType])) {
                continue;
            }

            $meta = $map[$referenceType];
            $columns = ['id', $meta['column']];
            if (!empty($meta['fallback']) && $meta['fallback'] !== $meta['column']) {
                $columns[] = $meta['fallback'];
            }

            $rows = DB::table($meta['table'])
                ->whereIn('id', $group->pluck('reference_id')->filter()->unique()->values())
                ->get($columns);

            foreach ($rows as $row) {
                $number = $row->{$meta['column']} ?: ($row->{$meta['fallback'] ?? $meta['column']} ?? null);
                $references[$referenceType . ':' . $row->id] = $number ?: (string) $row->id;
            }
        }

        return $references;
    }

    private function stockTransactionLabel(string $type): string
    {
        return [
            'opening_stock' => 'Opening Stock',
            'opening_stock_reversal' => 'Opening Stock Reversal',
            'packing_consumption' => 'Packing Consumption',
            'packing_consumption_reversal' => 'Packing Consumption Reversal',
            'purchase' => 'Purchase',
            'sale' => 'Sale',
            'purchase_return' => 'Purchase Return',
            'sales_return' => 'Sales Return',
            'stock_adjustment_in' => 'Adjustment In',
            'stock_adjustment_out' => 'Adjustment Out',
            'physical_count_gain' => 'Physical Count Gain',
            'physical_count_shortage' => 'Physical Count Shortage',
            'stock_transfer_in' => 'Transfer In',
            'stock_transfer_out' => 'Transfer Out',
            'batch_transfer_in' => 'Batch Transfer In',
            'batch_transfer_out' => 'Batch Transfer Out',
            'stock_in_transit_in' => 'Stock In Transit In',
            'stock_in_transit_out' => 'Stock In Transit Out',
            'damaged_stock' => 'Damage',
            'expired_stock' => 'Expired Stock',
            'lost_stock' => 'Lost Stock',
            'theft_stock' => 'Theft Stock',
            'stock_reclassification_in' => 'Reclassification In',
            'stock_reclassification_out' => 'Reclassification Out',
            'location_transfer' => 'Location Transfer',
            'delivery_challan' => 'Delivery Challan',
            'goods_receipt' => 'Goods Receipt',
            'production_consumption' => 'Production Consumption',
            'production_output' => 'Production Output',
            'manufacturing_consumption' => 'Manufacturing Consumption',
            'manufacturing_output' => 'Manufacturing Output',
            'manufacturing_wastage' => 'Manufacturing Wastage',
        ][$type] ?? str($type)->replace('_', ' ')->title()->toString();
    }

    private function isAdjustmentTransaction(string $type): bool
    {
        return in_array($type, [
            'stock_adjustment_in',
            'stock_adjustment_out',
            'damaged_stock',
            'expired_stock',
            'lost_stock',
            'theft_stock',
            'stock_reclassification_in',
            'stock_reclassification_out',
        ], true);
    }

    private function isReclassificationPair(array $first, array $second): bool
    {
        $oneIn = ((float) $first['stock_in'] > 0 && (float) $second['stock_out'] > 0);
        $oneOut = ((float) $first['stock_out'] > 0 && (float) $second['stock_in'] > 0);

        if (!$oneIn && !$oneOut) {
            return false;
        }

        $quantityMatches = round(abs((float) $first['stock_in'] - (float) $second['stock_out']), 3) === 0.0
            || round(abs((float) $first['stock_out'] - (float) $second['stock_in']), 3) === 0.0;

        if (!$quantityMatches) {
            return false;
        }

        return in_array($first['transaction_type'], ['stock_reclassification_in', 'stock_reclassification_out', 'damaged_stock', 'expired_stock', 'lost_stock'], true)
            || in_array($second['transaction_type'], ['stock_reclassification_in', 'stock_reclassification_out', 'damaged_stock', 'expired_stock', 'lost_stock'], true);
    }

    private function createLedgerEntry(array $data, bool $validate = true): StockLedger
    {
        $businessId = (int) ($data['business_id'] ?? AppController::businessId());
        $quantityIn = (float) ($data['quantity_in'] ?? 0);
        $quantityOut = (float) ($data['quantity_out'] ?? 0);

        $transactionType = $data['transaction_type'] ?? '';

        if (!in_array($transactionType, self::TYPES, true) && substr($transactionType, -9) !== '_reversal') {
            throw ValidationException::withMessages(['transaction_type' => 'Invalid stock transaction type.']);
        }

        if (($quantityIn > 0 && $quantityOut > 0) || ($quantityIn <= 0 && $quantityOut <= 0)) {
            throw ValidationException::withMessages(['quantity' => 'Enter either quantity in or quantity out.']);
        }

        if (empty($data['reference_type']) || empty($data['reference_id'])) {
            throw ValidationException::withMessages(['reference_type' => 'Stock reference is required.']);
        }

        if ($validate) {
            $this->validateOwnership($businessId, $data);
        }
        $product = $this->productForScope($data);
        if (($product->batch_required || in_array($product->tracking_type, ['batch', 'batch_expiry', 'batch_serial'], true)) && empty($data['batch_id'])) {
            throw ValidationException::withMessages(['batch_id' => 'Select a batch for this tracked product before posting stock.']);
        }
        if ($quantityOut > 0 && !empty($data['batch_id'])) {
            $batch = ProductBatch::query()->whereKey($data['batch_id'])->lockForUpdate()->firstOrFail();
            if (in_array($transactionType, ['sale', 'delivery_challan'], true) && (!$batch->isSaleEligible() || ($data['stock_status'] ?? 'saleable') !== 'saleable')) {
                throw ValidationException::withMessages(['batch_id' => 'This batch is not eligible for sale.']);
            }
            $this->validateAvailableStock($data, $quantityOut);
        }


        if (empty($data['skip_freeze_check'])) {
            app(InventoryFreezeService::class)->assertWarehouseAvailable(
                $data['branch_id'] ?? null,
                $data['warehouse_id'] ?? null,
                $businessId
            );
        }

        $payload = [
            'business_id' => $businessId,
            'branch_id' => $data['branch_id'] ?? null,
            'warehouse_id' => $data['warehouse_id'] ?? null,
            'product_id' => $data['product_id'],
            'product_variant_id' => $data['product_variant_id'] ?? null,
            'batch_id' => $data['batch_id'] ?? null,
            'transaction_type' => $data['transaction_type'],
            'reference_type' => $data['reference_type'],
            'reference_id' => $data['reference_id'],
            'quantity_in' => $quantityIn,
            'quantity_out' => $quantityOut,
            'unit_cost' => $data['unit_cost'] ?? 0,
            'stock_value' => ($quantityIn ?: $quantityOut) * (float) ($data['unit_cost'] ?? 0),
            'serial_id' => $data['serial_id'] ?? null,
            'warehouse_location' => $data['warehouse_location'] ?? null,
            'stock_status' => $data['stock_status'] ?? 'saleable',
            'transaction_date' => $data['transaction_date'] ?? now(),
            'remarks' => $data['remarks'] ?? null,
            'created_by' => Auth::id(),
        ];

        if (Schema::hasColumn('stock_ledgers', 'posted_at')) {
            $payload['posted_at'] = $data['posted_at'] ?? now();
        }

        if (Schema::hasColumn('stock_ledgers', 'warehouse_location_id')) {
            $payload['warehouse_location_id'] = $data['warehouse_location_id'] ?? null;
        }

        $ledger = StockLedger::query()->create($payload);

        $this->refreshStockBalances($ledger);

        return $ledger;
    }

    private function ledgerTimestamp(?StockLedger $entry): ?string
    {
        return $entry ? optional($entry->posted_at ?: $entry->created_at)->toDateTimeString() : null;
    }

    public function refreshStockBalances(StockLedger $ledger): void
    {
        $businessId = (int) $ledger->business_id;
        $productId = (int) $ledger->product_id;
        $variantId = $ledger->product_variant_id ? (int) $ledger->product_variant_id : null;
        $batchId = $ledger->batch_id ? (int) $ledger->batch_id : null;
        $branchId = $ledger->branch_id ? (int) $ledger->branch_id : null;
        $warehouseId = $ledger->warehouse_id ? (int) $ledger->warehouse_id : null;
        $locationId = Schema::hasColumn('stock_ledgers', 'warehouse_location_id') && $ledger->warehouse_location_id ? (int) $ledger->warehouse_location_id : null;

        if (Schema::hasColumn('products', 'current_stock')) {
            Product::query()
                ->where('id', $productId)
                ->update([
                    'current_stock' => $this->getCurrentStock([
                        'business_id' => $businessId,
                        'product_id' => $productId,
                    ]),
                ]);
        }

        if ($variantId && Schema::hasTable('product_variant_items') && Schema::hasColumn('product_variant_items', 'current_stock')) {
            ProductVariantItem::query()
                ->where('id', $variantId)
                ->where('product_id', $productId)
                ->update([
                    'current_stock' => $this->getCurrentStock([
                        'business_id' => $businessId,
                        'product_id' => $productId,
                        'product_variant_id' => $variantId,
                    ]),
                ]);
        }

        if (!Schema::hasTable('warehouse_product_stocks')) {
            return;
        }

        $scope = [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'product_id' => $productId,
            'product_variant_id' => $variantId,
            'batch_id' => $batchId,
        ];
        $quantity = $this->getCurrentStock($scope);
        $averageCost = $this->getAverageCost($scope);
        $payload = [
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'warehouse_location_id' => null,
            'product_id' => $productId,
            'product_variant_id' => $variantId,
            'batch_id' => $batchId,
            'quantity_on_hand' => $quantity,
            'available_quantity' => $quantity,
            'average_cost' => $averageCost,
            'stock_value' => round($quantity * $averageCost, 2),
            'updated_at' => now(),
        ];

        $query = WarehouseProductStock::query()
            ->where('business_id', $businessId)
            ->where('product_id', $productId)
            ->whereNull('warehouse_location_id')
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId), fn (Builder $q) => $q->whereNull('branch_id'))
            ->when($warehouseId, fn (Builder $q) => $q->where('warehouse_id', $warehouseId), fn (Builder $q) => $q->whereNull('warehouse_id'))
            ->when($variantId, fn (Builder $q) => $q->where('product_variant_id', $variantId), fn (Builder $q) => $q->whereNull('product_variant_id'))
            ->when($batchId, fn (Builder $q) => $q->where('batch_id', $batchId), fn (Builder $q) => $q->whereNull('batch_id'));

        $stock = $query->first();

        if ($stock) {
            $stock->update($payload);
        } else {
            WarehouseProductStock::query()->create($payload + ['created_at' => now()]);
        }

        if ($locationId && Schema::hasColumn('warehouse_product_stocks', 'warehouse_location_id')) {
            $locationScope = $scope + ['warehouse_location_id' => $locationId];
            $locationQuantity = $this->getCurrentStock($locationScope);
            $locationPayload = $payload + [
                'warehouse_location_id' => $locationId,
                'quantity_on_hand' => $locationQuantity,
                'available_quantity' => $locationQuantity,
                'stock_value' => round($locationQuantity * $averageCost, 2),
            ];
            $locationQuery = WarehouseProductStock::query()
                ->where('business_id', $businessId)
                ->where('product_id', $productId)
                ->where('warehouse_location_id', $locationId)
                ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId), fn (Builder $q) => $q->whereNull('branch_id'))
                ->when($warehouseId, fn (Builder $q) => $q->where('warehouse_id', $warehouseId), fn (Builder $q) => $q->whereNull('warehouse_id'))
                ->when($variantId, fn (Builder $q) => $q->where('product_variant_id', $variantId), fn (Builder $q) => $q->whereNull('product_variant_id'))
                ->when($batchId, fn (Builder $q) => $q->where('batch_id', $batchId), fn (Builder $q) => $q->whereNull('batch_id'));

            $locationStock = $locationQuery->first();
            $locationStock ? $locationStock->update($locationPayload) : WarehouseProductStock::query()->create($locationPayload + ['created_at' => now()]);
        }
    }

    private function validateOwnership(int $businessId, array $data): void
    {
        $this->productForScope(['business_id' => $businessId, 'product_id' => $data['product_id']]);

        if (!empty($data['branch_id'])) {
            Branch::query()->where('business_id', $businessId)->where('id', $data['branch_id'])->firstOrFail();
        }

        if (!empty($data['warehouse_id'])) {
            Warehouse::query()->where('business_id', $businessId)->where('id', $data['warehouse_id'])->firstOrFail();
        }

        if (!empty($data['warehouse_location_id'])) {
            WarehouseLocation::query()
                ->where('business_id', $businessId)
                ->where('id', $data['warehouse_location_id'])
                ->when(!empty($data['branch_id']), fn (Builder $q) => $q->where('branch_id', $data['branch_id']))
                ->when(!empty($data['warehouse_id']), fn (Builder $q) => $q->where('warehouse_id', $data['warehouse_id']))
                ->where('status', 'active')
                ->firstOrFail();
        }

        if (!empty($data['product_variant_id'])) {
            ProductVariantItem::query()
                ->where('business_id', $businessId)
                ->where('product_id', $data['product_id'])
                ->where('id', $data['product_variant_id'])
                ->firstOrFail();
        }

        if (!empty($data['batch_id'])) {
            ProductBatch::query()
                ->where('business_id', $businessId)
                ->where('product_id', $data['product_id'])
                ->where('id', $data['batch_id'])
                ->firstOrFail();
        }
    }

    private function productForScope(array $scope): Product
    {
        $businessId = (int) ($scope['business_id'] ?? AppController::businessId());

        return Product::query()
            ->where('id', $scope['product_id'])
            ->where(fn (Builder $query) => $this->scopeProductBusiness($query, $businessId))
            ->lockForUpdate()->firstOrFail();
    }

    private function scopeProductBusiness(Builder $query, int $businessId): void
    {
        if (Schema::hasColumn('products', 'business_id')) {
            $query->where('business_id', $businessId);
        }

        if (Schema::hasColumn('products', 'company_id')) {
            $method = Schema::hasColumn('products', 'business_id') ? 'orWhere' : 'where';
            $query->{$method}('company_id', $businessId);
        }
    }

    private function quantityQuery(array $scope)
    {
        $query = $this->baseLedgerQuery($scope)
            ->selectRaw('COALESCE(SUM(quantity_in), 0) - COALESCE(SUM(quantity_out), 0) as available_quantity')
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate());

        return DB::query()->fromSub($query, 'stock_quantity');
    }

    private function baseLedgerQuery(array $scope): Builder
    {
        $businessId = (int) ($scope['business_id'] ?? AppController::businessId());

        return StockLedger::query()
            ->where('business_id', $businessId)
            ->when(array_key_exists('branch_id', $scope), fn (Builder $q) => $q->where('branch_id', $scope['branch_id']))
            ->when(array_key_exists('warehouse_id', $scope), fn (Builder $q) => $q->where('warehouse_id', $scope['warehouse_id']))
            ->when(!empty($scope['product_id']), fn (Builder $q) => $q->where('product_id', $scope['product_id']))
            ->when(array_key_exists('product_variant_id', $scope), fn (Builder $q) => $q->where('product_variant_id', $scope['product_variant_id']))
            ->when(array_key_exists('batch_id', $scope), fn (Builder $q) => $q->where('batch_id', $scope['batch_id']))
            ->when(array_key_exists('warehouse_location_id', $scope) && Schema::hasColumn('stock_ledgers', 'warehouse_location_id'), fn (Builder $q) => $q->where('warehouse_location_id', $scope['warehouse_location_id']))
            ->when(!empty($scope['sale_eligible']), function (Builder $q) {
                $q->where(function (Builder $eligible) {
                    $eligible->whereNull('batch_id')->orWhereHas('batch', fn (Builder $batch) => $batch
                        ->where('status', 'active')
                        ->where(fn ($condition) => $condition->whereNull('condition_status')->orWhere('condition_status', 'saleable'))
                        ->where(fn ($expiry) => $expiry->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', now()->toDateString())));
                });
            })
            ->when(array_key_exists('stock_status', $scope), fn (Builder $q) => $q->where('stock_status', $scope['stock_status']))
            ->when(!empty($scope['exclude_stock_statuses']), fn (Builder $q) => $q->whereNotIn('stock_status', (array) $scope['exclude_stock_statuses']));
    }

    private function applyStockStatusFilter($query, string $status): void
    {
        $conditionColumns = [
            'saleable' => 'quantity_on_hand',
            'damaged' => 'damaged_quantity',
            'expired' => 'expired_quantity',
            'defective' => 'defective_quantity',
            'quarantined' => 'quarantined_quantity',
            'lost' => 'lost_quantity',
        ];

        if ($status === 'non_saleable') {
            $query->where('non_saleable_quantity', '>', 0);
        } elseif (array_key_exists($status, $conditionColumns)) {
            $query->where($conditionColumns[$status], '>', 0);
        } elseif ($status === 'out') {
            $query->where('quantity_on_hand', '=', 0);
        } elseif ($status === 'low') {
            $query->where('quantity_available', '>', 0)
                ->whereRaw('quantity_available <= COALESCE(NULLIF(reorder_stock, 0), reorder_level, 0)');
        } elseif ($status === 'over') {
            $query->where('maximum_stock', '>', 0)
                ->whereRaw('quantity_available > maximum_stock');
        } elseif ($status === 'negative') {
            $query->where('quantity_on_hand', '<', 0);
        } elseif ($status === 'reserved') {
            $query->where('reserved_quantity', '>', 0);
        } elseif ($status === 'in') {
            $query->where('quantity_available', '>', 0)
                ->whereRaw('(maximum_stock IS NULL OR maximum_stock = 0 OR quantity_available <= maximum_stock)')
                ->whereRaw('quantity_available > COALESCE(NULLIF(reorder_stock, 0), reorder_level, 0)');
        }
    }

    private function stockStatus(float $current, float $available, float $reserved, float $reorder, float $maximum): string
    {
        if ($current < 0 || $available < 0) {
            return 'Negative Stock';
        }

        if ($current <= 0) {
            return 'Out of Stock';
        }

        if ($reserved > 0 && $available <= 0) {
            return 'Reserved';
        }

        if ($maximum > 0 && $available > $maximum) {
            return 'Over Stock';
        }

        if ($reorder > 0 && $available <= $reorder) {
            return 'Low Stock';
        }

        return 'In Stock';
    }
}
