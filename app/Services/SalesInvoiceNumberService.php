<?php

namespace App\Services;

use App\Models\SalesVoucher;
use Illuminate\Support\Carbon;

class SalesInvoiceNumberService
{
    public function next(int $businessId, ?int $branchId = null, ?string $invoiceDate = null): array
    {
        $year = date('Y');
        $voucherPrefix = 'SAL-' . $year . '-';
        $invoicePrefix = 'INV-' . $year . '-';

        return [
            'voucher_number' => $this->nextForPrefix($businessId, 'voucher_number', $voucherPrefix),
            'invoice_number' => $this->nextInOwnSeries($businessId, $invoiceDate)
                ?? $this->nextForPrefix($businessId, 'invoice_number', $invoicePrefix),
        ];
    }

    public function nextCreditNote(int $businessId, ?int $branchId = null): array
    {
        $year = date('Y');
        $voucherPrefix = 'SR-' . $year . '-';
        $creditPrefix = 'CN-' . $year . '-';

        return [
            'voucher_number' => $this->nextReturnForPrefix($businessId, 'voucher_number', $voucherPrefix),
            'credit_note_number' => $this->nextReturnForPrefix($businessId, 'credit_note_number', $creditPrefix),
        ];
    }

    public function nextDebitNote(int $businessId): string
    {
        $prefix = 'DN-' . date('Y') . '-';
        $last = \App\Models\SalesDebitNote::query()->where('business_id', $businessId)
            ->where('debit_note_number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('id')->value('debit_note_number');
        $next = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * A business that brought its own series (HSJE/867/26-27) keeps counting in it,
     * starting again from 1 each April. Null when it has no such series.
     */
    private function nextInOwnSeries(int $businessId, ?string $invoiceDate): ?string
    {
        $latest = SalesVoucher::query()
            ->where('business_id', $businessId)
            ->where('invoice_number', 'like', '%/%/__-__')
            ->orderByDesc('id')
            ->value('invoice_number');
        if (!$latest || !preg_match('#^([^/]+)/\d+/\d{2}-\d{2}$#', $latest, $match)) {
            return null;
        }

        $date = Carbon::parse($invoiceDate ?: now());
        $start = $date->month >= 4 ? $date->year : $date->year - 1;
        $year = sprintf('%02d-%02d', $start % 100, ($start + 1) % 100);
        $last = SalesVoucher::query()
            ->where('business_id', $businessId)
            ->where('invoice_number', 'like', $match[1] . '/%/' . $year)
            ->lockForUpdate()
            ->pluck('invoice_number')
            ->max(fn ($number) => (int) explode('/', $number)[1]);

        return $match[1] . '/' . ((int) $last + 1) . '/' . $year;
    }

    private function nextForPrefix(int $businessId, string $column, string $prefix): string
    {
        $last = SalesVoucher::query()
            ->where('business_id', $businessId)
            ->where($column, 'like', $prefix . '%')
            ->where($column, 'not like', $prefix . '%-R%') // archived edit versions
            ->lockForUpdate()
            // Highest number, not newest row: editing an old invoice re-creates it under its old number.
            ->orderByRaw("LENGTH($column) DESC")
            ->orderByDesc($column)
            ->value($column);
        $next = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    private function nextReturnForPrefix(int $businessId, string $column, string $prefix): string
    {
        $last = \App\Models\SalesReturnVoucher::query()
            ->where('business_id', $businessId)
            ->where($column, 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('id')
            ->value($column);
        $next = $last ? ((int) substr($last, strlen($prefix)) + 1) : 1;

        return $prefix . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}
