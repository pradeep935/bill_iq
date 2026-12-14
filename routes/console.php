<?php

use App\Jobs\ProcessPurchaseImport;
use App\Models\PurchaseImport;
use App\Services\PurchaseCredits;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('send:emails')->everyMinute();
Schedule::command('plans:remind')->dailyAt('09:00');

Artisan::command('purchase-imports:maintain', function () {
    if (! config('purchase_imports.enabled') || ! Schema::hasTable('purchase_imports')) {
        return;
    }
    $credits = app(PurchaseCredits::class);
    // Recover abandoned work only after the worker timeout and reservation visibility period.
    PurchaseImport::whereIn('status', ['ocr_processing', 'ai_processing', 'matching', 'queued', 'uploaded'])
        ->where('updated_at', '<', now()->subHours(2))->whereNull('voucher_id')->chunkById(50, function ($rows) {
            foreach ($rows as $row) {
                if ($row->status === 'uploaded') {
                    PurchaseImport::whereKey($row->id)->where('business_id', $row->business_id)
                        ->where('status', 'uploaded')->update(['status' => 'failed', 'failure' => 'Queue dispatch interrupted. Retry processing.']);

                    continue;
                }
                (new ProcessPurchaseImport($row->business_id, $row->id, $row->attempt,
                    $row->ocr_type, (int) ($row->extraction['price'] ?? 0)))->failed(null);
            }
        });
    if (! $credits->enabled()) {
        return;
    }
    DB::table('purchase_credit_payments')->whereIn('status', ['pending', 'refunding'])
        ->where('updated_at', '<', now()->subMinutes(2))->orderBy('updated_at')->limit(20)->get()
        ->each(function ($payment) use ($credits) {
            try {
                $credits->reconcile($payment);
            } catch (Throwable) {
                $this->warn('Verification pending for order '.$payment->id);
            }
            DB::table('purchase_credit_payments')->where('business_id', $payment->business_id)
                ->where('id', $payment->id)->update(['updated_at' => now()]);
        });
})->purpose('Recover stalled imports and reconcile pending UPI transactions');

Schedule::command('purchase-imports:maintain')->everyTenMinutes()->withoutOverlapping();
