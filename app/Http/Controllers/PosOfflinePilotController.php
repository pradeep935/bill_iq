<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosOfflinePilotController extends Controller
{
    public function index(Request $request, int $business): JsonResponse
    {
        abort_unless($request->user()->is_active && $request->user()->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $business)->exists(), 404);

        return response()->json(['counters' => DB::table('pos_offline_pilots')->where('business_id', $business)->get()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, int $business): JsonResponse
    {
        abort_unless($request->user()->is_active && $request->user()->isSuperAdmin(), 403);
        abort_unless(DB::table('companies')->where('id', $business)->exists(), 404);
        $data = $request->validate([
            'operator_id' => ['required', 'integer', 'min:1'],
            'branch_id' => ['required', 'integer', 'min:1'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'enabled' => ['required', 'boolean'],
        ]);
        $scope = ['business_id' => $business] + array_map('intval', array_diff_key($data, ['enabled' => true]));
        if ($data['enabled']) {
            $member = DB::table('company_user_access')->join('users', 'users.id', '=', 'company_user_access.user_id')
                ->where('company_id', $business)->where('user_id', $scope['operator_id'])
                ->where('company_user_access.status', 'active')->where('users.is_active', true)->exists();
            $warehouse = Warehouse::query()->where('business_id', $business)->where('branch_id', $scope['branch_id'])
                ->where('status', 'active')->whereKey($scope['warehouse_id'])->exists();
            abort_unless($member && $warehouse, 422, 'Choose an active company operator and counter.');
        }
        DB::table('pos_offline_pilots')->upsert([$scope + [
            'enabled' => (bool) $data['enabled'], 'updated_by' => $request->user()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]], array_keys($scope), ['enabled', 'updated_by', 'updated_at']);

        return response()->json(['enabled' => (bool) $data['enabled']])->header('Cache-Control', 'private, no-store');
    }
}
