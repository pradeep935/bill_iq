<?php

namespace App\Jobs;

use App\Models\PurchaseImport;
use App\Services\InvoiceExtractor;
use App\Services\PurchaseCredits;
use App\Services\PurchaseImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ProcessPurchaseImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public bool $failOnTimeout = true;

    public function __construct(public int $business, public int $id, public int $attempt,
        public string $mode = 'local', public int $price = 0, public array $selected = [])
    {
        $this->onConnection(config('purchase_imports.connection'))->onQueue('purchase-imports');
    }

    private function query()
    {
        return PurchaseImport::where('business_id', $this->business)->whereKey($this->id)
            ->where('attempt', $this->attempt)->whereNull('voucher_id');
    }

    public function handle(InvoiceExtractor $extractor, PurchaseCredits $credits): void
    {
        if (! config('purchase_imports.enabled')) {
            $this->finish($credits, true);

            return;
        }
        $claimed = $this->query()->where('status', 'queued')->update([
            'status' => $this->price ? 'ai_processing' : 'ocr_processing', 'progress' => 5, 'started_at' => now(),
        ]);
        if (! $claimed) {
            return;
        }
        try {
            $bill = $this->query()->firstOrFail();
            $pages = $bill->extraction['pages'] ?? [];
            $previous = PurchaseImport::where('business_id', $this->business)->where('fingerprint', $bill->fingerprint)
                ->whereIn('status', ['ready', 'submitted'])->whereNotNull('extraction')->latest('id')->first();
            $index = 0;
            foreach ($bill->files as $file) {
                for ($page = 1; $page <= $file['pages']; $page++, $index++) {
                    if ($this->price && ! in_array($index, $this->selected, true)) {
                        continue;
                    }
                    $cached = $previous->extraction['pages'][$index] ?? null;
                    if ($cached && empty($cached['failed']) && (! $this->price || ($cached['mode'] ?? '') === $this->mode)) {
                        $result = $cached;
                        unset($result['charged_attempt']);
                    } elseif (! $this->price && ! empty($pages[$index]) && empty($pages[$index]['failed'])) {
                        continue;
                    } else {
                        try {
                            $key = $this->price ? hash('sha256', "$this->business:$bill->fingerprint:$index:$this->mode") : null;
                            $result = $extractor->extract($file, $page, $key, $this->mode);
                            if (empty($result['items']) && empty($result['invoice_number']) && empty($result['grand_total'])) {
                                $result['failed'] = true;
                            }
                            $result['mode'] = $this->mode;
                            if ($key && empty($result['failed'])) {
                                $result['charged_attempt'] = $this->attempt;
                            }
                        } catch (\Throwable) {
                            $result = ($pages[$index] ?? ['items' => []]) + ['failed' => true];
                            $result['failed'] = true;
                        }
                    }
                    $pages[$index] = $result;
                    $updated = $this->query()->whereIn('status', ['ocr_processing', 'ai_processing'])->update([
                        'extraction' => json_encode(['pages' => $pages, 'price' => $this->price], JSON_THROW_ON_ERROR), 'progress' => 5 + (int) (85 * ($index + 1) / $bill->pages)]);
                    if (! $updated && ! $this->query()->whereIn('status', ['ocr_processing', 'ai_processing'])->exists()) {
                        return;
                    }
                }
            }
            $this->query()->whereIn('status', ['ocr_processing', 'ai_processing'])->update(['status' => 'matching', 'progress' => 95]);
            $this->finish($credits);
        } catch (\Throwable) {
            $this->finish($credits, true);
        }
    }

    public function failed(?\Throwable $e): void
    {
        $this->finish(app(PurchaseCredits::class), true);
    }

    private function finish(PurchaseCredits $credits, bool $failure = false): void
    {
        DB::transaction(function () use ($credits, $failure) {
            $bill = $this->query()->whereIn('status', ['queued', 'ocr_processing', 'ai_processing', 'matching'])->lockForUpdate()->first();
            if (! $bill) {
                return;
            }
            $pages = $bill->extraction['pages'] ?? [];
            $used = 0;
            $fields = ['items' => []];
            $failed = 0;
            foreach ($pages as $page) {
                if (! empty($page['failed'])) {
                    $failed++;
                }
                if (($page['charged_attempt'] ?? null) === $this->attempt) {
                    $used += $this->price;
                }
                foreach (['supplier_name', 'mobile', 'billing_address', 'gstin', 'invoice_number', 'invoice_date',
                    'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'round_off', 'grand_total'] as $key) {
                    if (! isset($page[$key])) {
                        continue;
                    }
                    if (isset($fields[$key]) && $fields[$key] != $page[$key]) {
                        $fields['conflict'] = true;
                    }
                    $fields[$key] = $page[$key];
                }
                if (! empty($page['conflict'])) {
                    $fields['conflict'] = true;
                }
                array_push($fields['items'], ...($page['items'] ?? []));
            }
            $credits->settle($bill, $used);
            $failure = $failure || $failed === count($pages);
            $suggested = [];
            if (! $failure && count($fields['items']) <= 300) {
                $input = $fields;
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['invoice_date'] ?? '')) {
                    unset($input['invoice_date']);
                }
                $matches = app(PurchaseImportService::class)->matches($this->business, $input, PurchaseImport::options($this->business));
                $suggested['supplier_id'] = $matches['supplier_id'];
                foreach ($matches['items'] as $i => $match) {
                    $suggested['items'][$i] = [
                        'product_id' => $match['product_id'],
                        'product_variant_id' => $match['variant'],
                        'factor' => $match['factor'],
                    ];
                }
                if (! $bill->duplicate && count($matches['duplicates'])) {
                    $bill->duplicate = true;
                    PurchaseImport::record($this->business, null, 'Duplicate detected', $bill->id);
                }
            }
            $bill->update([
                'status' => $failure ? 'failed' : 'ready', 'progress' => 100, 'completed_at' => now(),
                'failure' => ($failure || $failed) ? 'One or more pages could not be read. Check the originals, retry or review manually.' : null,
                'extraction' => compact('pages', 'fields', 'suggested'), 'credits' => $bill->credits + $used,
                'supplier_name' => mb_substr((string) ($fields['supplier_name'] ?? ''), 0, 250),
                'invoice_number' => mb_substr((string) ($fields['invoice_number'] ?? ''), 0, 100),
                'amount' => is_numeric($fields['grand_total'] ?? null) && abs($fields['grand_total']) < 1e12 ? $fields['grand_total'] : null,
            ]);
            if (! $failure) {
                PurchaseImport::record($this->business, null, 'Processing successful', $bill->id);
            }
            PurchaseImport::record($this->business, null, $failure ? 'Processing failed' : 'Ready for review', $bill->id);
        });
    }
}
