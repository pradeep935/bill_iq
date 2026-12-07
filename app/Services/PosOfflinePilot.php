<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PosOfflinePilot
{
    public static function allows(array $scope): bool
    {
        return DB::table('pos_offline_pilots')->where($scope)->where('enabled', true)->exists();
    }

    public static function counters(int $business, int $operator): array
    {
        return DB::table('pos_offline_pilots')->where('business_id', $business)->where('operator_id', $operator)
            ->where('enabled', true)->get(['branch_id', 'warehouse_id'])->all();
    }

    public static function authorize(array $scope): void
    {
        if (! self::allows($scope)) {
            throw new PosSyncException('pilot_ineligible', 'This counter is not authorized for offline POS.', 403);
        }
    }
}
