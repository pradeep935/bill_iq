<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Http\Requests\SalesVoucherRequest;
use App\Models\SalesVoucher;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PosOnlineAttempt
{
    public function save(SalesVoucherRequest $request, ?int $saleId, Closure $save): SalesVoucher
    {
        $uuid = $request->header('X-BillIQ-Transaction');
        if ($uuid === null) {
            return $save();
        }

        abort_unless(Str::isUuid($uuid), 422, 'Invalid POS transaction UUID.');
        $uuid = strtolower($uuid);
        $businessId = AppController::businessId();
        $operatorId = (int) $request->user()->id;
        abort_unless(
            $businessId === (int) $request->header('X-BillIQ-Business') && $operatorId === (int) $request->header('X-BillIQ-Operator'),
            409,
            'Your POS session changed.',
        );
        $hash = hash('sha256', json_encode([$saleId, $request->validated()], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($uuid, $businessId, $operatorId, $hash, $save) {
            if (! $this->reserve($uuid, $businessId, $operatorId, $hash)) {
                $existing = DB::table('pos_online_attempts')->where('transaction_uuid', $uuid)->lockForUpdate()->first();
                abort_unless($existing && (int) $existing->business_id === $businessId
                    && (int) $existing->operator_id === $operatorId && hash_equals($existing->payload_hash, $hash), 409, 'POS transaction already used.');

                return SalesVoucher::query()->where('business_id', $businessId)->findOrFail($existing->sales_voucher_id);
            }

            $voucher = $save();
            $this->complete($uuid, $voucher->id);

            return $voucher;
        }, 3);
    }

    public function reserve(string $uuid, int $businessId, int $operatorId, string $hash): bool
    {
        return (bool) DB::table('pos_online_attempts')->insertOrIgnore([
            'transaction_uuid' => $uuid,
            'business_id' => $businessId,
            'operator_id' => $operatorId,
            'payload_hash' => $hash,
            'created_at' => now(),
        ]);
    }

    public function complete(string $uuid, int $saleId): void
    {
        DB::table('pos_online_attempts')->where('transaction_uuid', $uuid)->update(['sales_voucher_id' => $saleId]);
    }
}
