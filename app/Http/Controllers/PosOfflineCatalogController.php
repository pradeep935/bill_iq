<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Warehouse;
use App\Services\PosOfflineCatalog;
use App\Services\PosOfflinePilot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PosOfflineCatalogController extends Controller
{
    public function __invoke(Request $request, PosOfflineCatalog $catalog): JsonResponse
    {
        abort_unless(config('pos.offline_enabled'), 404);
        abort_unless($request->user()->is_active && AppController::canOpen('pos'), 403);

        $data = $request->validate([
            'section' => ['required', Rule::in(['status', 'settings', 'products', 'customers'])],
            'operator_id' => ['required', 'integer'],
            'business_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $businessId = AppController::businessId();
        abort_unless((int) $data['operator_id'] === (int) $request->user()->id
            && (int) $data['business_id'] === $businessId, 409, 'Your POS session changed. Reload POS.');

        $respond = fn (array $payload) => response()->json($payload)->header('Cache-Control', 'private, no-store');
        $branchId = (int) $data['branch_id'];
        abort_unless($branchId === AppController::branchId() || AppController::roleId() === 1, 403);
        $branch = Branch::query()->where('business_id', $businessId)->where('status', 'active')->findOrFail($branchId);
        $warehouse = Warehouse::query()->where('business_id', $businessId)->where('branch_id', $branchId)
            ->where('status', 'active')->findOrFail($data['warehouse_id']);

        $scope = [
            'operator_id' => (int) $request->user()->id,
            'business_id' => $businessId,
            'branch_id' => $branchId,
            'warehouse_id' => (int) $warehouse->id,
        ];
        PosOfflinePilot::authorize($scope);
        if ($data['section'] === 'status') {
            return $respond(['available' => true]);
        }
        $after = (int) ($data['after'] ?? 0);
        $limit = (int) ($data['limit'] ?? 50);
        $payload = match ($data['section']) {
            'settings' => $catalog->settings($scope, $branch, $warehouse),
            'products' => $catalog->products($scope, $after, $limit),
            'customers' => $catalog->customers($scope, $after, $limit),
        };

        return $respond(['scope' => $scope] + $payload);
    }
}
