<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProductBulkStatusRequest;
use App\Http\Requests\ProductMasterRequest;
use App\Services\HsnSacSearchService;
use App\Services\ProductMasterService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ProductController extends Controller
{
    private ProductMasterService $products;

    public function __construct(ProductMasterService $products)
    {
        $this->products = $products;
    }

    public function index()
    {
        if ($redirect = AppController::guardPage('products')) {
            return $redirect;
        }

        return Inertia::render('Product/Index', [
            'page' => 'products',
            'title' => 'Products & Barcode',
            'role_id' => Auth::user()->role_id,
        ]);
    }

    public function products(Request $request)
    {
        $this->authorizeProductView();

        return response()->json(
            $this->products->presentPaginator(
                $this->products->list($request->all())
            ) + ['cards' => $this->products->cards()]
        );
    }

    public function references()
    {
        $this->authorizeProductView();

        return response()->json($this->products->references());
    }

    public function show(int $product)
    {
        $this->authorizeProductView();

        $details = $this->products->present($this->products->find($product, true));
        if ($details['product_type'] === 'goods' && (AppController::canOpen('inventory-current-stock') || AppController::canOpen('inventory'))) {
            $scope = ['business_id' => AppController::businessId(), 'product_id' => $product];
            $branch = AppController::branchId();
            if ($branch) {
                $scope['branch_id'] = $branch;
            }
            $stock = app(StockService::class);
            $details['stock_summary'] = [
                'physical' => round($stock->getPhysicalStock($scope), 3),
                'available' => $stock->getAvailableToSell($scope),
                'branch_only' => (bool) $branch,
            ];
        }

        return response()->json(['product' => $details]);
    }

    public function store(ProductMasterRequest $request)
    {
        $product = $this->products->create($request->validated());

        return response()->json([
            'message' => 'Product saved successfully.',
            'product' => $this->products->present($product),
        ], 201);
    }

    public function update(ProductMasterRequest $request, int $product)
    {
        $productModel = $this->products->find($product);
        $updatedProduct = $this->products->update($productModel, $request->validated());

        return response()->json([
            'message' => 'Product updated successfully.',
            'product' => $this->products->present($updatedProduct),
        ]);
    }

    public function save(ProductMasterRequest $request)
    {
        $productId = (int) $request->input('id', 0);

        if ($productId > 0) {
            return $this->update($request, $productId);
        }

        return $this->store($request);
    }

    public function destroy(int $product)
    {
        $this->authorizeProductManage();

        $productModel = $this->products->find($product);
        $this->products->softDelete($productModel);

        return response()->json([
            'message' => 'Product deleted successfully.',
        ]);
    }

    public function restore(int $product)
    {
        $this->authorizeProductManage();

        $productModel = $this->products->find($product, true);
        $restoredProduct = $this->products->restore($productModel);

        return response()->json([
            'message' => 'Product restored successfully.',
            'product' => $this->products->present($restoredProduct),
        ]);
    }

    public function forceDelete(int $product)
    {
        $user = Auth::user();

        abort_unless($user && $user->isSuperAdmin(), 403);

        $productModel = $this->products->find($product, true);
        $this->products->forceDelete($productModel);

        return response()->json([
            'message' => 'Product permanently deleted successfully.',
        ]);
    }

    public function duplicate(int $product)
    {
        $this->authorizeProductManage();

        $productModel = $this->products->find($product);
        $duplicatedProduct = $this->products->duplicate($productModel);

        return response()->json([
            'message' => 'Product duplicated successfully.',
            'product' => $this->products->present($duplicatedProduct),
        ], 201);
    }

    public function bulkStatus(ProductBulkStatusRequest $request)
    {
        $data = $request->validated();

        $updatedCount = $this->products->bulkStatus($data['ids'], $data['status']);

        return response()->json([
            'message' => 'Product status updated successfully.',
            'updated_count' => $updatedCount,
        ]);
    }

    public function hsnSearch(Request $request, HsnSacSearchService $search)
    {
        $this->authorizeProductView();

        $result = $search->search($request->query());

        return response()->json($request->boolean('with_meta') ? $result : $result['data']);
    }

    public function barcodePrinterSettings()
    {
        $settings = DB::table('companies')->where('id', AppController::businessId())->value('barcode_printer_settings');
        $user = Auth::user();

        return response()->json([
            'settings' => $settings === null ? null : json_decode($settings, true),
            'can_manage' => $user->isAdmin() || $user->isSuperAdmin(),
        ]);
    }

    public function saveBarcodePrinterSettings(Request $request)
    {
        $this->authorizeProductManage();

        $settings = $request->validate([
            'size' => 'required|in:sheet,38x25,50x25,50x38,75x50,100x50,custom',
            'paper' => 'required|in:label,5x8,roll3',
            'width' => 'required|numeric|between:20,150',
            'height' => 'required|numeric|between:15,150',
            'rollWidth' => 'nullable|numeric|between:1,500',
            'columnGap' => 'nullable|numeric|between:0,100',
            'leftOffset' => 'required|numeric|between:0,100',
            'across' => 'nullable|integer|in:2,3,4',
        ]);

        if ($settings['size'] !== 'sheet') {
            [$width, $height] = $settings['size'] === 'custom'
                ? [$settings['width'], $settings['height']]
                : explode('x', $settings['size']);

            // Stickers side by side on the roll; settings saved before this choice existed mean three.
            $across = (int) ($settings['across'] ?? 3);

            if ($settings['paper'] === 'roll3' && (
                !isset($settings['rollWidth'], $settings['columnGap'])
                || $across * $width + ($across - 1) * $settings['columnGap'] + $settings['leftOffset'] > $settings['rollWidth'] + 0.000001
            )) {
                throw ValidationException::withMessages(['rollWidth' => "The roll must fit {$across} stickers, the gaps between them and the left offset."]);
            }

            if ($settings['paper'] === '5x8' && ($width > 117 || $height > 193.2)) {
                throw ValidationException::withMessages(['paper' => 'The label is too large for the selected paper.']);
            }
        }

        DB::table('companies')->where('id', AppController::businessId())->update([
            'barcode_printer_settings' => json_encode($settings, JSON_THROW_ON_ERROR),
        ]);

        return response()->json(['settings' => $settings]);
    }

    /** Every purchase and sale of the product: date, bill, supplier or customer, quantity, rate and amount. */
    public function history(Request $request, int $product, \App\Services\ProductHistoryService $history)
    {
        $this->authorizeProductView();
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $model = $this->products->find($product, true);
        $purchases = AppController::canOpen('purchases');
        $sales = AppController::canOpen('sales');
        $stock = AppController::canOpen('inventory-current-stock') || AppController::canOpen('inventory');
        abort_unless($purchases || $sales || $stock, 403);

        return response()->json([
            'product' => ['id' => $model->id, 'name' => $model->name, 'sku' => $model->sku, 'unit' => $this->unitLabel($model)],
            ...$history->history(AppController::businessId(), $model->id, ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null, 'purchases' => $purchases, 'sales' => $sales, 'stock' => $stock]),
        ]);
    }

    private function unitLabel($product): ?string
    {
        $unit = $product->unit_id ? DB::table('units')->where('id', $product->unit_id)->first(['code', 'name']) : null;
        $text = $product->getAttributes()['unit'] ?? null;

        return $unit?->code ?: ($unit?->name ?: (is_string($text) && $text !== '' ? $text : null));
    }

    private function authorizeProductView(): void
    {
        abort_unless(AppController::canOpen('products'), 403);
    }

    private function authorizeProductManage(): void
    {
        $user = Auth::user();

        abort_unless($user && ($user->isSuperAdmin() || $user->isAdmin()), 403);
    }
}
