<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\JournalVoucher;
use App\Models\SalesVoucher;
use App\Services\TallyDayBookParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives bills typed into BillIQ the number the same bill has in Tally. Run it before
 * billiq:import-tally-daybook, which skips any number that is already taken.
 */
class MatchTallyBillNumbers extends Command
{
    protected $signature = 'billiq:match-tally-numbers
        {--file= : Tally Day Book xlsx}
        {--gstin=05AWGPV0859A1ZM : Company is looked up by GSTIN}
        {--from= : First bill date (Y-m-d)}
        {--to= : Last bill date (Y-m-d)}
        {--pair= : Same bill whose amount differs, as "BillIQ no=Tally no", comma separated}
        {--others-from= : Move bills that are only in BillIQ to this serial number onwards}
        {--commit : Save the new numbers. Without it this only previews}';

    protected $description = 'Renumber BillIQ bills to match the same bills in a Tally Day Book (preview by default)';

    public function handle(): int
    {
        $from = $this->option('from');
        $to = $this->option('to');
        if (!$this->option('file') || !$from || !$to) {
            $this->error('--file, --from and --to are required.');
            return self::FAILURE;
        }
        $company = Company::whereRaw('UPPER(gstin)=?', [strtoupper($this->option('gstin'))])->firstOrFail();

        $tally = collect((new TallyDayBookParser())->parse($this->option('file')))
            ->filter(fn ($v) => strcasecmp($v['type'], 'Sales') === 0 && $v['date'] >= $from && $v['date'] <= $to && strcasecmp($v['party'], '(cancelled)') !== 0)
            ->values();
        $bills = SalesVoucher::with('customer')->where('business_id', $company->id)->whereNotIn('status', ['cancelled', 'reversed'])
            ->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to)->orderBy('invoice_date')->orderBy('id')->get();

        // Strictest rule first, so a repeated customer and amount pairs with the right day.
        $matches = [];
        $used = [];
        foreach (array_filter(explode(',', (string) $this->option('pair'))) as $pair) {
            [$old, $new] = array_pad(array_map('trim', explode('=', $pair, 2)), 2, '');
            $bill = $bills->firstWhere('invoice_number', $old);
            $i = $tally->search(fn ($v) => $v['number'] === $new);
            if (!$bill || $i === false || isset($used[$i])) {
                $this->error("Cannot pair {$pair}: check both numbers.");
                return self::FAILURE;
            }
            $matches[$bill->id] = $tally[$i] + ['by_amount_only' => false, 'paired' => true];
            $used[$i] = true;
        }
        foreach ([[0, true], [3, true], [0, false]] as [$days, $sameParty]) {
            foreach ($bills as $bill) {
                if (isset($matches[$bill->id])) continue;
                $found = $tally->filter(function ($v, $i) use ($bill, $days, $sameParty, $used) {
                    return !isset($used[$i])
                        && abs(max($v['debit'], $v['credit']) - (float) $bill->grand_total) <= 1
                        && abs($bill->invoice_date->diffInDays($v['date'], false)) <= $days
                        && (!$sameParty || $this->sameParty($v['party'], $bill));
                });
                // Without the customer's name, only an unambiguous pair is trusted.
                if ($found->isEmpty() || (!$sameParty && $found->count() > 1)) continue;
                $i = $found->keys()->first();
                $matches[$bill->id] = $found->first() + ['by_amount_only' => !$sameParty];
                $used[$i] = true;
            }
        }

        $rows = [];
        $changes = [];
        $next = (int) $this->option('others-from');
        $last = (int) $tally->map(fn ($v) => (int) (explode('/', $v['number'])[1] ?? 0))->max();
        if ($next && $next <= $last) {
            $this->error("--others-from must be more than {$last}, the last Tally number.");
            return self::FAILURE;
        }
        $others = [];
        foreach ($bills as $bill) {
            $v = $matches[$bill->id] ?? null;
            if ($v && $v['number'] !== $bill->invoice_number) $changes[$bill->id] = [$bill->invoice_number, $v['number']];
            if (!$v && $next && preg_match('~^([^/]+/)\d+(/.+)$~', $bill->invoice_number, $m)) {
                $others[$bill->id] = $m[1] . $next++ . $m[2];
                $changes[$bill->id] = [$bill->invoice_number, $others[$bill->id]];
            }
            $note = !$v ? (isset($others[$bill->id]) ? 'only in BillIQ' : 'check') : ($v['by_amount_only'] ? 'check name: ' . $v['party'] : '');
            if (!empty($v['paired'])) $note = 'paired, Tally amount ' . max($v['debit'], $v['credit']);
            $rows[] = [
                $bill->invoice_date->format('d-m'), $bill->customer?->customer_name ?? 'Cash', (float) $bill->grand_total, $bill->invoice_number,
                $v['number'] ?? ($others[$bill->id] ?? 'NOT IN TALLY'), $note,
            ];
        }
        $this->info("{$company->name}: {$bills->count()} BillIQ bills and {$tally->count()} Tally bills from {$from} to {$to}");
        $this->table(['Date', 'Customer', 'Amount', 'BillIQ no', 'Tally no', 'Note'], $rows);

        $missing = $tally->reject(fn ($v, $i) => isset($used[$i]));
        $this->info("In Tally but not in BillIQ: {$missing->count()} (import these afterwards)");
        foreach ($missing as $v) $this->line("   {$v['number']}  {$v['date']}  {$v['party']}  " . max($v['debit'], $v['credit']));

        $unmatched = $bills->count() - count($matches) - count($others);
        $taken = SalesVoucher::where('business_id', $company->id)->whereIn('invoice_number', array_column($changes, 1))
            ->whereNotIn('id', array_keys($changes))->pluck('invoice_number');
        $this->info(count($changes) . ' bills need a new number.');
        if ($unmatched || $taken->isNotEmpty()) {
            if ($unmatched) $this->error("{$unmatched} BillIQ bill(s) were not found in Tally.");
            if ($taken->isNotEmpty()) $this->error('Numbers held by another bill: ' . $taken->implode(', '));
            $this->error('Nothing was changed. Fix these first.');
            return self::FAILURE;
        }
        if (!$this->option('commit')) {
            $this->info('PREVIEW ONLY: nothing was changed.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes) {
            // Two passes, because one bill's new number is often another bill's old one.
            foreach ($changes as $id => $change) SalesVoucher::whereKey($id)->update(['invoice_number' => "TMP-{$id}"]);
            foreach ($changes as $id => [$old, $new]) {
                SalesVoucher::whereKey($id)->update(['invoice_number' => $new]);
                JournalVoucher::where('reference_type', SalesVoucher::class)->where('reference_id', $id)->where('reference_number', $old)->update(['reference_number' => $new]);
                foreach (DB::table('stock_ledgers')->where('reference_type', SalesVoucher::class)->where('reference_id', $id)->get(['id', 'remarks']) as $ledger) {
                    $remarks = preg_replace('~^Sale ' . preg_quote($old, '~') . '(?=$| )~', 'Sale ' . $new, (string) $ledger->remarks);
                    if ($remarks !== $ledger->remarks) DB::table('stock_ledgers')->where('id', $ledger->id)->update(['remarks' => $remarks]);
                }
            }
        });
        $this->info('SAVED.');
        return self::SUCCESS;
    }

    private function sameParty(string $party, SalesVoucher $bill): bool
    {
        if (!$bill->customer) return strcasecmp($party, 'Cash') === 0;
        $plain = fn ($name) => preg_replace('/[^a-z]/', '', strtolower(preg_replace('/\(.*?\)/', '', (string) $name)));
        if (preg_match('/\((\d{10})\)\s*$/', $party, $m) && ($bill->customer->mobile === $m[1] || str_contains($bill->customer->customer_name, $m[1]))) return true;
        return $plain($party) === $plain($bill->customer->customer_name);
    }
}
