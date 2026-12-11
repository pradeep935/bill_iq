<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PosOfflineRecovery
{
    public static function scope(object $device): array
    {
        return (array) array_intersect_key((array) $device, array_flip(['business_id', 'operator_id', 'branch_id', 'warehouse_id']));
    }

    public static function authorize(object $target, string $sourceUuid, bool $lock = false): void
    {
        if ($target->revoked_at !== null) {
            throw new PosSyncException('device_unauthorized', 'The replacement device authorization was revoked.', 403);
        }
        if ($target->device_uuid === $sourceUuid) {
            return;
        }
        $query = DB::table('pos_offline_recovery_grants')->where('target_device_id', $target->id)
            ->where('source_uuid', $sourceUuid)->whereNull('revoked_at');
        $grant = ($lock ? $query->lockForUpdate() : $query)->first();
        if (! $grant) {
            throw new PosSyncException('recovery_review', 'A supervisor must authorize recovery for this device pair.', 403);
        }
        if ($grant->expires_at <= now()->toDateTimeString()) {
            throw new PosSyncException('recovery_expired', 'This recovery authorization has expired. Ask a supervisor to renew it.', 403);
        }
    }
}
