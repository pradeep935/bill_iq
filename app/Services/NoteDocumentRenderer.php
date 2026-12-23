<?php

namespace App\Services;

use App\Models\PurchaseReturnVoucher;
use App\Models\SalesDebitNote;
use App\Models\SalesReturnVoucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The printed GST credit note / debit note: seller, party, the original invoice it is against, the lines with
 * HSN and tax, totals in figures and words, and the reason. Used for amount-only credit notes, debit notes on
 * customers, and the debit note sent to a supplier with goods returned.
 */
class NoteDocumentRenderer
{
    public function salesCredit(SalesReturnVoucher $note): string
    {
        $note->loadMissing(['items', 'sale', 'customer']);

        return $this->render([
            'title' => 'Credit Note', 'number_label' => 'Credit Note No.', 'number' => $note->credit_note_number,
            'date' => $note->return_date, 'business_id' => $note->business_id, 'branch_id' => $note->branch_id,
            'party_label' => 'Customer', 'party' => $this->customer($note->customer, $note->sale),
            'reference' => ['Original Invoice No.' => optional($note->sale)->invoice_number, 'Invoice Date' => $this->date(optional($note->sale)->invoice_date)],
            'show_quantity' => $note->return_type !== SalesAdjustmentNoteService::VALUE_CREDIT,
            'lines' => $note->items->map(fn ($item) => $this->line($item->product_name_snapshot, $item->hsn_code_snapshot, (float) $item->quantity, $item))->all(),
            'totals' => $note, 'reason' => $note->reason, 'remarks' => $note->remarks,
            'note' => 'Credit allowed to you for the reason above. Your account is credited with the amount shown.',
        ]);
    }

    public function salesDebit(SalesDebitNote $note): string
    {
        $note->loadMissing(['items', 'sale', 'customer']);

        return $this->render([
            'title' => 'Debit Note', 'number_label' => 'Debit Note No.', 'number' => $note->debit_note_number,
            'date' => $note->note_date, 'business_id' => $note->business_id, 'branch_id' => $note->branch_id,
            'party_label' => 'Customer', 'party' => $this->customer($note->customer, $note->sale),
            'reference' => ['Original Invoice No.' => optional($note->sale)->invoice_number, 'Invoice Date' => $this->date(optional($note->sale)->invoice_date)],
            'show_quantity' => false,
            'lines' => $note->items->map(fn ($item) => $this->line($item->description, $item->hsn_code, 0, $item))->all(),
            'totals' => $note, 'reason' => $note->reason, 'remarks' => $note->remarks, 'cancelled' => $note->status === 'reversed',
            'note' => 'Your account is debited with the amount shown for the reason above.',
        ]);
    }

    public function purchaseDebit(PurchaseReturnVoucher $return): string
    {
        $return->loadMissing(['items.product', 'purchase', 'supplier']);
        $supplier = $return->supplier;
        $state = $supplier && ! empty($supplier->state_id) && Schema::hasTable('states') ? DB::table('states')->where('id', $supplier->state_id)->value('name') : null;

        return $this->render([
            'title' => 'Debit Note', 'number_label' => 'Debit Note No.', 'number' => $return->voucher_number,
            'date' => $return->return_date, 'business_id' => $return->business_id, 'branch_id' => $return->branch_id,
            'party_label' => 'Supplier',
            'party' => [
                'name' => $supplier->supplier_name ?? $supplier->name ?? '-', 'address' => $this->withCityAndPin((string) ($supplier->billing_address ?? ''), $supplier->city ?? null, $supplier->pincode ?? null),
                'gstin' => $supplier->gstin ?? '', 'state' => $state ?: ($supplier->state ?? ''),
            ],
            'reference' => array_filter([
                'Supplier Invoice No.' => optional($return->purchase)->supplier_invoice_number ?: optional($return->purchase)->voucher_number,
                'Invoice Date' => $this->date(optional($return->purchase)->supplier_invoice_date ?? optional($return->purchase)->purchase_date),
                'Your Debit Note Ref.' => $return->supplier_debit_note_number,
            ]),
            'show_quantity' => true,
            'lines' => $return->items->map(fn ($item) => $this->line(
                optional($item->product)->name ?: 'Item', $item->product?->getAttributes()['hsn_code'] ?? null, (float) $item->quantity, $item
            ))->all(),
            'totals' => $return, 'reason' => $return->reason, 'remarks' => $return->remarks, 'cancelled' => in_array($return->status, ['reversed', 'cancelled'], true),
            'note' => 'Goods returned to you as listed. Please issue your credit note and adjust our account.',
        ]);
    }

    private function line(?string $name, ?string $hsn, float $quantity, $item): array
    {
        $taxable = (float) $item->taxable_amount;
        $tax = (float) $item->cgst_amount + (float) $item->sgst_amount + (float) $item->igst_amount + (float) $item->cess_amount;

        return [
            'name' => (string) $name, 'hsn' => (string) $hsn, 'quantity' => $quantity, 'taxable' => $taxable,
            'rate' => (float) $item->gst_rate, 'tax' => round($tax, 2), 'total' => round((float) ($item->line_total ?: $taxable + $tax), 2),
        ];
    }

    private function customer($customer, $sale): array
    {
        $state = $customer && $customer->state_id && Schema::hasTable('states') ? DB::table('states')->where('id', $customer->state_id)->value('name') : null;

        return [
            'name' => optional($customer)->customer_name ?: optional($sale)->customer_name_snapshot ?: '-',
            'address' => $this->withCityAndPin((string) (optional($sale)->billing_address_snapshot ?: optional($customer)->billing_address ?: ''), optional($customer)->city, optional($customer)->pincode),
            'gstin' => optional($sale)->customer_gstin_snapshot ?: optional($customer)->gstin ?: '',
            'state' => $state ?: '',
        ];
    }

    private function render(array $doc): string
    {
        $company = DB::table('companies')->where('id', $doc['business_id'])->first();
        $branch = $doc['branch_id'] ? DB::table('branches')->where('id', $doc['branch_id'])->first() : null;
        $money = fn ($v) => number_format((float) $v, 2);
        $t = $doc['totals'];
        $address = trim(preg_replace('/\s+/', ' ', (string) (($branch->address ?? null) ?: ($company->address ?? ''))));
        $party = $doc['party'];
        $qty = $doc['show_quantity'];

        $rows = '';
        foreach (array_values($doc['lines']) as $i => $line) {
            $rows .= '<tr><td class="c">' . ($i + 1) . '</td><td>' . e($line['name']) . '</td><td>' . e($line['hsn'] ?: '-') . '</td>'
                . ($qty ? '<td class="r">' . rtrim(rtrim(number_format($line['quantity'], 3), '0'), '.') . '</td>' : '')
                . '<td class="r">' . $money($line['taxable']) . '</td><td class="c">' . rtrim(rtrim(number_format($line['rate'], 2), '0'), '.') . '%</td>'
                . '<td class="r">' . $money($line['tax']) . '</td><td class="r">' . $money($line['total']) . '</td></tr>';
        }
        $sum = function (string $label, $value) use ($money) {
            return (float) $value != 0.0 ? '<tr><td>' . $label . '</td><td class="r">' . $money($value) . '</td></tr>' : '';
        };
        $totals = '<tr><td>Taxable value</td><td class="r">' . $money($t->taxable_amount) . '</td></tr>'
            . $sum('CGST', $t->cgst_amount) . $sum('SGST', $t->sgst_amount) . $sum('IGST', $t->igst_amount) . $sum('Cess', $t->cess_amount)
            . $sum('Round off', $t->round_off)
            . '<tr class="g"><td>Total</td><td class="r">Rs. ' . $money($t->grand_total) . '</td></tr>';
        $reference = '';
        foreach ($doc['reference'] as $label => $value) {
            if (! blank($value)) {
                $reference .= '<div><span>' . e($label) . '</span><strong>' . e($value) . '</strong></div>';
            }
        }

        return '<!doctype html><html><head><meta charset="utf-8"><title>' . e($doc['number']) . '</title><style>'
            . '@page{size:A4;margin:8mm}*{box-sizing:border-box}body{margin:0;background:#f3f4f6;color:#000;font:11px Arial,Helvetica,sans-serif}'
            . '.bar{text-align:center;padding:10px}.bar button{padding:7px 14px;border:1px solid #111;background:#fff;font-weight:700;cursor:pointer}'
            . 'main{width:194mm;margin:0 auto;background:#fff;border:1px solid #555}h1{margin:0;padding:5px;border-bottom:1px solid #555;text-align:center;font-size:14px}'
            . '.seller{padding:7px;text-align:center;border-bottom:1px solid #555}.seller h2{margin:0 0 3px;font-size:15px;text-transform:uppercase}.seller p{margin:2px 0}'
            . '.meta{display:grid;grid-auto-flow:column;grid-auto-columns:1fr;border-bottom:1px solid #555}.meta div{padding:5px;border-right:1px solid #555}.meta div:last-child{border-right:0}'
            . '.meta span,.party span{display:block;font-size:9px;color:#333}.party{padding:6px;border-bottom:1px solid #555}.party h3{margin:3px 0;font-size:12px;text-transform:uppercase}.party p{margin:2px 0}'
            . 'table{width:100%;border-collapse:collapse}th,td{padding:4px;border:1px solid #555;vertical-align:top}th{background:#f4f4f4}.items{border-left:0;border-right:0}'
            . '.r{text-align:right}.c{text-align:center}.foot{display:grid;grid-template-columns:1fr 1fr}.foot>div{padding:6px}.foot>div+div{border-left:1px solid #555;padding:0}'
            . '.foot table td{border-width:0 0 1px 0}.foot table td+td{border-left-width:1px}.g td{font-weight:800;font-size:12px}.sign{display:flex;justify-content:space-between;padding:6px;border-top:1px solid #555;min-height:70px}'
            . '.void{margin:6px;padding:6px;border:2px solid #b42318;color:#b42318;text-align:center;font-weight:800}@media print{.bar{display:none}body{background:#fff}main{width:auto}}'
            . '</style></head><body><div class="bar"><button onclick="window.print()">Print / Save PDF</button></div><main>'
            . '<h1>' . e($doc['title']) . '</h1>'
            . (! empty($doc['cancelled']) ? '<div class="void">REVERSED / CANCELLED</div>' : '')
            . '<div class="seller"><h2>' . e($company->name ?? '') . '</h2><p>' . e($address) . '</p><p>GSTIN: ' . e(($company->gstin ?? '') ?: '-') . ' | State: ' . e(($company->state ?? '') ?: '-') . '</p></div>'
            . '<div class="meta"><div><span>' . e($doc['number_label']) . '</span><strong>' . e($doc['number']) . '</strong></div><div><span>Date</span><strong>' . e($this->date($doc['date'])) . '</strong></div>' . $reference . '</div>'
            . '<div class="party"><span>' . e($doc['party_label']) . '</span><h3>' . e($party['name']) . '</h3>' . ($party['address'] ? '<p>' . e($party['address']) . '</p>' : '')
            . '<p>GSTIN: ' . e($party['gstin'] ?: '-') . ($party['state'] ? ' | State: ' . e($party['state']) : '') . '</p></div>'
            . '<table class="items"><thead><tr><th>#</th><th>Description</th><th>HSN/SAC</th>' . ($qty ? '<th>Qty</th>' : '') . '<th>Taxable value</th><th>GST</th><th>Tax</th><th>Amount</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<div class="foot"><div><span style="font-size:9px">Amount in words</span><br><strong>' . e($this->words((float) $t->grand_total)) . '</strong>'
            . '<p><strong>Reason:</strong> ' . e($doc['reason'] ?: '-') . '</p>' . (blank($doc['remarks']) ? '' : '<p><strong>Remarks:</strong> ' . e($doc['remarks']) . '</p>')
            . '<p style="color:#333">' . e($doc['note']) . '</p></div><div><table>' . $totals . '</table></div></div>'
            . '<div class="sign"><span>Receiver\'s signature</span><span style="text-align:center">For ' . e($company->name ?? '') . '<br><br><br><strong>Authorized Signatory</strong></span></div>'
            . '</main></body></html>';
    }

    private function date($date): string
    {
        return $date ? date('d-m-Y', strtotime((string) $date)) : '';
    }

    private function words(float $amount): string
    {
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);

        return 'Rupees ' . $this->numberWords($rupees) . ($paise ? ' and ' . $this->numberWords($paise) . ' Paise' : '') . ' Only';
    }

    private function numberWords(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        if ($n === 0) {
            return 'Zero';
        }
        $two = fn (int $x) => $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)] . ' ' . $ones[$x % 10]);
        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$size, $name]) {
            if ($n >= $size) {
                $parts[] = ($size === 100 ? $two(intdiv($n, $size)) : $this->numberWords(intdiv($n, $size))) . ' ' . $name;
                $n %= $size;
            }
        }
        if ($n > 0) {
            $parts[] = $two($n);
        }

        return implode(' ', $parts);
    }

    /** Adds "City - PIN" after the address; a part the address already has is left out. */
    private function withCityAndPin(string $address, $city, $pin): string
    {
        $address = trim($address);
        $parts = array_filter([trim((string) $city), trim((string) $pin)], fn ($part) => $part !== '' && stripos($address, $part) === false);

        return trim($address . ($address !== '' && $parts ? ', ' : '') . implode(' - ', $parts));
    }
}
