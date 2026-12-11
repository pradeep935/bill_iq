<?php

namespace App\Http\Controllers;

use App\Services\PosOfflinePilot;
use App\Services\PosOfflineRecovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosOfflineRecoveryController extends Controller
{
    public function update(Request $request, int $business): JsonResponse
    {
        abort_unless($request->user()->is_active && $request->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'target_uuid' => ['required', 'uuid'],
            'source_uuid' => ['required', 'uuid', 'different:target_uuid'],
            'enabled' => ['required', 'boolean'],
            'allow_unregistered_source' => ['sometimes', 'boolean'],
        ]);
        $sourceUuid = strtolower($data['source_uuid']);
        $targetUuid = strtolower($data['target_uuid']);
        abort_if($sourceUuid === $targetUuid, 422);
        $target = DB::table('pos_offline_devices')->where('business_id', $business)->where('device_uuid', $targetUuid)->first();
        abort_unless($target, 404);
        $key = ['target_device_id' => $target->id, 'source_uuid' => $sourceUuid];
        if ($data['enabled']) {
            abort_unless(config('pos.offline_enabled') && $target->revoked_at === null, 403);
            $scope = PosOfflineRecovery::scope($target);
            PosOfflinePilot::authorize($scope);
            $known = DB::table('pos_offline_devices')->where('device_uuid', $sourceUuid);
            $source = (clone $known)->where($scope)->first();
            abort_unless($source || (! $known->exists() && ($data['allow_unregistered_source'] ?? false)),
                422, 'Verify the original browser identity and counter before authorizing this recovery.');
            DB::table('pos_offline_recovery_grants')->upsert([$key + [
                'approved_by' => $request->user()->id, 'expires_at' => now()->addHours(2),
                'revoked_at' => null, 'created_at' => now(), 'updated_at' => now(),
            ]], array_keys($key), ['approved_by', 'expires_at', 'revoked_at', 'updated_at']);
        } else {
            DB::table('pos_offline_recovery_grants')->where($key)->update(['revoked_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['enabled' => (bool) $data['enabled']])->header('Cache-Control', 'private, no-store');
    }
}
