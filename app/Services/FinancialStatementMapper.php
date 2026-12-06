<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountGroup;
use Illuminate\Support\Facades\DB;

/**
 * Profit and Loss, Balance Sheet and the reports dashboard only read accounts whose GROUP has a
 * financial_statement_type and whose financial_statement_section is filled. The standard accounts a new
 * company gets (Sales, Purchase, Cash, taxes...) had neither, so a new user's first bill showed Rs 0 revenue.
 * This fills only what is empty and never changes something already set, so it is safe to run again and again.
 */
class FinancialStatementMapper
{
    public const BS = 'balance_sheet';
    public const PL = 'profit_and_loss';

    /** Tally group name => statement type (group level) */
    public const GROUP_TYPE = [
        'Sales Accounts' => self::PL, 'Purchase Accounts' => self::PL, 'Direct Expenses' => self::PL, 'Indirect Expenses' => self::PL,
        'Direct Incomes' => self::PL, 'Indirect Incomes' => self::PL,
    ];

    /** Maps the company's unmapped accounts. Returns how many accounts were filled. */
    public function ensure(int $businessId): int
    {
        $missing = Account::query()->where('business_id', $businessId)
            ->where(fn ($q) => $q->whereNull('financial_statement_section')->orWhere('financial_statement_section', ''))->exists();
        if (! $missing) {
            return 0;
        }

        return DB::transaction(function () use ($businessId) {
            foreach (AccountGroup::where('business_id', $businessId)->where(fn ($q) => $q->whereNull('financial_statement_type')->orWhere('financial_statement_type', ''))->get() as $g) {
                $g->update(['financial_statement_type' => self::GROUP_TYPE[$g->group_name] ?? self::BS]);
            }
            $sys = [];
            foreach ([[self::BS, 'debit'], [self::BS, 'credit'], [self::PL, 'debit'], [self::PL, 'credit']] as [$t, $n]) {
                $label = ($t === self::BS ? 'System Balance Sheet' : 'System Profit & Loss') . ' - ' . ucfirst($n);
                $sys["$t|$n"] = AccountGroup::firstOrCreate(['business_id' => $businessId, 'group_name' => $label], [
                    'group_code' => 'SYS-' . strtoupper(substr($t, 0, 2)) . '-' . strtoupper(substr($n, 0, 2)),
                    'group_type' => $t === self::BS ? ($n === 'debit' ? 'asset' : 'liability') : ($n === 'debit' ? 'expense' : 'income'),
                    'nature' => $n, 'normal_balance' => $n, 'financial_statement_type' => $t, 'is_system' => true, 'status' => 'active',
                ]);
            }
            $filled = 0;
            $accounts = Account::query()->where('business_id', $businessId)->with('group')
                ->where(fn ($q) => $q->whereNull('financial_statement_section')->orWhere('financial_statement_section', ''))->get();
            foreach ($accounts as $a) {
                [$type, $section] = $this->classify($a);
                $update = ['financial_statement_section' => $section];
                if (! $a->account_group_id) {
                    $nature = in_array($a->account_type, ['asset', 'expense', 'cash', 'bank', 'customer', 'inventory'], true) ? 'debit' : 'credit';
                    $update['account_group_id'] = $sys["$type|$nature"]->id;
                }
                Account::where('id', $a->id)->update($update);
                $filled++;
            }

            return $filled;
        });
    }

    /** [statement type, section] for an account. */
    public function classify(Account $a): array
    {
        $n = mb_strtolower($a->account_name);
        $code = (string) $a->account_code;
        $group = $a->group->group_name ?? '';
        $t = $a->account_type;

        return match (true) {
            $code === 'TLY-UNREC' => [self::BS, 'Current Assets'],
            $code === 'AR' => [self::BS, 'Accounts Receivable'],
            $code === 'AP' => [self::BS, 'Accounts Payable'],
            $code === 'INV' => [self::BS, 'Inventory'],
            $code === 'OPEN-EQ' => [self::BS, 'Retained Earnings'],
            $code === 'PETTY-ADV' => [self::BS, 'Loans and Advances'],
            str_starts_with($code, 'OUT-') => [self::BS, 'Tax Liabilities'],
            str_starts_with($code, 'IN-') => [self::BS, 'Current Assets'],
            in_array($n, ['output cgst', 'output sgst', 'output igst', 'output cess'], true) => [self::BS, 'Tax Liabilities'],
            in_array($n, ['input cgst', 'input sgst', 'input igst', 'input cess'], true) => [self::BS, 'Current Assets'],
            $t === 'cash' => [self::BS, 'Cash and Cash Equivalents'],
            $t === 'bank' => [self::BS, 'Bank Accounts'],
            $code === 'SALES' || $group === 'Sales Accounts' => [self::PL, 'Sales Revenue'],
            $code === 'SALES-RET' => [self::PL, 'Direct Expenses'],
            $code === 'PUR-RET' => [self::PL, 'Other Operating Revenue'],
            $code === 'SHIP-I' => [self::PL, 'Other Operating Revenue'],
            $code === 'PURCHASE' || $code === 'COGS' || $group === 'Purchase Accounts' => [self::PL, 'Cost of Goods Sold'],
            $group === 'Direct Expenses' => [self::PL, 'Direct Expenses'],
            $group === 'Capital Account' => [self::BS, 'Capital'],
            $group === 'Unsecured Loans' => [self::BS, 'Loans and Borrowings'],
            $group === 'Current Assets' => [self::BS, 'Current Assets'],
            $t === 'expense' => [self::PL, 'Indirect Expenses'],
            $t === 'income' => [self::PL, 'Other Income'],
            $t === 'equity' => [self::BS, 'Capital'],
            $t === 'liability' => [self::BS, 'Current Liabilities'],
            default => [self::BS, 'Current Assets'],
        };
    }
}
