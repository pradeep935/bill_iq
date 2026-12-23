<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\SalesDebitNote;
use App\Models\SalesItem;
use App\Models\SalesReturnVoucher;
use App\Models\SalesVoucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Credit and debit notes for an amount, against a posted invoice, with no goods moving:
 * - Credit note: rate difference, a discount given later, short supply. Saved as a sales return of type
 *   "value_adjustment", so invoice balance, customer ledger, accounts and GSTR-1 treat it like any credit note.
 * - Debit note: a later charge or a rate billed too low. The customer owes more; output GST goes up.
 * Each line names an invoice line, so HSN and GST rate come from the invoice.
 */
class SalesAdjustmentNoteService
{
    public const VALUE_CREDIT = 'value_adjustment';

    public function __construct(private SalesInvoiceNumberService $numbers, private SalesReturnService $returns)
    {
    }

    public function searchInvoices(string $search): array
    {
        $query = SalesVoucher::query()->with('customer')->whereIn('status', ['confirmed', 'approved']);
        AppController::applyTenantScope($query, 'sales_vouchers');
        $like = '%' . $search . '%';

        return $query->where(fn (Builder $q) => $q->where('invoice_number', 'like', $like)
            ->orWhere('customer_name_snapshot', 'like', $like)->orWhere('customer_mobile_snapshot', 'like', $like)
            ->orWhere('customer_gstin_snapshot', 'like', $like)
            ->orWhereHas('customer', fn (Builder $c) => $c->where('customer_name', 'like', $like)->orWhere('mobile', 'like', $like)->orWhere('gstin', 'like', $like)))
            ->latest('id')->limit(20)->get()
            ->map(fn (SalesVoucher $sale) => $this->invoiceSummary($sale))->values()->all();
    }

    /** The invoice and its lines, with what has been credited and debited on each so far. */
    public function invoice(int $saleId): array
    {
        $sale = $this->sale($saleId);
        $sale->loadMissing(['items.unit', 'customer']);
        $credited = self::creditedByLine($sale->items->pluck('id')->all());
        $debited = self::debitedByLine($sale->items->pluck('id')->all());

        return $this->invoiceSummary($sale) + [
            'lines' => $sale->items->map(fn (SalesItem $item) => [
                'sales_item_id' => $item->id,
                'product' => $item->product_name_snapshot,
                'hsn_code' => $item->hsn_code_snapshot,
                'quantity' => (float) $item->quantity + (float) $item->free_quantity,
                'unit' => optional($item->unit)->code,
                'taxable_amount' => (float) $item->taxable_amount,
                'gst_rate' => (float) $item->gst_rate,
                'cess_rate' => (float) $item->cess_rate,
                'credited' => round($credited[$item->id] ?? 0, 2),
                'debited' => round($debited[$item->id] ?? 0, 2),
                'creditable' => round(max(0, (float) $item->taxable_amount + ($debited[$item->id] ?? 0) - ($credited[$item->id] ?? 0)), 2),
            ])->values()->all(),
        ];
    }

    /**
     * @param array{sales_voucher_id:int, note_date:string, reason:string, remarks?:?string, lines:list<array{sales_item_id:int, amount:float}>} $data
     */
    public function createCreditNote(array $data): SalesReturnVoucher
    {
        return DB::transaction(function () use ($data) {
            $sale = $this->sale((int) $data['sales_voucher_id'], true);
            $items = $this->lines($sale, $data['lines']);
            $credited = self::creditedByLine(array_keys($items));
            $debited = self::debitedByLine(array_keys($items));

            $rows = [];
            foreach ($data['lines'] as $index => $line) {
                $item = $items[(int) $line['sales_item_id']];
                $amount = round((float) $line['amount'], 2);
                $limit = round((float) $item->taxable_amount + ($debited[$item->id] ?? 0) - ($credited[$item->id] ?? 0), 2);
                if ($amount > $limit + 0.004) {
                    throw ValidationException::withMessages(["lines.$index.amount" => "{$item->product_name_snapshot}: at most Rs. " . number_format(max(0, $limit), 2) . ' can still be credited on this line.']);
                }
                // The invoice line's own tax, in proportion, so the credit matches what was charged.
                $ratio = (float) $item->taxable_amount > 0 ? $amount / (float) $item->taxable_amount : 0;
                $tax = fn (string $column, string $rate) => $ratio > 0 ? round((float) $item->{$column} * $ratio, 2) : round($amount * (float) $item->{$rate} / 100, 2);
                $row = [
                    'sales_item_id' => $item->id, 'product_id' => $item->product_id, 'product_variant_id' => $item->product_variant_id,
                    'unit_id' => $item->unit_id, 'product_name_snapshot' => $item->product_name_snapshot, 'sku_snapshot' => $item->sku_snapshot,
                    'hsn_code_snapshot' => $item->hsn_code_snapshot, 'quantity' => 0, 'selling_rate' => 0, 'discount_amount' => 0,
                    'taxable_amount' => $amount, 'gst_rate' => (float) $item->gst_rate, 'cgst_rate' => (float) $item->cgst_rate,
                    'sgst_rate' => (float) $item->sgst_rate, 'igst_rate' => (float) $item->igst_rate,
                    'cgst_amount' => $tax('cgst_amount', 'cgst_rate'), 'sgst_amount' => $tax('sgst_amount', 'sgst_rate'),
                    'igst_amount' => $tax('igst_amount', 'igst_rate'), 'cess_rate' => (float) $item->cess_rate, 'cess_amount' => $tax('cess_amount', 'cess_rate'),
                    'return_reason' => $data['reason'], 'condition_status' => null, 'restock_status' => 'non_restockable',
                ];
                $row['line_total'] = round($amount + $row['cgst_amount'] + $row['sgst_amount'] + $row['igst_amount'] + $row['cess_amount'], 2);
                $rows[] = $row;
            }
            $totals = $this->totals($rows);
            // Money still due on the invoice is reduced first; anything beyond that stays as the customer's credit.
            $adjustment = round(min(max(0, (float) $sale->balance_amount), $totals['grand_total']), 2);
            $numbers = $this->numbers->nextCreditNote($sale->business_id, $sale->branch_id);

            $note = SalesReturnVoucher::query()->create(array_merge($numbers, [
                'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'warehouse_id' => $sale->warehouse_id,
                'customer_id' => $sale->customer_id, 'sales_voucher_id' => $sale->id, 'return_date' => $data['note_date'],
                'return_type' => self::VALUE_CREDIT, 'tax_type' => $sale->tax_type, 'place_of_supply_state_id' => $sale->place_of_supply_state_id,
                'subtotal' => $totals['taxable_amount'], 'discount_amount' => 0, 'refund_amount' => 0,
                'adjustment_amount' => $adjustment, 'balance_amount' => round($totals['grand_total'] - $adjustment, 2),
                'settlement_type' => $adjustment > 0 ? 'invoice_adjustment' : 'customer_credit',
                'status' => 'draft', 'reason' => $data['reason'], 'remarks' => $data['remarks'] ?? null, 'created_by' => Auth::id(),
            ], $totals));
            foreach ($rows as $row) {
                $note->items()->create($row);
            }
            $note = $this->returns->post($note, 'approved');

            AuditLogger::record(['module_name' => 'Sales Return', 'record_id' => $note->id, 'action_type' => 'Create', 'business_id' => $note->business_id,
                'summary' => "Credit note {$note->credit_note_number} (amount only) against {$sale->invoice_number}"]);

            return $note;
        });
    }

    public function createDebitNote(array $data): SalesDebitNote
    {
        return DB::transaction(function () use ($data) {
            $sale = $this->sale((int) $data['sales_voucher_id'], true);
            $items = $this->lines($sale, $data['lines']);
            $taxFree = $sale->invoice_type === 'bill_of_supply' || in_array($sale->tax_type, ['exempt', 'nil_rated'], true);
            $interstate = $sale->tax_type === 'interstate';

            $rows = [];
            foreach ($data['lines'] as $line) {
                $item = $items[(int) $line['sales_item_id']];
                $amount = round((float) $line['amount'], 2);
                $gst = $taxFree ? 0.0 : (float) $item->gst_rate;
                $cess = $taxFree ? 0.0 : (float) $item->cess_rate;
                $row = [
                    'sales_item_id' => $item->id, 'product_id' => $item->product_id, 'hsn_code' => $item->hsn_code_snapshot,
                    'description' => mb_substr(trim((string) ($line['description'] ?? '')) ?: $item->product_name_snapshot, 0, 255),
                    'taxable_amount' => $amount, 'gst_rate' => $gst,
                    'cgst_rate' => $interstate ? 0 : $gst / 2, 'sgst_rate' => $interstate ? 0 : $gst / 2, 'igst_rate' => $interstate ? $gst : 0,
                    'cess_rate' => $cess,
                ];
                $row['igst_amount'] = $interstate ? round($amount * $gst / 100, 2) : 0;
                $row['cgst_amount'] = $interstate ? 0 : round($amount * $gst / 200, 2);
                $row['sgst_amount'] = $row['cgst_amount'];
                $row['cess_amount'] = round($amount * $cess / 100, 2);
                $row['line_total'] = round($amount + $row['cgst_amount'] + $row['sgst_amount'] + $row['igst_amount'] + $row['cess_amount'], 2);
                $rows[] = $row;
            }
            $totals = $this->totals($rows);

            $note = SalesDebitNote::query()->create(array_merge([
                'business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'customer_id' => $sale->customer_id,
                'sales_voucher_id' => $sale->id, 'debit_note_number' => $this->numbers->nextDebitNote($sale->business_id),
                'note_date' => $data['note_date'], 'tax_type' => $sale->tax_type, 'place_of_supply_state_id' => $sale->place_of_supply_state_id,
                'status' => 'approved', 'reason' => $data['reason'], 'remarks' => $data['remarks'] ?? null, 'created_by' => Auth::id(),
            ], array_diff_key($totals, ['subtotal' => 1])));
            foreach ($rows as $row) {
                $note->items()->create($row);
            }
            if (Schema::hasTable('journal_vouchers')) {
                app(AccountingPostingService::class)->postSalesDebitNote($note->fresh());
            }

            AuditLogger::record(['module_name' => 'Sales Debit Note', 'record_id' => $note->id, 'action_type' => 'Create', 'business_id' => $note->business_id,
                'summary' => "Debit note {$note->debit_note_number} against {$sale->invoice_number}"]);

            return $note->fresh(['items', 'sale', 'customer']);
        });
    }

    public function reverseDebitNote(SalesDebitNote $note, string $remarks): SalesDebitNote
    {
        return DB::transaction(function () use ($note, $remarks) {
            $note = SalesDebitNote::query()->where('business_id', AppController::businessId())->whereKey($note->id)->lockForUpdate()->firstOrFail();
            if ($note->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'This debit note is already reversed.']);
            }
            if (Schema::hasTable('journal_vouchers')) {
                app(AccountingPostingService::class)->reverseSourceJournals(SalesDebitNote::class, $note->id, $remarks);
            }
            $note->update(['status' => 'reversed', 'reversed_by' => Auth::id(), 'reversed_at' => now(),
                'remarks' => trim(($note->remarks ? $note->remarks . ' | ' : '') . 'Reversed: ' . $remarks)]);
            AuditLogger::record(['module_name' => 'Sales Debit Note', 'record_id' => $note->id, 'action_type' => 'Reverse', 'business_id' => $note->business_id,
                'summary' => "Debit note {$note->debit_note_number} reversed"]);

            return $note->fresh(['items', 'sale', 'customer']);
        });
    }

    /** Amount-only credit notes and all debit notes, newest first. */
    public function list(array $filters = []): array
    {
        $businessId = AppController::businessId();
        $search = trim((string) ($filters['search'] ?? ''));
        $type = $filters['type'] ?? '';
        $like = '%' . $search . '%';
        $rows = collect();

        if ($type !== 'debit') {
            $credits = SalesReturnVoucher::query()->with(['sale', 'customer'])->where('business_id', $businessId)
                ->where('return_type', self::VALUE_CREDIT)->whereNotIn('status', ['draft', 'cancelled'])
                ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('credit_note_number', 'like', $like)
                    ->orWhereHas('sale', fn (Builder $s) => $s->where('invoice_number', 'like', $like)->orWhere('customer_name_snapshot', 'like', $like))))
                ->latest('id')->limit(100)->get();
            $rows = $rows->merge($credits->map(fn (SalesReturnVoucher $note) => $this->presentCredit($note)));
        }
        if ($type !== 'credit') {
            $debits = SalesDebitNote::query()->with(['sale', 'customer'])->where('business_id', $businessId)
                ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('debit_note_number', 'like', $like)
                    ->orWhereHas('sale', fn (Builder $s) => $s->where('invoice_number', 'like', $like)->orWhere('customer_name_snapshot', 'like', $like))))
                ->latest('id')->limit(100)->get();
            $rows = $rows->merge($debits->map(fn (SalesDebitNote $note) => $this->presentDebit($note)));
        }

        return $rows->sortByDesc(fn ($row) => $row['note_date'] . sprintf('%012d', $row['id']))->values()->all();
    }

    public function presentCredit(SalesReturnVoucher $note): array
    {
        return [
            'type' => 'credit', 'id' => $note->id, 'number' => $note->credit_note_number,
            'note_date' => optional($note->return_date)->format('Y-m-d'), 'invoice_number' => optional($note->sale)->invoice_number,
            'customer' => optional($note->customer)->customer_name ?: optional($note->sale)->customer_name_snapshot,
            'taxable_amount' => (float) $note->taxable_amount, 'tax_amount' => round((float) $note->cgst_amount + (float) $note->sgst_amount + (float) $note->igst_amount + (float) $note->cess_amount, 2),
            'grand_total' => (float) $note->grand_total, 'status' => $note->status, 'reason' => $note->reason,
        ];
    }

    public function presentDebit(SalesDebitNote $note): array
    {
        return [
            'type' => 'debit', 'id' => $note->id, 'number' => $note->debit_note_number,
            'note_date' => optional($note->note_date)->format('Y-m-d'), 'invoice_number' => optional($note->sale)->invoice_number,
            'customer' => optional($note->customer)->customer_name ?: optional($note->sale)->customer_name_snapshot,
            'taxable_amount' => (float) $note->taxable_amount, 'tax_amount' => round((float) $note->cgst_amount + (float) $note->sgst_amount + (float) $note->igst_amount + (float) $note->cess_amount, 2),
            'grand_total' => (float) $note->grand_total, 'status' => $note->status, 'reason' => $note->reason,
        ];
    }

    /** Taxable value already credited per invoice line, by every credit note that is not cancelled or reversed. */
    public static function creditedByLine(array $salesItemIds, ?int $exceptReturnId = null): array
    {
        if (! $salesItemIds) {
            return [];
        }
        $query = DB::table('sales_return_items as i')->join('sales_return_vouchers as r', 'r.id', '=', 'i.sales_return_voucher_id')
            ->whereIn('i.sales_item_id', $salesItemIds)->whereNotIn('r.status', ['cancelled', 'reversed'])
            ->when($exceptReturnId, fn ($q) => $q->where('r.id', '!=', $exceptReturnId));

        return $query->groupBy('i.sales_item_id')->selectRaw('i.sales_item_id, SUM(i.taxable_amount) as total')
            ->pluck('total', 'sales_item_id')->map(fn ($v) => (float) $v)->all();
    }

    public static function debitedByLine(array $salesItemIds): array
    {
        if (! $salesItemIds || ! Schema::hasTable('sales_debit_note_items')) {
            return [];
        }

        return DB::table('sales_debit_note_items as i')->join('sales_debit_notes as n', 'n.id', '=', 'i.sales_debit_note_id')
            ->whereIn('i.sales_item_id', $salesItemIds)->where('n.status', 'approved')
            ->groupBy('i.sales_item_id')->selectRaw('i.sales_item_id, SUM(i.taxable_amount) as total')
            ->pluck('total', 'sales_item_id')->map(fn ($v) => (float) $v)->all();
    }

    private function sale(int $id, bool $lock = false): SalesVoucher
    {
        $query = SalesVoucher::query()->where('business_id', AppController::businessId())->whereKey($id);
        $sale = ($lock ? $query->lockForUpdate() : $query)->with('items')->first();
        if (! $sale || ! in_array($sale->status, ['approved', 'confirmed'], true)) {
            throw ValidationException::withMessages(['sales_voucher_id' => 'Choose a posted invoice.']);
        }

        return $sale;
    }

    /** The invoice lines the note names, keyed by id; every line must belong to the invoice and appear once. */
    private function lines(SalesVoucher $sale, array $lines): array
    {
        $items = $sale->items->toBase()->keyBy('id');
        $seen = [];
        foreach ($lines as $index => $line) {
            $id = (int) ($line['sales_item_id'] ?? 0);
            if (! $items->has($id)) {
                throw ValidationException::withMessages(["lines.$index.sales_item_id" => 'This line is not on the chosen invoice.']);
            }
            if (isset($seen[$id])) {
                throw ValidationException::withMessages(["lines.$index.sales_item_id" => 'Each invoice line can be used once on a note.']);
            }
            $seen[$id] = true;
        }

        return $items->only(array_keys($seen))->all();
    }

    private function totals(array $rows): array
    {
        $sum = fn (string $key) => round(array_sum(array_column($rows, $key)), 2);
        $exact = round($sum('taxable_amount') + $sum('cgst_amount') + $sum('sgst_amount') + $sum('igst_amount') + $sum('cess_amount'), 2);
        $grand = round($exact);
        if ($grand <= 0) {
            throw ValidationException::withMessages(['lines' => 'Enter an amount on at least one line.']);
        }

        return [
            'subtotal' => $sum('taxable_amount'), 'taxable_amount' => $sum('taxable_amount'), 'cgst_amount' => $sum('cgst_amount'), 'sgst_amount' => $sum('sgst_amount'),
            'igst_amount' => $sum('igst_amount'), 'cess_amount' => $sum('cess_amount'), 'round_off' => round($grand - $exact, 2), 'grand_total' => $grand,
        ];
    }

    private function invoiceSummary(SalesVoucher $sale): array
    {
        return [
            'id' => $sale->id, 'invoice_number' => $sale->invoice_number, 'invoice_date' => optional($sale->invoice_date)->format('Y-m-d'),
            'customer_id' => $sale->customer_id, 'customer' => $sale->customer_name_snapshot ?: optional($sale->customer)->customer_name,
            'customer_gstin' => $sale->customer_gstin_snapshot, 'invoice_type' => $sale->invoice_type, 'tax_type' => $sale->tax_type,
            'grand_total' => (float) $sale->grand_total, 'balance_amount' => (float) $sale->balance_amount,
        ];
    }
}
