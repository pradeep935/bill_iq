<?php

namespace App\Services;

use App\Models\PurchaseImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class PurchaseCredits
{
    public function pricing(): array
    {
        $raw = DB::table('purchase_import_settings')->where('business_id', 0)->value('options');

        return json_decode($raw ?: '{}', true) + ['normal' => 0, 'advanced' => 0, 'packages' => []];
    }

    public function wallet(int $business): array
    {
        $row = DB::table('purchase_credit_wallets')->where('business_id', $business)->first();

        return ['balance' => (int) ($row->balance ?? 0), 'reserved' => (int) ($row->reserved ?? 0)];
    }

    private function change(int $business, int $actor, string $key, string $type, int $delta, int $held, ?int $import = null): void
    {
        DB::transaction(function () use ($business, $actor, $key, $type, $delta, $held, $import) {
            $wallets = DB::table('purchase_credit_wallets');
            $wallets->insertOrIgnore(['business_id' => $business]);
            $wallet = $wallets->where('business_id', $business)->lockForUpdate()->first();
            $entries = DB::table('purchase_credit_entries');
            $prior = $entries->where('business_id', $business)->where('operation', $key)->lockForUpdate()->first();
            if ($prior) {
                abort_if((int) $prior->delta !== $delta || (int) $prior->held !== $held, 409);

                return;
            }
            $balance = $wallet->balance + $delta;
            $reserved = $wallet->reserved + $held;
            if ($reserved < 0 || $balance < $reserved) {
                throw ValidationException::withMessages(['credits' => 'Insufficient unreserved credits.']);
            }
            $wallets->update(compact('balance', 'reserved'));
            DB::table('purchase_credit_entries')->insert(compact('type', 'delta', 'held', 'balance', 'reserved') + [
                'business_id' => $business, 'user_id' => $actor, 'import_id' => $import, 'operation' => $key, 'created_at' => now(),
            ]);
            PurchaseImport::record($business, $actor, $type, $import, compact('key', 'delta', 'held'));
        });
    }

    public function reserve(PurchaseImport $bill, int $actor, int $cost): void
    {
        abort_unless($cost > 0, 422);
        $this->change($bill->business_id, $actor, "hold:$bill->id:$bill->attempt", 'OCR reserved', 0, $cost, $bill->id);
    }

    public function settle(PurchaseImport $bill, int $used): void
    {
        $hold = DB::table('purchase_credit_entries')->where('business_id', $bill->business_id)
            ->where('operation', "hold:$bill->id:$bill->attempt")->first();
        if (! $hold) {
            abort_if($used > 0, 409);

            return;
        }
        abort_unless($used >= 0 && $used <= $hold->held, 409);
        $this->change($bill->business_id, $hold->user_id, "settle:$bill->id:$bill->attempt", 'OCR settled', -$used, -$hold->held, $bill->id);
    }

    public function enabled(): bool
    {
        $config = config('purchase_imports.gateway');

        return str_starts_with((string) $config['url'], 'https://') && $config['key'] && strlen((string) $config['secret']) >= 32;
    }

    // A server-side adapter must verify the underlying UPI transaction before reporting paid.
    public function gateway(object $payment, string $action): array
    {
        abort_unless($this->enabled() && in_array($action, ['checkout', 'verify', 'refund']), 503);
        $config = config('purchase_imports.gateway');
        try {
            $response = Http::withToken($config['key'])->withoutRedirecting()->timeout(15)
                ->withHeaders(['Idempotency-Key' => $action.':'.$payment->id])
                ->post(rtrim($config['url'], '/').'/'.$action, [
                    'order_id' => $payment->id, 'paise' => (int) $payment->paise, 'currency' => 'INR', 'method' => 'upi',
                    'transaction_id' => $payment->transaction_id,
                ]);
        } catch (\Throwable) {
            abort(503, 'Payment verification unavailable. Check again later.');
        }
        $data = $response->json();
        abort_unless($response->successful() && is_array($data) && ($data['order_id'] ?? null) === $payment->id
            && ($data['paise'] ?? null) === (int) $payment->paise && ($data['currency'] ?? '') === 'INR'
            && ($data['method'] ?? '') === 'upi', 502, 'Unable to verify payment details.');

        return $data;
    }

    public function reconcile(object $payment): void
    {
        $data = $this->gateway($payment, 'verify');
        $this->applyVerified($payment, $data);
    }

    private function applyVerified(object $payment, array $data): void
    {
        DB::transaction(function () use ($payment, $data) {
            $query = DB::table('purchase_credit_payments')->where('id', $payment->id)->where('business_id', $payment->business_id);
            $p = $query->lockForUpdate()->first();
            $state = $data['status'] ?? '';
            if ($state === 'failed' && $p->status === 'pending') {
                $query->update(['status' => 'failed', 'updated_at' => now()]);
            }
            if (! in_array($state, ['paid', 'refunded'])) {
                return;
            }
            $tx = $data['transaction_id'] ?? '';
            abort_unless(is_string($tx) && $tx !== '' && strlen($tx) <= 160, 502);
            if ($p->transaction_id) {
                abort_unless($tx === $p->transaction_id, 409);
            }
            if ($state === 'paid' && in_array($p->status, ['pending', 'failed'])) {
                $query->update(['status' => 'paid', 'transaction_id' => $tx, 'updated_at' => now()]);
                $this->change($p->business_id, $p->user_id, 'paid:'.$p->id, 'UPI recharge', $p->credits, 0);
            }
            if ($state === 'refunded' && $p->status === 'refunding' && ! empty($data['refund_id'])) {
                $query->update(['status' => 'refunded', 'refund_id' => $data['refund_id'], 'updated_at' => now()]);
                $this->change($p->business_id, $p->user_id, 'refund:'.$p->id, 'UPI refund', -$p->credits, -$p->credits);
            }
        });
    }

    public function approveRefund(object $p, int $actor): void
    {
        DB::transaction(function () use ($p, $actor) {
            $query = DB::table('purchase_credit_payments')->where('business_id', $p->business_id)->where('id', $p->id);
            $row = $query->lockForUpdate()->first();
            abort_unless(in_array($row->status, ['requested', 'refunding']), 409);
            $this->change($p->business_id,$actor,'refund-hold:'.$p->id,'Refund reserved',0,$p->credits);
            $query->update(['status' => 'refunding', 'updated_at' => now()]);
        });
        $this->gateway($p,'refund');
        $this->reconcile($p);
    }
}
