<?php

namespace App\Services;

use App\Http\Controllers\AppController;
use App\Models\Account;
use App\Models\BusinessAccountSetting;
use App\Models\ExpenseVoucher;
use App\Models\JournalVoucher;
use App\Models\LedgerAllocation;
use App\Models\OtherIncomeVoucher;
use App\Models\PaymentVoucher;
use App\Models\PettyCashAdvance;
use App\Models\PurchaseReturnVoucher;
use App\Models\PurchaseVoucher;
use App\Models\ReceiptVoucher;
use App\Models\SalesReturnVoucher;
use App\Models\SalesVoucher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AccountingPostingService
{
    public function createJournalVoucher(array $data): JournalVoucher
    {
        return DB::transaction(function () use ($data) {
            $businessId = (int) ($data['business_id'] ?? AppController::businessId());
            $entries = $data['entries'] ?? [];
            $requestedStatus = $data['status'] ?? 'draft';
            $this->validatePeriod($businessId, $data['voucher_date']);
            $this->validateBalancedVoucher($entries);

            $voucher = JournalVoucher::query()->create([
                'business_id' => $businessId,
                'branch_id' => $data['branch_id'] ?? null,
                'voucher_number' => $data['voucher_number'] ?? $this->nextNumber($businessId, $data['voucher_type'] ?? 'journal'),
                'voucher_type' => $data['voucher_type'] ?? 'journal',
                'voucher_date' => $data['voucher_date'],
                'reference_type' => $data['reference_type'] ?? null,
                'reference_id' => $data['reference_id'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'narration' => $data['narration'] ?? null,
                'total_debit' => collect($entries)->sum(fn ($entry) => (float) ($entry['debit_amount'] ?? 0)),
                'total_credit' => collect($entries)->sum(fn ($entry) => (float) ($entry['credit_amount'] ?? 0)),
                'status' => in_array($requestedStatus, ['posted', 'approved'], true) ? 'draft' : $requestedStatus,
                'is_system_generated' => (bool) ($data['is_system_generated'] ?? false),
                'created_by' => Auth::id(),
            ]);

            foreach ($entries as $entry) {
                $this->entry($voucher, $entry);
            }

            if (in_array($requestedStatus, ['posted', 'approved'], true)) {
                $this->postJournalVoucher($voucher);
            }

            return $voucher->fresh(['entries.account']);
        });
    }

    public function postJournalVoucher(JournalVoucher $voucher): JournalVoucher
    {
        return DB::transaction(function () use ($voucher) {
            $this->assertBusiness($voucher->business_id);
            if (!in_array($voucher->status, ['draft', 'posted'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft or posted vouchers can be approved.']);
            }
            $this->validateBalancedVoucher($voucher->entries->toArray());

            if ($voucher->status === 'draft') {
                foreach ($voucher->entries as $entry) {
                    $this->applyBalance($entry->account_id, (float) $entry->debit_amount, (float) $entry->credit_amount);
                }
            }

            $voucher->update(['status' => 'approved', 'approved_by' => Auth::id(), 'approved_at' => now()]);

            return $voucher->fresh(['entries.account']);
        });
    }

    public function addDebitEntry(array &$entries, ?int $accountId, float $amount, array $extra = []): void
    {
        if ($amount > 0) $entries[] = array_merge($extra, ['account_id' => $accountId, 'debit_amount' => round($amount, 2), 'credit_amount' => 0]);
    }

    public function addCreditEntry(array &$entries, ?int $accountId, float $amount, array $extra = []): void
    {
        if ($amount > 0) $entries[] = array_merge($extra, ['account_id' => $accountId, 'debit_amount' => 0, 'credit_amount' => round($amount, 2)]);
    }

    public function validateBalancedVoucher(array $entries): void
    {
        $debit = $credit = 0.0;
        foreach ($entries as $index => $entry) {
            $d = (float) ($entry['debit_amount'] ?? 0);
            $c = (float) ($entry['credit_amount'] ?? 0);
            if (($d > 0 && $c > 0) || ($d <= 0 && $c <= 0)) {
                throw ValidationException::withMessages(["entries.$index" => 'Enter either debit or credit amount.']);
            }
            $debit += $d; $credit += $c;
        }
        if (round($debit, 2) !== round($credit, 2)) {
            throw ValidationException::withMessages(['entries' => 'Total debit must equal total credit.']);
        }
    }

    public function reverseJournalVoucher(JournalVoucher $voucher, ?string $remarks = null): JournalVoucher
    {
        return DB::transaction(function () use ($voucher, $remarks) {
            $this->assertBusiness($voucher->business_id);
            $voucher = JournalVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($voucher->voucher_type === 'reversal' || $voucher->reversal_of_id) {
                throw ValidationException::withMessages(['status' => 'Reverse the source transaction only; reversal journals cannot be reversed.']);
            }
            if (!in_array($voucher->status, ['approved', 'posted'], true) || $voucher->reversed_by_id) {
                throw ValidationException::withMessages(['status' => 'Voucher cannot be reversed.']);
            }
            $entries = [];
            foreach ($voucher->entries as $entry) {
                $entries[] = [
                    'account_id' => $entry->account_id,
                    'customer_id' => $entry->customer_id,
                    'supplier_id' => $entry->supplier_id,
                    'employee_id' => $entry->employee_id ?? null,
                    'payroll_run_id' => $entry->payroll_run_id ?? null,
                    'employee_payroll_id' => $entry->employee_payroll_id ?? null,
                    'debit_amount' => (float) $entry->credit_amount,
                    'credit_amount' => (float) $entry->debit_amount,
                    'narration' => $remarks ?: 'Reversal of ' . $voucher->voucher_number,
                ];
            }
            $reversal = $this->createJournalVoucher([
                'business_id' => $voucher->business_id,
                'branch_id' => $voucher->branch_id,
                'voucher_type' => 'reversal',
                'voucher_date' => now()->toDateString(),
                'reference_type' => JournalVoucher::class,
                'reference_id' => $voucher->id,
                'reference_number' => $voucher->voucher_number,
                'narration' => $remarks ?: 'Voucher reversal',
                'status' => 'approved',
                'is_system_generated' => true,
                'entries' => $entries,
            ]);
            $voucher->update(['status' => 'reversed', 'reversed_by_id' => $reversal->id]);
            $this->reopenReversedSettlement($voucher);

            return $reversal->fresh();
        });
    }

    /** Reverses the active system journal(s) posted for a source document (sale, purchase...). Returns how many were reversed. */
    public function reverseSourceJournals(string $type, int $id, ?string $remarks = null): int
    {
        $journals = JournalVoucher::query()->where('business_id', AppController::businessId())
            ->where('reference_type', $type)->where('reference_id', $id)
            ->whereIn('status', ['posted', 'approved'])->whereNull('reversed_by_id')->whereNull('reversal_of_id')
            ->where('voucher_type', '!=', 'reversal')->get();
        foreach ($journals as $journal) $this->reverseJournalVoucher($journal, $remarks);
        return $journals->count();
    }

    /** Also reconciles previously reversed settlements, without creating another journal. */
    public function reopenReversedSettlement(JournalVoucher $voucher): void
    {
        DB::transaction(function () use ($voucher) {
            $this->assertBusiness($voucher->business_id);
            $voucher = JournalVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if (!in_array($voucher->reference_type, [ReceiptVoucher::class, PaymentVoucher::class], true)) return;
            if ($voucher->status !== 'reversed' || !$voucher->reversed_by_id) throw ValidationException::withMessages(['status' => 'A posted reversal is required.']);
            $reversal = JournalVoucher::query()->where('business_id', $voucher->business_id)->whereKey($voucher->reversed_by_id)->where('reference_id', $voucher->id)->where('reference_type', JournalVoucher::class)->whereIn('status', ['approved', 'posted'])->firstOrFail();
            $source = $voucher->reference_type::query()->where('business_id', $voucher->business_id)->whereKey($voucher->reference_id)->where('journal_voucher_id', $voucher->id)->lockForUpdate()->firstOrFail();
            $isReceipt = $source instanceof ReceiptVoucher;
            $documentClass = $isReceipt ? SalesVoucher::class : PurchaseVoucher::class;
            $partyColumn = $isReceipt ? 'customer_id' : 'supplier_id';
            $originals = LedgerAllocation::query()->where('business_id', $voucher->business_id)->whereIn('journal_entry_id', $voucher->entries()->select('id'))->orderBy('reference_id')->get();
            $entry = $reversal->entries()->where($partyColumn, $source->$partyColumn)->firstOrFail();
            foreach ($originals as $allocation) {
                if ($allocation->reference_type !== $documentClass) throw ValidationException::withMessages(['allocations' => 'Unexpected settlement reference type.']);
                $document = $documentClass::query()->where('business_id', $voucher->business_id)->where($partyColumn, $source->$partyColumn)->whereKey($allocation->reference_id)->lockForUpdate()->firstOrFail();
                $type = 'reversal_'.$allocation->id;
                if (LedgerAllocation::query()->where('journal_entry_id', $entry->id)->where('allocation_type', $type)->exists()) continue;
                $amount = (float) $allocation->allocated_amount;
                if ($amount <= 0) throw ValidationException::withMessages(['allocations' => 'Invalid original settlement allocation.']);
                LedgerAllocation::query()->create([
                    'business_id' => $voucher->business_id, 'journal_entry_id' => $entry->id,
                    'allocation_type' => $type, 'reference_type' => $documentClass, 'reference_id' => $document->id,
                    'original_amount' => $allocation->original_amount, 'allocated_amount' => -$amount,
                    'discount_amount' => -(float) $allocation->discount_amount, 'write_off_amount' => -(float) $allocation->write_off_amount,
                    'allocation_date' => $reversal->voucher_date, 'created_by' => Auth::id(),
                ]);
                $paid = max(0, round((float) $document->paid_amount - $amount, 2));
                $creditNote = $isReceipt ? SalesReturnVoucher::invoiceAdjustmentTotal($voucher->business_id, $document->id) : 0.0;
                $balance = max(0, round((float) $document->grand_total - $paid - $creditNote, 2));
                $document->update(['paid_amount' => $paid, 'balance_amount' => $balance, 'payment_status' => $balance <= 0 && $creditNote > 0 ? 'paid' : ($paid <= 0 ? 'unpaid' : ($balance > 0 ? 'partial' : 'paid'))]);
            }
            $source->update(['status' => 'reversed']);
            $reversal->update(['reversal_of_id' => $voucher->id]);
        });
    }

    public function postSalesVoucher(SalesVoucher $sale): ?JournalVoucher
    {
        return DB::transaction(function () use ($sale) {
            if ($this->alreadyPosted(SalesVoucher::class, $sale->id)) return null;
            $s = $this->settings($sale->business_id);
            $entries = [];
            // Cash sale: all received in cash. Credit sale: any amount received at billing time (part payment) debits cash, the rest stays receivable.
            $grand = (float) $sale->grand_total;
            $receivedNow = $sale->sale_type === 'cash' ? $grand : min(max(0.0, (float) $sale->paid_amount), $grand);
            $this->addDebitEntry($entries, $s->cash_account_id, $receivedNow, ['customer_id' => $sale->customer_id]);
            $this->addDebitEntry($entries, $s->accounts_receivable_id, round($grand - $receivedNow, 2), ['customer_id' => $sale->customer_id]);
            $this->addCreditEntry($entries, $s->sales_account_id, (float) $sale->taxable_amount);
            $this->addCreditEntry($entries, $s->output_cgst_account_id, (float) $sale->cgst_amount);
            $this->addCreditEntry($entries, $s->output_sgst_account_id, (float) $sale->sgst_amount);
            $this->addCreditEntry($entries, $s->output_igst_account_id, (float) $sale->igst_amount);
            $this->addCreditEntry($entries, $s->output_cess_account_id, (float) $sale->cess_amount);
            $this->addCreditEntry($entries, $s->shipping_income_account_id, (float) $sale->shipping_amount);
            $this->round($entries, $s->round_off_account_id, (float) $sale->round_off);
            return $this->sourceVoucher('sales', $sale, $sale->invoice_date, $sale->invoice_number, $entries);
        });
    }

    public function prepareOfflineSalesPosting(int $businessId): void
    {
        if (! Schema::hasTable('journal_vouchers') || BusinessAccountSetting::query()->where('business_id', $businessId)->exists()) {
            return;
        }

        // The defaults seeders can lock the company. Initialize them before
        // an offline sale holds product locks or writes inventory.
        DB::transaction(function () use ($businessId) {
            DB::table('companies')->where('id', $businessId)->lockForUpdate()->first();
            if (! BusinessAccountSetting::query()->where('business_id', $businessId)->lockForUpdate()->first()) {
                $this->createDefaultSettings($businessId);
            }
        }, 3);
    }

    public function postPurchaseVoucher(PurchaseVoucher $purchase): ?JournalVoucher
    {
        return DB::transaction(function () use ($purchase) {
            if ($this->alreadyPosted(PurchaseVoucher::class, $purchase->id)) return null;
            $s = $this->settings($purchase->business_id);
            $entries = [];
            // Transport / freight goes to its own expense ledger; goods go to the Purchases account.
            $freight = min((float) $purchase->other_charges, (float) $purchase->taxable_amount);
            $this->addDebitEntry($entries, $s->purchase_account_id, round((float) $purchase->taxable_amount - $freight, 2));
            $this->addDebitEntry($entries, $this->freightAccountId($purchase->business_id, $s), $freight);
            $this->addDebitEntry($entries, $s->input_cgst_account_id, (float) $purchase->cgst_amount);
            $this->addDebitEntry($entries, $s->input_sgst_account_id, (float) $purchase->sgst_amount);
            $this->addDebitEntry($entries, $s->input_igst_account_id, (float) $purchase->igst_amount);
            $this->addDebitEntry($entries, $s->input_cess_account_id, (float) $purchase->cess_amount);
            $this->roundForDebitSide($entries, $s->round_off_account_id, (float) $purchase->round_off);
            // Amount settled at entry time (cash purchase, or "paid"/"partly paid" credit purchase) credits cash; the rest stays payable.
            $grand = (float) $purchase->grand_total;
            $paidNow = $purchase->purchase_type === 'cash' ? $grand : min(max(0.0, (float) $purchase->paid_amount), $grand);
            $this->addCreditEntry($entries, $s->cash_account_id, $paidNow, ['supplier_id' => $purchase->supplier_id]);
            $this->addCreditEntry($entries, $s->accounts_payable_id, round($grand - $paidNow, 2), ['supplier_id' => $purchase->supplier_id]);
            return $this->sourceVoucher('purchase', $purchase, $purchase->purchase_date, $purchase->voucher_number, $entries);
        });
    }

    /** Ledger for purchase transport charges: an expense ledger named "Freight…", else Shipping Expense, else Purchases. */
    private function freightAccountId(int $businessId, BusinessAccountSetting $s): ?int
    {
        $id = Account::query()->where('business_id', $businessId)->where('account_type', 'expense')->where('status', 'active')
            ->where('account_name', 'like', 'freight%')->orderBy('id')->value('id');

        return $id ? (int) $id : ($s->shipping_expense_account_id ?: $s->purchase_account_id);
    }

    public function postSalesReturn(SalesReturnVoucher $return): ?JournalVoucher
    {
        return DB::transaction(function () use ($return) {
            if ($this->alreadyPosted(SalesReturnVoucher::class, $return->id)) return null;
            $s = $this->settings($return->business_id);
            $entries = [];
            $this->addDebitEntry($entries, $s->sales_return_account_id, (float) $return->taxable_amount);
            $this->addDebitEntry($entries, $s->output_cgst_account_id, (float) $return->cgst_amount);
            $this->addDebitEntry($entries, $s->output_sgst_account_id, (float) $return->sgst_amount);
            $this->addDebitEntry($entries, $s->output_igst_account_id, (float) $return->igst_amount);
            $this->addDebitEntry($entries, $s->output_cess_account_id, (float) $return->cess_amount);
            $this->roundForDebitSide($entries, $s->round_off_account_id, (float) $return->round_off);
            $refund = min((float) $return->refund_amount, (float) $return->grand_total);
            $creditBalance = round((float) $return->grand_total - $refund, 2);
            $this->addCreditEntry($entries, $s->cash_account_id, $refund, ['customer_id' => $return->customer_id]);
            $this->addCreditEntry($entries, $s->accounts_receivable_id, $creditBalance, ['customer_id' => $return->customer_id]);
            return $this->sourceVoucher('sales_return', $return, $return->return_date, $return->credit_note_number, $entries);
        });
    }

    /** A debit note on a customer: they owe more; it is income with output GST, like the sale it adds to. */
    public function postSalesDebitNote(\App\Models\SalesDebitNote $note): ?JournalVoucher
    {
        return DB::transaction(function () use ($note) {
            if ($this->alreadyPosted(\App\Models\SalesDebitNote::class, $note->id)) return null;
            $s = $this->settings($note->business_id);
            $entries = [];
            $this->addDebitEntry($entries, $s->accounts_receivable_id, (float) $note->grand_total, ['customer_id' => $note->customer_id]);
            $this->addCreditEntry($entries, $s->sales_account_id, (float) $note->taxable_amount);
            $this->addCreditEntry($entries, $s->output_cgst_account_id, (float) $note->cgst_amount);
            $this->addCreditEntry($entries, $s->output_sgst_account_id, (float) $note->sgst_amount);
            $this->addCreditEntry($entries, $s->output_igst_account_id, (float) $note->igst_amount);
            $this->addCreditEntry($entries, $s->output_cess_account_id, (float) $note->cess_amount);
            $this->round($entries, $s->round_off_account_id, (float) $note->round_off);
            return $this->sourceVoucher('sales_debit_note', $note, $note->note_date, $note->debit_note_number, $entries);
        });
    }

    public function postPurchaseReturn(PurchaseReturnVoucher $return): ?JournalVoucher
    {
        return DB::transaction(function () use ($return) {
            if ($this->alreadyPosted(PurchaseReturnVoucher::class, $return->id)) return null;
            $s = $this->settings($return->business_id);
            $entries = [];
            $this->addDebitEntry($entries, $s->accounts_payable_id, (float) $return->grand_total, ['supplier_id' => $return->supplier_id]);
            $this->addCreditEntry($entries, $s->purchase_return_account_id, (float) $return->taxable_amount);
            $this->addCreditEntry($entries, $s->input_cgst_account_id, (float) $return->cgst_amount);
            $this->addCreditEntry($entries, $s->input_sgst_account_id, (float) $return->sgst_amount);
            $this->addCreditEntry($entries, $s->input_igst_account_id, (float) $return->igst_amount);
            $this->addCreditEntry($entries, $s->input_cess_account_id, (float) $return->cess_amount);
            $this->round($entries, $s->round_off_account_id, (float) $return->round_off);
            return $this->sourceVoucher('purchase_return', $return, $return->return_date, $return->voucher_number, $entries);
        });
    }

    public function postCustomerReceipt(ReceiptVoucher $receipt, array $allocations = []): JournalVoucher
    {
        return DB::transaction(function () use ($receipt, $allocations) {
            $s = $this->settings($receipt->business_id);
            $entries = [];
            $this->addDebitEntry($entries, $receipt->cash_bank_account_id, (float) $receipt->amount);
            if ((float) $receipt->discount_allowed > 0) {
                $this->addDebitEntry($entries, $s->discount_allowed_account_id, (float) $receipt->discount_allowed);
            }
            $this->addCreditEntry($entries, $s->accounts_receivable_id, (float) $receipt->amount + (float) $receipt->discount_allowed + (float) $receipt->write_off_amount, ['customer_id' => $receipt->customer_id]);
            $journal = $this->sourceVoucher('receipt', $receipt, $receipt->receipt_date, $receipt->voucher_number, $entries);
            $receipt->update(['status' => 'approved', 'journal_voucher_id' => $journal->id, 'approved_by' => Auth::id(), 'approved_at' => now()]);
            $this->allocations($journal, $allocations, 'customer_receipt', $receipt->receipt_date);
            return $journal;
        });
    }

    public function postSupplierPayment(PaymentVoucher $payment, array $allocations = []): JournalVoucher
    {
        return DB::transaction(function () use ($payment, $allocations) {
            $s = $this->settings($payment->business_id);
            $entries = [];
            $this->addDebitEntry($entries, $s->accounts_payable_id, (float) $payment->amount + (float) $payment->discount_received + (float) $payment->write_off_amount, ['supplier_id' => $payment->supplier_id]);
            $this->addCreditEntry($entries, $payment->cash_bank_account_id, (float) $payment->amount);
            if ((float) $payment->discount_received > 0) {
                $this->addCreditEntry($entries, $s->discount_received_account_id, (float) $payment->discount_received);
            }
            $journal = $this->sourceVoucher('payment', $payment, $payment->payment_date, $payment->voucher_number, $entries);
            $payment->update(['status' => 'approved', 'journal_voucher_id' => $journal->id, 'approved_by' => Auth::id(), 'approved_at' => now()]);
            $this->allocations($journal, $allocations, 'supplier_payment', $payment->payment_date);
            return $journal;
        });
    }

    public function postContraVoucher(array $data): JournalVoucher
    {
        $from = Account::query()->where('business_id', AppController::businessId())->whereIn('account_type', ['cash', 'bank'])->findOrFail($data['from_account_id']);
        $to = Account::query()->where('business_id', AppController::businessId())->whereIn('account_type', ['cash', 'bank'])->findOrFail($data['to_account_id']);
        if ($from->id === $to->id) throw ValidationException::withMessages(['to_account_id' => 'From and To accounts cannot be same.']);
        $entries = [];
        $this->addDebitEntry($entries, $to->id, (float) $data['amount']);
        $this->addCreditEntry($entries, $from->id, (float) $data['amount']);
        return $this->createJournalVoucher(['voucher_type' => 'contra', 'voucher_date' => $data['voucher_date'], 'reference_number' => $data['reference_number'] ?? null, 'narration' => $data['remarks'] ?? null, 'status' => 'approved', 'entries' => $entries]);
    }

    public function postExpenseVoucher(ExpenseVoucher $expense): ?JournalVoucher
    {
        return DB::transaction(function () use ($expense) {
            if ($this->alreadyPosted(ExpenseVoucher::class, $expense->id)) return null;
            $s = $this->settings($expense->business_id);
            $entries = [];
            foreach ($expense->items as $item) {
                $this->addDebitEntry($entries, $item->expense_account_id, (float) $item->taxable_amount + max(0, (float) $item->line_total - (float) $item->taxable_amount - (float) $item->cgst_amount - (float) $item->sgst_amount - (float) $item->igst_amount - (float) $item->cess_amount), ['supplier_id' => $expense->supplier_id]);
            }
            $this->addDebitEntry($entries, $s->input_cgst_account_id, (float) $expense->cgst_amount);
            $this->addDebitEntry($entries, $s->input_sgst_account_id, (float) $expense->sgst_amount);
            $this->addDebitEntry($entries, $s->input_igst_account_id, (float) $expense->igst_amount);
            $this->addDebitEntry($entries, $s->input_cess_account_id, (float) $expense->cess_amount);
            $this->addCreditEntry($entries, $expense->paid_from_account_id ?: $s->accounts_payable_id, (float) $expense->net_paid_amount, ['supplier_id' => $expense->supplier_id]);
            $payableAccount = $expense->payment_mode === 'employee_reimbursement' ? ($s->employee_reimbursement_payable_account_id ?: $s->accounts_payable_id) : $s->accounts_payable_id;
            $this->addCreditEntry($entries, $payableAccount, round((float) $expense->total_amount - (float) $expense->net_paid_amount - (float) $expense->tds_amount, 2), ['supplier_id' => $expense->supplier_id]);
            $this->addCreditEntry($entries, $s->tds_payable_account_id ?: $s->accounts_payable_id, (float) $expense->tds_amount, ['supplier_id' => $expense->supplier_id, 'narration' => 'TDS payable']);
            return $this->sourceVoucher('expense', $expense, $expense->expense_date, $expense->voucher_number, $entries);
        });
    }

    public function postOtherIncomeVoucher(OtherIncomeVoucher $income): ?JournalVoucher
    {
        return DB::transaction(function () use ($income) {
            if ($this->alreadyPosted(OtherIncomeVoucher::class, $income->id)) return null;
            $s = $this->settings($income->business_id);
            $entries = [];
            $this->addDebitEntry($entries, $income->received_into_account_id, (float) $income->total_amount, ['customer_id' => $income->customer_id]);
            $this->addCreditEntry($entries, $income->income_account_id, (float) $income->taxable_amount + (float) $income->non_taxable_amount);
            $this->addCreditEntry($entries, $s->output_cgst_account_id, (float) $income->cgst_amount);
            $this->addCreditEntry($entries, $s->output_sgst_account_id, (float) $income->sgst_amount);
            $this->addCreditEntry($entries, $s->output_igst_account_id, (float) $income->igst_amount);
            $this->addCreditEntry($entries, $s->output_cess_account_id, (float) $income->cess_amount);
            return $this->sourceVoucher('other_income', $income, $income->income_date, $income->voucher_number, $entries);
        });
    }

    public function postPettyCashAdvance(PettyCashAdvance $advance): ?JournalVoucher
    {
        return DB::transaction(function () use ($advance) {
            if ($this->alreadyPosted(PettyCashAdvance::class, $advance->id)) return null;
            $s = $this->settings($advance->business_id);
            $entries = [];
            $advanceAccountId = $s->fresh()->petty_cash_advance_account_id ?: $s->supplier_advance_account_id;
            $advanceAccount = $advanceAccountId ? Account::query()->where('business_id', $advance->business_id)->where('status', 'active')->find($advanceAccountId) : null;
            if (!$advanceAccount) {
                throw ValidationException::withMessages(['status' => 'Cannot issue this advance: configure an active Petty Cash Advance account in Accounting settings, then try again.']);
            }
            $this->addDebitEntry($entries, $advanceAccount->id, (float) $advance->amount, ['narration' => 'Employee petty cash advance']);
            $this->addCreditEntry($entries, $advance->cash_account_id, (float) $advance->amount);
            return $this->sourceVoucher('petty_cash', $advance, $advance->advance_date, $advance->voucher_number, $entries);
        });
    }

    public function getAccountBalance(int $accountId): float
    {
        $account = Account::query()->where('business_id', AppController::businessId())->findOrFail($accountId);
        return (float) $account->current_balance;
    }

    public function getCustomerOutstanding(?int $customerId = null)
    {
        return $this->partyOutstanding('customer', $customerId);
    }

    public function getSupplierOutstanding(?int $supplierId = null)
    {
        return $this->partyOutstanding('supplier', $supplierId);
    }

    private function sourceVoucher(string $type, $source, $date, string $number, array $entries): JournalVoucher
    {
        return $this->createJournalVoucher([
            'business_id' => $source->business_id, 'branch_id' => $source->branch_id ?? null, 'voucher_type' => $type,
            'voucher_date' => optional($date)->format('Y-m-d') ?: $date, 'reference_type' => get_class($source), 'reference_id' => $source->id,
            'reference_number' => $number, 'narration' => ucfirst(str_replace('_', ' ', $type)) . ' posting', 'status' => 'approved',
            'is_system_generated' => true, 'entries' => $entries,
        ]);
    }

    private function entry(JournalVoucher $voucher, array $entry)
    {
        $account = Account::query()->where('business_id', $voucher->business_id)->findOrFail($entry['account_id']);
        return $voucher->entries()->create([
            'business_id' => $voucher->business_id, 'branch_id' => $voucher->branch_id, 'account_id' => $account->id,
            'customer_id' => $entry['customer_id'] ?? null, 'supplier_id' => $entry['supplier_id'] ?? null, 'fixed_asset_id' => $entry['fixed_asset_id'] ?? null,
            'employee_id' => $entry['employee_id'] ?? null, 'payroll_run_id' => $entry['payroll_run_id'] ?? null, 'employee_payroll_id' => $entry['employee_payroll_id'] ?? null,
            'debit_amount' => $entry['debit_amount'] ?? 0, 'credit_amount' => $entry['credit_amount'] ?? 0,
            'due_date' => $entry['due_date'] ?? null, 'reference_type' => $voucher->reference_type, 'reference_id' => $voucher->reference_id,
            'narration' => $entry['narration'] ?? $voucher->narration,
        ]);
    }

    private function applyBalance(int $accountId, float $debit, float $credit): void
    {
        $account = Account::query()->lockForUpdate()->findOrFail($accountId);
        $nature = optional($account->group)->nature ?: (in_array($account->account_type, ['asset','expense','cash','bank','customer','inventory'], true) ? 'debit' : 'credit');
        $change = $nature === 'debit' ? $debit - $credit : $credit - $debit;
        $account->update(['current_balance' => round((float) $account->current_balance + $change, 2)]);
    }

    private function settings(int $businessId): BusinessAccountSetting
    {
        $settings = BusinessAccountSetting::query()->where('business_id', $businessId)->first();
        return $settings ?: $this->createDefaultSettings($businessId);
    }

    private function createDefaultSettings(int $businessId): BusinessAccountSetting
    {
        $account = function (string $code, string $name, string $type) use ($businessId): int {
            return (int) Account::query()->firstOrCreate(
                ['business_id' => $businessId, 'account_code' => $code],
                [
                    'account_name' => $name,
                    'name' => $name,
                    'account_type' => $type,
                    'opening_balance' => 0,
                    'opening_balance_type' => 'debit',
                    'current_balance' => 0,
                    'is_system' => true,
                    'status' => 'active',
                    'created_by' => Auth::id(),
                ]
            )->id;
        };

        return BusinessAccountSetting::query()->create([
            'business_id' => $businessId,
            'cash_account_id' => $account('CASH', 'Cash in Hand', 'cash'),
            'default_bank_account_id' => $account('BANK', 'Default Bank', 'bank'),
            'accounts_receivable_id' => $account('AR', 'Accounts Receivable', 'asset'),
            'accounts_payable_id' => $account('AP', 'Accounts Payable', 'liability'),
            'sales_account_id' => $account('SALES', 'Sales', 'income'),
            'purchase_account_id' => $account('PURCHASE', 'Purchase', 'expense'),
            'sales_return_account_id' => $account('SALES-RET', 'Sales Return', 'expense'),
            'purchase_return_account_id' => $account('PUR-RET', 'Purchase Return', 'income'),
            'inventory_account_id' => $account('INV', 'Inventory', 'asset'),
            'cost_of_goods_sold_account_id' => $account('COGS', 'Cost of Goods Sold', 'expense'),
            'output_cgst_account_id' => $account('OUT-CGST', 'Output CGST', 'liability'),
            'output_sgst_account_id' => $account('OUT-SGST', 'Output SGST', 'liability'),
            'output_igst_account_id' => $account('OUT-IGST', 'Output IGST', 'liability'),
            'input_cgst_account_id' => $account('IN-CGST', 'Input CGST', 'asset'),
            'input_sgst_account_id' => $account('IN-SGST', 'Input SGST', 'asset'),
            'input_igst_account_id' => $account('IN-IGST', 'Input IGST', 'asset'),
            'output_cess_account_id' => $account('OUT-CESS', 'Output CESS', 'liability'),
            'input_cess_account_id' => $account('IN-CESS', 'Input CESS', 'asset'),
            'round_off_account_id' => $account('ROUND', 'Round Off', 'expense'),
            'shipping_income_account_id' => $account('SHIP-I', 'Shipping Income', 'income'),
            'shipping_expense_account_id' => $account('SHIP-E', 'Shipping Expense', 'expense'),
        ]);
    }

    private function alreadyPosted(string $type, int $id): bool
    {
        return JournalVoucher::query()->where('business_id', AppController::businessId())->where('reference_type', $type)->where('reference_id', $id)->whereIn('status', ['posted', 'approved'])->exists();
    }

    private function nextNumber(int $businessId, string $type): string
    {
        $prefix = strtoupper(substr($type, 0, 3)) . '-' . date('Y') . '-';
        $last = JournalVoucher::query()->where('business_id', $businessId)->where('voucher_number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('id')->value('voucher_number');
        return $prefix . str_pad((string) ($last ? ((int) substr($last, strlen($prefix)) + 1) : 1), 5, '0', STR_PAD_LEFT);
    }

    private function validatePeriod(int $businessId, string $date): void
    {
        $locked = DB::table('accounting_periods')->where('business_id', $businessId)->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->where('status', 'locked')->exists();
        if ($locked) throw ValidationException::withMessages(['voucher_date' => 'Accounting period is locked.']);
    }

    private function allocations(JournalVoucher $journal, array $allocations, string $type, string $date): void
    {
        $entry = $type === 'customer_receipt'
            ? $journal->entries()->whereNotNull('customer_id')->where('credit_amount', '>', 0)->firstOrFail()
            : $journal->entries()->first();
        foreach ($allocations as $allocation) {
            LedgerAllocation::query()->create([
                'business_id' => $journal->business_id, 'journal_entry_id' => $entry->id, 'allocation_type' => $type,
                'reference_type' => $allocation['reference_type'], 'reference_id' => $allocation['reference_id'],
                'original_amount' => $allocation['original_amount'] ?? $allocation['allocated_amount'],
                'allocated_amount' => $allocation['allocated_amount'], 'discount_amount' => $allocation['discount_amount'] ?? 0,
                'write_off_amount' => $allocation['write_off_amount'] ?? 0, 'allocation_date' => $date, 'created_by' => Auth::id(),
            ]);
        }
    }

    private function round(array &$entries, ?int $accountId, float $amount): void
    {
        if (!$accountId || $amount == 0) return;
        $amount > 0 ? $this->addCreditEntry($entries, $accountId, abs($amount)) : $this->addDebitEntry($entries, $accountId, abs($amount));
    }

    private function roundForDebitSide(array &$entries, ?int $accountId, float $amount): void
    {
        if (!$accountId || $amount == 0) return;
        $amount > 0 ? $this->addDebitEntry($entries, $accountId, abs($amount)) : $this->addCreditEntry($entries, $accountId, abs($amount));
    }

    private function partyOutstanding(string $party, ?int $id)
    {
        $businessId = AppController::businessId();
        $column = $party . '_id';
        return DB::table('journal_entries')->join('journal_vouchers', 'journal_vouchers.id', '=', 'journal_entries.journal_voucher_id')
            ->where('journal_entries.business_id', $businessId)->whereNotNull("journal_entries.$column")->when($id, fn ($q) => $q->where("journal_entries.$column", $id))
            ->whereIn('journal_vouchers.status', ['posted', 'approved'])
            ->selectRaw("journal_entries.$column as party_id, SUM(debit_amount) as debit, SUM(credit_amount) as credit")
            ->groupBy("journal_entries.$column")->get();
    }

    private function assertBusiness(int $businessId): void
    {
        abort_unless($businessId === AppController::businessId(), 404);
    }
}
