<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InvoiceDocumentRenderer
{
    public function renderSalesInvoice(array $sale, bool $public = false, bool $forPdf = false): string
    {
        $business = $this->business((int) ($sale['business_id'] ?? 0));
        if (!blank($sale['branch_address'] ?? null)) {
            $business['address'] = $sale['branch_address'];
        }
        $sale['items'] = $this->invoiceItems($sale);
        $a4Options = $business['a4_print_options'];
        $a5 = $a4Options['paper_size'] === 'A5';
        $money = fn ($value): string => 'Rs. ' . number_format((float) $value, 2);
        // A proforma uses the same page with its own heading and without payment amounts.
        $title = $sale['document_title'] ?? 'Tax Invoice';
        $proforma = isset($sale['document_title']);
        $numberLabel = $proforma ? 'Proforma No.' : 'Invoice No.';
        $validRow = $proforma && !blank($sale['valid_until'] ?? null) ? '<div><span>Valid until</span><strong>' . e($this->date($sale['valid_until'])) . '</strong></div>' : '';
        $date = $this->date($sale['invoice_date'] ?? null);
        // A buyer without a GSTIN (B2C) sees MRP and the price after discount; the GST split is in the HSN table below.
        $b2c = !$proforma && blank($sale['customer_gstin'] ?? null);
        if ($b2c && (float) ($sale['voucher_discount_amount'] ?? 0) > 0) {
            $sale['tax_summary_items'] = $this->afterBillDiscount($sale['items'] ?? [], (float) ($sale['taxable_amount'] ?? 0));
        }
        $taxRows = $this->salesHsnTaxRows($sale, !$b2c);
        $itemRows = collect($sale['items'] ?? [])->values()->map(function ($item, $index) use ($money, $a4Options, $b2c) {
            $tax = max(0, (float) ($item['line_total'] ?? 0) - (float) ($item['taxable_amount'] ?? 0));
            $rateText = $money($item['selling_rate'] ?? 0);
            $gstText = $money($tax) . ' (' . rtrim(rtrim(number_format((float) ($item['gst_rate'] ?? 0), 2), '0'), '.') . '%)';

            return '<tr>'
                . '<td>' . ($index + 1) . '</td>'
                . '<td><strong>' . e($item['product'] ?? 'Item') . '</strong>' . (blank($item['remarks'] ?? null) ? '' : '<br><span class="item-note">' . nl2br(e($item['remarks'])) . '</span>') . '</td>'
                . ($a4Options['show_hsn'] ? '<td>' . e($this->hsnOf($item)) . '</td>' : '')
                . '<td class="right">' . $this->qty($item['quantity'] ?? 0) . '</td>'
                . '<td class="right">' . e($item['unit'] ?? 'PCS') . '</td>'
                . ($b2c
                    ? '<td class="right">' . (($item['print_mrp'] ?? 0) > 0 ? $money($item['print_mrp']) : '-') . '</td>'
                        . '<td class="right">' . $money($this->priceAfterDiscount($item)) . '</td>'
                    : '<td class="right">' . $rateText . '</td><td class="right">' . $gstText . '</td>')
                . '<td class="right">' . $money($item['line_total'] ?? 0) . '</td>'
                . '</tr>';
        })->implode('');
        $interstate = ($sale['tax_type'] ?? 'intrastate') === 'interstate';
        $taxSummaryRows = $taxRows ?: '<tr><td>-</td>' . ($b2c ? '' : '<td class="right">' . $money($sale['taxable_amount'] ?? 0) . '</td>') . '<td class="center">0%</td><td class="right">' . $money(0) . '</td><td class="center">0%</td><td class="right">' . $money(0) . '</td><td class="right">' . $money(0) . '</td></tr>';
        // A B2B tax invoice prints the B2B declaration when one is set; a bill's own terms come first.
        $b2bInvoice = !$proforma && ($sale['invoice_type'] ?? null) === 'tax_invoice' && !blank($business['b2b_terms']);
        $terms = e(($sale['terms_and_conditions'] ?? null) ?: ($b2bInvoice ? $business['b2b_terms'] : $business['terms']));
        $terms = nl2br($terms);
        $row = fn (string $label, $value, string $class = 'right'): string => '<tr><td>' . $label . '</td><td class="' . $class . '">' . $money($value) . '</td></tr>';
        $totalTaxAmount = (float) ($sale['cgst_amount'] ?? 0) + (float) ($sale['sgst_amount'] ?? 0) + (float) ($sale['igst_amount'] ?? 0) + (float) ($sale['cess_amount'] ?? 0);
        $amountRows = $proforma
            ? $row('Taxable Amount', $sale['taxable_amount'] ?? 0) . $row('GST', $totalTaxAmount)
                . ((float) ($sale['shipping_amount'] ?? 0) > 0 ? $row('Shipping', $sale['shipping_amount']) : '')
                . (abs((float) ($sale['round_off'] ?? 0)) > 0 ? $row('Round Off', $sale['round_off']) : '')
                . $row('Total', $sale['grand_total'] ?? 0, 'right strong')
            : $row('Sub Total', $sale['subtotal'] ?? 0) . $row('Total', $sale['grand_total'] ?? 0, 'right strong')
                . $row('Received', $sale['paid_amount'] ?? 0) . $row('Balance', $sale['balance_amount'] ?? 0);
        $lineSum = (float) collect($sale['items'] ?? [])->sum(fn ($item) => (float) ($item['line_total'] ?? 0));
        if ($b2c) {
            ['discount' => $billDiscount, 'shipping' => $shipping, 'other' => $other, 'roundOff' => $roundOff] = $this->b2cAmounts($sale, $lineSum);
            $amountRows = $row('Sub Total', $lineSum)
                . ($billDiscount > 0 ? $row('Bill Discount', -$billDiscount) : '')
                . ($shipping > 0 ? $row('Shipping', $shipping) : '')
                . ($other > 0 ? $row('Other Charges', $other) : '')
                . (abs($roundOff) >= 0.005 ? $row('Round Off', $roundOff) : '')
                . $row('Total', $sale['grand_total'] ?? 0, 'right strong')
                . $row('Received', $sale['paid_amount'] ?? 0) . $row('Balance', $sale['balance_amount'] ?? 0);
        }
        $saved = $b2c ? $this->savedAmount($sale, $billDiscount) : 0.0;
        $savedLine = $saved >= 0.5 ? 'You have saved ' . $money($saved) : '';
        $notes = $proforma
            ? '<section class="doc-note">' . (blank($sale['notes'] ?? null) ? '' : '<p>' . nl2br(e($sale['notes'])) . '</p>') . '<p>This is a proforma invoice, not a tax invoice. Prices are valid subject to the terms below.</p></section>'
            : '';
        $printAction = '<div class="no-print action-bar"><button onclick="window.print()">Print / Save PDF</button></div>';
        $billToAddress = $sale['billing_address'] ?: $sale['shipping_address'] ?: '-';
        $billToPlace = $this->cityAndPin($sale, $billToAddress);
        $received = (float) ($sale['paid_amount'] ?? 0);
        $balance = (float) ($sale['balance_amount'] ?? 0);
        $totalTax = (float) ($sale['cgst_amount'] ?? 0) + (float) ($sale['sgst_amount'] ?? 0) + (float) ($sale['igst_amount'] ?? 0) + (float) ($sale['cess_amount'] ?? 0);
        $logo = ($business['show_logo_on_invoice'] ?? true) && !blank($business['logo_url'] ?? '')
            ? '<img class="seller-logo" src="' . e($business['logo_url']) . '" alt="' . e($business['name']) . ' logo">'
            : '';
        $meta = '<div class="meta"><div><span>' . $numberLabel . '</span><strong>' . e($sale['invoice_number']) . '</strong></div><div><span>Date</span><strong>' . e($date) . '</strong></div>' . $validRow . '<div><span>Place of supply</span><strong>' . e(($sale['customer_state'] ?? null) ?: ($business['state'] ?: '-')) . '</strong></div></div>';
        // Logo on top, then the shop details across the full width, then number, date and state in one row.
        $seller = $a4Options['show_business_info']
            ? '<section class="invoice-head"><div class="seller">' . $logo . '<h2>' . e($business['name']) . '</h2><p>' . e($this->oneLine($business['address'])) . '</p><p>Phone no.: ' . e($business['phone'] ?: '-') . ' &nbsp;|&nbsp; Email: ' . e($business['email'] ?: '-') . '</p><p>GSTIN: ' . e($business['gstin'] ?: '-') . ' &nbsp;|&nbsp; State: ' . e($business['state'] ?: '-') . '</p></div>' . $meta . '</section>'
            : '<section class="invoice-head"><div class="seller"><h2>' . e($title) . '</h2></div>' . $meta . '</section>';
        $billTo = $a4Options['show_customer_info']
            ? '<section class="bill-to"><span>Bill To</span><h3>' . e($sale['customer'] ?: 'Walk-in Customer') . '</h3><p>' . e($billToAddress) . '</p>' . ($billToPlace !== '' ? '<p>' . e($billToPlace) . '</p>' : '') . '<p>Contact No.: ' . e($sale['customer_mobile'] ?: '-') . '</p><p>GSTIN: ' . e($sale['customer_gstin'] ?: '-') . '</p><p>State: ' . e(($sale['customer_state'] ?? null) ?: ($business['state'] ?: '-')) . '</p></section>'
            : '';
        $dispatchRows = $this->dispatchRows($sale);
        $dispatch = $dispatchRows
            ? '<section class="dispatch"><span>Dispatch Details</span><div class="dispatch-grid">' . implode('', array_map(fn ($label, $value) => '<div><small>' . e($label) . '</small><strong>' . e($value) . '</strong></div>', array_keys($dispatchRows), $dispatchRows)) . '</div></section>'
            : '';
        $hsnHeader = $a4Options['show_hsn'] ? '<th>HSN/SAC</th>' : '';
        $emptyCols = $a4Options['show_hsn'] ? 8 : 7;
        $totalHsnCell = $a4Options['show_hsn'] ? '<td></td>' : '';
        $taxSummary = $a4Options['show_tax_summary']
            ? '<table class="tax-summary"><thead><tr><th rowspan="2">HSN/SAC</th>' . ($b2c ? '' : '<th rowspan="2">Taxable amount</th>') . ($interstate ? '<th colspan="2">IGST</th>' : '<th colspan="2">CGST</th><th colspan="2">SGST</th>') . '<th rowspan="2">Total Tax Amount</th></tr><tr>' . ($interstate ? '<th>Rate</th><th>Amount</th>' : '<th>Rate</th><th>Amount</th><th>Rate</th><th>Amount</th>') . '</tr></thead><tbody>' . $taxSummaryRows . '<tr class="total-row"><td>Total</td>' . ($b2c ? '' : '<td class="right">' . $money($sale['taxable_amount'] ?? 0) . '</td>') . '' . ($interstate ? '<td></td><td class="right">' . $money($sale['igst_amount'] ?? 0) . '</td>' : '<td></td><td class="right">' . $money($sale['cgst_amount'] ?? 0) . '</td><td></td><td class="right">' . $money($sale['sgst_amount'] ?? 0) . '</td>') . '<td class="right">' . $money($totalTax) . '</td></tr></tbody></table>'
            : '';
        $bankLines = $this->bankLines($business);
        $hasBank = $a4Options['show_bank_details'] && $bankLines !== [];
        $bankBlock = $hasBank ? '<div><h4>Company\'s Bank Details</h4>' . implode('', array_map(fn ($line) => '<p>' . $line . '</p>', $bankLines)) . '</div>' : '<div></div>';
        // Pay by phone: only while money is due (a proforma asks for its full amount).
        $upiQr = $this->upiQr($business, $sale, $proforma);
        if ($upiQr) {
            $scan = '<div class="upi"><img src="' . $upiQr['image'] . '" width="95" height="95" alt="UPI QR code"><div><strong>Scan to pay Rs. ' . number_format($upiQr['amount'], 2) . '</strong><br>' . e($business['upi']) . '</div></div>';
            $bankBlock = $hasBank ? substr($bankBlock, 0, -strlen('</div>')) . $scan . '</div>' : '<div>' . $scan . '</div>';
        }
        if ($forPdf) {
            $tables = [
                'items' => '<table class="items"><thead><tr><th class="no">#</th><th class="name">Item name</th>' . $hsnHeader . '<th>Quantity</th><th>Unit</th>' . ($b2c ? '<th>MRP</th><th>Discounted Price</th>' : '<th>Price / Unit</th><th>GST</th>') . '<th>Amount</th></tr></thead><tbody>' . ($itemRows ?: '<tr><td colspan="' . $emptyCols . '" class="center">No items</td></tr>') . '<tr class="total-row"><td></td><td>Total</td>' . $totalHsnCell . '<td class="right">' . $this->qty(collect($sale['items'] ?? [])->sum(fn ($item) => (float) ($item['quantity'] ?? 0))) . '</td><td></td><td></td><td class="right">' . ($b2c ? '' : $money($totalTax)) . '</td><td class="right">' . $money($b2c ? $lineSum : ($sale['grand_total'] ?? 0)) . '</td></tr></tbody></table>',
                'amounts' => $amountRows,
                'tax' => $taxSummary,
                'saved' => $savedLine,
                'notes' => $notes,
            ];

            return $this->pdfPage($sale, $business, $a4Options, $title, $numberLabel, $proforma, $tables, $upiQr, $terms);
        }
        $termsBlock = $a4Options['show_terms'] ? '<div><h4>Declaration / Terms</h4><p>' . $terms . '</p></div>' : '<div></div>';
        $signatureBlock = $a4Options['show_signature'] ? '<div class="signature"><p>For : ' . e($business['name']) . '</p><strong>Authorized Signatory</strong></div>' : '<div></div>';

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($sale['invoice_number']) . '</title>' . $this->invoiceCss() . ($a5 ? $this->a5Css() : '') . '</head><body>' . $printAction . '<main class="invoice-page">'
            . '<h1 class="title">' . e($title) . '</h1>'
            . $seller
            . $billTo
            . $dispatch
            . '<table class="items"><thead><tr><th>#</th><th>Item name</th>' . $hsnHeader . '<th>Quantity</th><th>Unit</th>' . ($b2c ? '<th>MRP</th><th>Discounted Price</th>' : '<th>Price / Unit</th><th>GST</th>') . '<th>Amount</th></tr></thead><tbody>' . ($itemRows ?: '<tr><td colspan="' . $emptyCols . '" class="center">No items</td></tr>') . '<tr class="total-row"><td></td><td>Total</td>' . $totalHsnCell . '<td class="right">' . $this->qty(collect($sale['items'] ?? [])->sum(fn ($item) => (float) ($item['quantity'] ?? 0))) . '</td><td></td><td></td><td class="right">' . ($b2c ? '' : $money($totalTax)) . '</td><td class="right">' . $money($b2c ? $lineSum : ($sale['grand_total'] ?? 0)) . '</td></tr></tbody></table>'
            . '<section class="amount-row"><div><span>Invoice Amount in Words</span><strong>' . e($this->amountInWords((float) ($sale['grand_total'] ?? 0))) . '</strong>' . ($savedLine ? '<p class="you-saved">' . $savedLine . '</p>' : '') . '</div><table><tr><th colspan="2">Amounts</th></tr>' . $amountRows . '</table></section>'
            . $taxSummary
            . $notes
            . '<section class="footer-grid">' . $bankBlock . $termsBlock . $signatureBlock . '</section>'
            . ($proforma ? '' : '<p class="center" style="margin:6px 0;font-size:11px">This is a Computer Generated Invoice</p>')
            . '</main></body></html>';
    }

    public function salesInvoicePdf(array $sale)
    {
        return Pdf::loadHTML($this->renderSalesInvoice($sale, true, true))
            ->setPaper($this->business((int) ($sale['business_id'] ?? 0))['a4_print_options']['paper_size'] === 'A5' ? 'a5' : 'a4', 'portrait')
            ->download($this->salesInvoiceFilename($sale));
    }

    public function renderThermalReceipt(array $sale): string
    {
        $business = $this->business((int) ($sale['business_id'] ?? 0));
        if (!blank($sale['branch_address'] ?? null)) {
            $business['address'] = $sale['branch_address'];
        }
        $sale['items'] = $this->invoiceItems($sale);
        $thermalOptions = $business['thermal_print_options'];

        $money = fn ($value): string => number_format((float) $value, 2);
        $qty = fn ($value): string => $this->qty($value);
        $paymentMode = collect($sale['payments'] ?? [])->pluck('payment_method')->filter()->unique()->implode(', ') ?: ucfirst((string) ($sale['sale_type'] ?? 'cash'));
        $tax = (float) ($sale['cgst_amount'] ?? 0) + (float) ($sale['sgst_amount'] ?? 0) + (float) ($sale['igst_amount'] ?? 0) + (float) ($sale['cess_amount'] ?? 0);
        $discount = (float) ($sale['item_discount_amount'] ?? 0) + (float) ($sale['voucher_discount_amount'] ?? 0);
        $dateTime = $sale['invoice_datetime'] ?? $sale['invoice_date'] ?? now()->format('Y-m-d H:i');
        $customer = $sale['customer'] ?: 'Walk-in Customer';
        $paperWidth = $business['thermal_paper_width'] === '58mm' ? '58mm' : '80mm';
        $receiptWidth = $paperWidth === '58mm' ? '54mm' : '76mm';
        $logo = ($business['show_logo_on_thermal_receipt'] ?? false) && !blank($business['logo_url'] ?? '')
            ? '<div class="center"><img class="receipt-logo" src="' . e($business['logo_url']) . '" alt="' . e($business['name']) . ' logo"></div>'
            : '';
        $muted = fn (string $text, $value): string => blank($value) ? '' : '<div class="center muted">' . $text . e($value) . '</div>';
        $businessBlock = $thermalOptions['show_business_info']
            ? $logo . '<div class="center store">' . e($business['name']) . '</div>' . $muted('', $business['address'])
                . ($thermalOptions['show_gstin'] ? $muted('GSTIN: ', $business['gstin']) : '') . $muted('Phone: ', $business['phone'])
            : '';

        $b2c = blank($sale['customer_gstin'] ?? null);
        $items = collect($sale['items'] ?? [])->values()->map(function ($item) use ($money, $qty, $thermalOptions, $b2c) {
            $mrp = (float) (($b2c ? ($item['print_mrp'] ?? null) : null) ?? $item['mrp'] ?? 0);
            // A buyer without GSTIN sees what one unit cost after discount, GST included.
            $rate = $b2c ? $this->priceAfterDiscount($item) : (float) ($item['selling_rate'] ?? 0);
            $saving = $mrp > $rate ? ($mrp - $rate) * (float) ($item['quantity'] ?? 0) : 0;

            return '<div class="item">'
                . '<div class="item-name">' . e($item['product'] ?? 'Item') . '</div>'
                . (blank($item['remarks'] ?? null) ? '' : '<div class="muted">' . e($item['remarks']) . '</div>')
                . '<div class="line"><span>' . $qty($item['quantity'] ?? 0) . ' x ' . $money($rate) . '</span><strong>' . $money($item['line_total'] ?? 0) . '</strong></div>'
                . ($b2c && $mrp > 0
                    ? '<div class="saving">MRP ' . $money($mrp) . ' | Price ' . $money($rate) . ($thermalOptions['show_item_savings'] && $saving >= 0.005 ? ' | Saved ' . $money($saving) : '') . '</div>'
                    : ($thermalOptions['show_item_savings'] && $saving > 0 ? '<div class="saving">MRP ' . $money($mrp) . ' | Saved ' . $money($saving) . '</div>' : ''))
                . '</div>';
        })->implode('');
        $customerBlock = $thermalOptions['show_customer'] ? '<div><span>Customer</span><strong>' . e($customer) . '</strong></div>' . (!blank($sale['customer_mobile'] ?? null) ? '<div><span>Mobile</span><strong>' . e($sale['customer_mobile']) . '</strong></div>' : '') : '';
        $taxBlock = $thermalOptions['show_tax_breakup'] ? '<div class="line"><span>Taxable</span><strong>' . $money($sale['taxable_amount'] ?? 0) . '</strong></div><div class="line"><span>Tax</span><strong>' . $money($tax) . '</strong></div>' : '';
        $paymentBlock = $thermalOptions['show_payment_details'] ? '<div class="line"><span>Payment</span><strong>' . e($paymentMode) . '</strong></div><div class="line"><span>Paid</span><strong>' . $money($sale['paid_amount'] ?? 0) . '</strong></div><div class="line"><span>Due</span><strong>' . $money($sale['balance_amount'] ?? 0) . '</strong></div>' : '';
        $line = fn (string $label, $value): string => '<div class="line"><span>' . $label . '</span><strong>' . $money($value) . '</strong></div>';
        $totalsBlock = $line('Subtotal', $sale['subtotal'] ?? 0) . $line('Discount', $discount) . $taxBlock . $line('Round Off', $sale['round_off'] ?? 0);
        $savedBlock = '';
        if ($b2c) {
            $lineSum = (float) collect($sale['items'] ?? [])->sum(fn ($item) => (float) ($item['line_total'] ?? 0));
            $parts = $this->b2cAmounts($sale, $lineSum);
            $totalsBlock = $line('Subtotal', $lineSum)
                . ($parts['discount'] > 0 ? $line('Bill Discount', -$parts['discount']) : '')
                . ($parts['shipping'] > 0 ? $line('Shipping', $parts['shipping']) : '')
                . ($parts['other'] > 0 ? $line('Other Charges', $parts['other']) : '')
                . (abs($parts['roundOff']) >= 0.005 ? $line('Round Off', $parts['roundOff']) : '')
                . ($thermalOptions['show_tax_breakup'] ? $this->receiptHsnRows($sale) : '');
            $saved = $this->savedAmount($sale, $parts['discount']);
            if ($thermalOptions['show_item_savings'] && $saved >= 0.5) {
                $savedBlock = '<div class="center saved">You saved Rs. ' . $money($saved) . '</div>';
            }
        }
        $upiQr = $this->upiQr($business, $sale, false);
        $qrBlock = $upiQr ? '<div class="center upi"><img src="' . $upiQr['image'] . '" width="95" height="95" alt="UPI QR code"><div><strong>Scan to pay Rs. ' . $money($upiQr['amount']) . '</strong></div><div>' . e($business['upi']) . '</div></div>' : '';
        $footerText = trim((string) ($business['thermal_footer_text'] ?? 'Thank You')) ?: 'Thank You';

        return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($sale['invoice_number']) . ' Receipt</title><style>'
            . '@page{size:' . $paperWidth . ' auto;margin:2mm}*{box-sizing:border-box}body{margin:0;background:#fff;color:#000;font-family:"Courier New",monospace;font-size:12px;line-height:1.3}.no-print{padding:8px;text-align:center}.no-print button{min-height:34px;padding:6px 12px;border:1px solid #000;background:#fff;color:#000;font-weight:700}.receipt{width:' . $receiptWidth . ';margin:0 auto;padding:2mm}.receipt-logo{width:28mm;max-height:18mm;object-fit:contain;margin-bottom:4px}.center{text-align:center}.store{font-size:15px;font-weight:800;text-transform:uppercase}.muted{font-size:11px}.rule{border-top:1px dashed #000;margin:7px 0}.meta div,.line{display:flex;justify-content:space-between;gap:8px}.meta span,.line span{min-width:0}.line strong{white-space:nowrap}.item{margin:7px 0}.item-name{font-weight:700;word-break:break-word}.saving{font-size:10px}.total{font-size:14px;font-weight:900}.saved{margin-top:4px;font-weight:700}.upi{margin-top:8px}.upi img{width:36mm;height:36mm;display:block;margin:0 auto 2px}.hsn{margin-top:3px;font-size:11px}.thanks{margin-top:8px;text-align:center;font-weight:800}@media print{html,body{width:' . $paperWidth . ';background:#fff}.no-print{display:none}.receipt{width:' . $receiptWidth . ';margin:0;padding:0}}'
            . '</style></head><body><div class="no-print"><button onclick="window.print()">Print ' . e($paperWidth) . ' Receipt</button></div><main class="receipt">'
            . $businessBlock
            . '<div class="rule"></div><div class="meta">'
            . '<div><span>Invoice</span><strong>' . e($sale['invoice_number']) . '</strong></div>'
            . '<div><span>Date</span><strong>' . e($dateTime) . '</strong></div>'
            . $customerBlock
            . '</div><div class="rule"></div>'
            . ($items ?: '<div class="center">No items</div>')
            . '<div class="rule"></div>'
            . $totalsBlock
            . '<div class="rule"></div><div class="line total"><span>TOTAL</span><strong>' . $money($sale['grand_total'] ?? 0) . '</strong></div><div class="rule"></div>'
            . $paymentBlock
            . $savedBlock
            . $qrBlock
            . '<div class="thanks">' . e($footerText) . '</div>'
            . '</main></body></html>';
    }

    /** MRP of what was bought, less what was paid for it. Lines without an MRP are left out. */
    private function savedAmount(array $sale, float $billDiscount): float
    {
        return (float) collect($sale['items'] ?? [])->sum(function ($item) {
            $mrp = (float) ($item['print_mrp'] ?? $item['mrp'] ?? 0);

            return $mrp > 0 ? max(0, ($mrp - $this->priceAfterDiscount($item)) * (float) ($item['quantity'] ?? 0)) : 0;
        }) + $billDiscount;
    }

    /** What changes the sum of the lines into the bill total; imported bills differ by a few paise. */
    private function b2cAmounts(array $sale, float $lineSum): array
    {
        $shipping = (float) ($sale['shipping_amount'] ?? 0);
        $other = (float) ($sale['other_charges'] ?? 0);
        $grand = (float) ($sale['grand_total'] ?? 0);
        $discount = (float) ($sale['voucher_discount_amount'] ?? 0) > 0
            ? round($lineSum + $shipping + $other + (float) ($sale['round_off'] ?? 0) - $grand, 2) : 0;

        return ['discount' => $discount, 'shipping' => $shipping, 'other' => $other, 'roundOff' => round($grand - ($lineSum - $discount + $shipping + $other), 2)];
    }

    /** GST by HSN code and rate, in the narrow form a receipt can hold. */
    private function receiptHsnRows(array $sale): string
    {
        $items = (float) ($sale['voucher_discount_amount'] ?? 0) > 0
            ? $this->afterBillDiscount($sale['items'] ?? [], (float) ($sale['taxable_amount'] ?? 0))
            : ($sale['items'] ?? []);

        return collect($items)
            ->groupBy(fn ($item) => $this->hsnOf($item) . '|' . (float) ($item['gst_rate'] ?? 0))
            ->map(function ($group) {
                $tax = $group->sum(fn ($item) => max(0, (float) ($item['line_total'] ?? 0) - (float) ($item['taxable_amount'] ?? 0)));
                $label = 'HSN ' . $this->hsnOf($group->first()) . ' @' . $this->percent((float) ($group->first()['gst_rate'] ?? 0));

                return '<div class="hsn"><div class="line"><span>' . e($label) . '</span></div><div class="line"><span>GST</span><strong>' . number_format($tax, 2) . '</strong></div></div>';
            })->implode('');
    }

    /**
     * The PDF maker cannot lay out the screen's grid and flex boxes, so the same content is placed in tables.
     */
    private function pdfPage(array $sale, array $business, array $options, string $title, string $numberLabel, bool $proforma, array $tables, ?array $upiQr, string $terms): string
    {
        $state = ($sale['customer_state'] ?? null) ?: ($business['state'] ?: '-');
        $logo = ($business['show_logo_on_invoice'] ?? true) ? $this->embeddedImage((string) ($business['logo_path'] ?? '')) : '';
        $seller = $options['show_business_info']
            ? '<div class="center">' . ($logo ? '<img src="' . $logo . '" style="max-width:260px;height:88px" alt=""><br>' : '')
                . '<div class="store">' . e($business['name']) . '</div>' . e($this->oneLine($business['address'])) . '<br>Phone no.: ' . e($business['phone'] ?: '-') . ' | Email: ' . e($business['email'] ?: '-') . '<br>GSTIN: ' . e($business['gstin'] ?: '-') . ' | State: ' . e($business['state'] ?: '-') . '</div>'
            : '<div class="store center">' . e($title) . '</div>';

        $field = fn (string $label, $value): string => '<span class="label">' . $label . '</span><br><strong>' . e($value) . '</strong>';
        $cells = [$field($numberLabel, $sale['invoice_number']), $field('Date', $this->date($sale['invoice_date'] ?? null))];
        if ($proforma && !blank($sale['valid_until'] ?? null)) {
            $cells[] = $field('Valid until', $this->date($sale['valid_until']));
        }
        $cells[] = $field('Place of supply', $state);
        $meta = '<table class="join"><tr>' . implode('', array_map(fn ($cell) => '<td style="width:' . round(100 / count($cells), 2) . '%">' . $cell . '</td>', $cells)) . '</tr></table>';

        $billTo = $options['show_customer_info']
            ? '<table class="join"><tr><td><span class="label">Bill To</span><br><strong class="party">' . e($sale['customer'] ?: 'Walk-in Customer') . '</strong><br>' . e($pdfAddress = (($sale['billing_address'] ?? null) ?: (($sale['shipping_address'] ?? null) ?: '-'))) . (($pdfPlace = $this->cityAndPin($sale, $pdfAddress)) !== '' ? '<br>' . e($pdfPlace) : '') . '<br>Contact No.: ' . e(($sale['customer_mobile'] ?? null) ?: '-') . '<br>GSTIN: ' . e(($sale['customer_gstin'] ?? null) ?: '-') . '<br>State: ' . e($state) . '</td></tr></table>'
            : '';

        $dispatchRows = $this->dispatchRows($sale);
        $dispatch = '';
        if ($dispatchRows) {
            $cells = array_map(fn ($label, $value) => '<td style="width:25%"><span class="label">' . e($label) . '</span><br><strong>' . e($value) . '</strong></td>', array_keys($dispatchRows), $dispatchRows);
            $cells = array_pad($cells, (int) ceil(count($cells) / 4) * 4, '<td style="width:25%"></td>');
            $dispatch = '<table class="join"><tr><th colspan="4" style="text-align:left">Dispatch Details</th></tr>'
                . implode('', array_map(fn ($row) => '<tr>' . implode('', $row) . '</tr>', array_chunk($cells, 4))) . '</table>';
        }

        $footer = [];
        $bankLines = $this->bankLines($business);
        $bank = $options['show_bank_details'] && $bankLines ? '<strong>Company\'s Bank Details</strong><br>' . implode('<br>', $bankLines) : '';
        $scan = $upiQr ? '<table class="plain upi"><tr><td style="width:92px"><img src="' . $upiQr['image'] . '" style="width:86px;height:86px" alt=""></td><td><strong>Scan to pay<br>Rs. ' . number_format($upiQr['amount'], 2) . '</strong><br>' . e($business['upi']) . '</td></tr></table>' : '';
        if ($bank !== '' || $scan !== '') {
            $footer[] = $bank . $scan;
        }
        if ($options['show_terms']) {
            $footer[] = '<strong>Declaration / Terms</strong><br>' . $terms;
        }
        if ($options['show_signature']) {
            $footer[] = '<div class="center">For : ' . e($business['name']) . '<br><br><br><br><strong>Authorized Signatory</strong></div>';
        }
        $width = $footer ? round(100 / count($footer), 2) : 100;
        $footerTable = $footer ? '<table class="join footer"><tr>' . implode('', array_map(fn ($cell) => '<td style="width:' . $width . '%">' . $cell . '</td>', $footer)) . '</tr></table>' : '';

        return '<!doctype html><html><head><meta charset="utf-8"><title>' . e($sale['invoice_number']) . '</title>' . $this->pdfCss() . ($options['paper_size'] === 'A5' ? $this->a5PdfCss() : '') . '</head><body>'
            . '<div class="title">' . e($title) . '</div>'
            . '<table class="join"><tr><td>' . $seller . '</td></tr></table>'
            . $meta
            . $billTo
            . $dispatch
            . $tables['items']
            . '<table class="join amounts"><tr><td style="width:50%"><span class="label">Invoice Amount in Words</span><br><strong>' . e($this->amountInWords((float) ($sale['grand_total'] ?? 0))) . '</strong>' . ($tables['saved'] ? '<div class="you-saved">' . $tables['saved'] . '</div>' : '') . '</td><td class="flush" style="width:50%"><table class="sums"><tr><th colspan="2">Amounts</th></tr>' . $tables['amounts'] . '</table></td></tr></table>'
            . $tables['tax']
            . $tables['notes']
            . $footerTable
            . ($proforma ? '' : '<p class="center" style="margin:6px 0;font-size:11px">This is a Computer Generated Invoice</p>')
            . '</body></html>';
    }

    /** An address typed on several lines is printed as one line. */
    /** Tally's Dispatch Details box on a tax invoice: only what was filled in. */
    /**
     * "City - PIN" of the customer for the Bill To block; a part already written in the address is left out.
     */
    private function cityAndPin(array $sale, string $address): string
    {
        $inAddress = fn (string $part): bool => $part !== '' && stripos($address, $part) !== false;
        $city = trim((string) ($sale['customer_city'] ?? ''));
        $pin = trim((string) ($sale['customer_pincode'] ?? ''));

        return implode(' - ', array_filter([$inAddress($city) ? '' : $city, $inAddress($pin) ? '' : $pin], fn ($part) => $part !== ''));
    }

    private function dispatchRows(array $sale): array
    {
        $lr = trim((string) ($sale['lr_rr_no'] ?? ''));
        if ($lr !== '' && !blank($sale['lr_rr_date'] ?? null)) {
            $lr .= ' dt. ' . $this->date($sale['lr_rr_date']);
        }
        $eway = trim((string) ($sale['eway_bill_no'] ?? ''));
        if ($eway !== '') {
            $eway = trim(chunk_split($eway, 4, ' '));
            if (!blank($sale['eway_bill_date'] ?? null)) {
                $eway .= ' dt. ' . $this->date(substr((string) $sale['eway_bill_date'], 0, 10));
            }
        }
        $distance = (int) ($sale['transport_distance_km'] ?? 0);
        $rows = [
            'Delivery Note No(s)' => $sale['delivery_note_no'] ?? null,
            'Dispatch Doc No.' => $sale['dispatch_doc_no'] ?? null,
            'Dispatched through' => $sale['dispatched_through'] ?? null,
            'Destination' => $sale['destination'] ?? null,
            'Carrier Name/Agent' => $sale['carrier_name'] ?? null,
            'Transporter ID' => $sale['transporter_id'] ?? null,
            'Bill of Lading/LR-RR No.' => $lr,
            'Motor Vehicle No.' => $sale['vehicle_no'] ?? null,
            'Distance' => $distance > 0 ? $distance . ' km' : null,
            'e-Way Bill No.' => $eway,
            'e-Way Bill valid until' => !blank($sale['eway_bill_valid_until'] ?? null) ? $this->date(substr((string) $sale['eway_bill_valid_until'], 0, 10)) : null,
        ];

        return array_filter($rows, fn ($value) => trim((string) $value) !== '');
    }

    private function oneLine($text): string
    {
        $parts = array_filter(array_map(fn ($part) => trim($part, " \t,"), preg_split('/[\r\n]+/', (string) $text)));

        return implode(', ', $parts);
    }

    /** Empty when no bank is filled in, so the bill shows no bank box at all. */
    private function bankLines(array $business): array
    {
        $details = array_filter([
            'Name' => $business['bank'] ?? '',
            'Account No.' => $business['account_number'] ?? '',
            'IFSC code' => $business['ifsc'] ?? '',
        ], fn ($value) => trim((string) $value) !== '');
        if (!$details) {
            return [];
        }
        $details['Account holder name'] = ($business['account_holder'] ?? '') ?: ($business['name'] ?? '');

        return array_map(fn ($label, $value) => $label . ' : ' . e($value), array_keys($details), $details);
    }

    private function pdfCss(): string
    {
        return '<style>@page{margin:8mm}body{margin:0;color:#000;font-family:Helvetica,sans-serif;font-size:9px;line-height:1.25}'
            . 'strong,th,.title,.store,.total-row td{font-family:Helvetica,sans-serif;font-weight:bold}'
            . 'table{width:100%;border-collapse:collapse}td,th{padding:3px 4px;border:1px solid #555;vertical-align:top;text-align:left}th{text-align:center}'
            . '.title{padding:4px;border:1px solid #555;text-align:center;font-size:13px}'
            . '.plain td{padding:0 4px 0 0;border:0}.upi{margin-top:4px}.store{font-size:13px;text-transform:uppercase}.party{font-size:10.5px;text-transform:uppercase}.label{font-size:8px;color:#333}'
            . 'td.flush{padding:0}.sums td,.sums th{border-width:0 0 1px 0}.sums tr:last-child td{border-bottom-width:0}.sums td+td{border-left-width:1px}'
            . '.right{text-align:right}.center{text-align:center}.strong{font-weight:bold}.total-row td{background:#f4f4f4}.item-note{color:#333}.you-saved{margin-top:7px;font-size:15px;font-weight:bold}.name{width:28%}.no{width:4%}.join,.items,.tax-summary,.doc-note{margin-top:-1px}.tax-summary .total-row td:first-child{text-align:right}'
            . '.doc-note{padding:4px 6px;border:1px solid #555}.doc-note p{margin:2px 0}tr{page-break-inside:avoid}.footer td{height:66px}</style>';
    }

    /** A logo is written into the PDF itself; the PDF maker does not fetch web addresses. */
    private function embeddedImage(string $path): string
    {
        $path = ltrim(trim($path), '/');
        if ($path === '' || str_contains($path, '..') || preg_match('#^https?://#i', $path)) {
            return '';
        }
        $file = str_starts_with($path, 'images/') || str_starts_with($path, 'uploads/') ? public_path($path) : storage_path('app/public/' . preg_replace('#^storage/#', '', $path));
        $types = ['jpg' => 'jpeg', 'jpeg' => 'jpeg', 'png' => 'png', 'gif' => 'gif'];
        $type = $types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;

        return $type && is_file($file) && filesize($file) < 2000000 ? 'data:image/' . $type . ';base64,' . base64_encode(file_get_contents($file)) : '';
    }

    private function upiQr(array $business, array $sale, bool $proforma): ?array
    {
        $upi = (string) ($business['upi'] ?? '');
        $amount = round((float) ($proforma ? ($sale['grand_total'] ?? 0) : ($sale['balance_amount'] ?? 0)), 2);
        $posted = $proforma || !in_array($sale['status'] ?? 'approved', ['cancelled', 'reversed'], true);
        if (!preg_match('/^[\w.\-]{2,}@[A-Za-z][A-Za-z0-9.]+$/', $upi) || $amount < 1 || !$posted) {
            return null;
        }
        $link = 'upi://pay?pa=' . $upi
            . '&pn=' . rawurlencode(mb_strimwidth((string) $business['name'], 0, 30, ''))
            . '&am=' . number_format($amount, 2, '.', '') . '&cu=INR'
            . '&tn=' . rawurlencode(mb_strimwidth((string) ($sale['invoice_number'] ?? ''), 0, 30, ''));

        try {
            return ['image' => \App\Support\QrCode::dataUri($link), 'amount' => $amount, 'link' => $link];
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function offlinePrintProfile(int $businessId, array $branch): array
    {
        $business = $this->business($businessId, (object) $branch);
        $profile = array_intersect_key($business, array_flip([
            'name', 'gstin', 'state', 'address', 'phone', 'email',
            'show_logo_on_invoice', 'show_logo_on_thermal_receipt', 'thermal_paper_width', 'thermal_footer_text',
            'a4_print_options', 'thermal_print_options',
        ]));
        $profile['thermal_print_options'] = array_map(fn ($value) => (bool) $value, $profile['thermal_print_options']);
        $profile['a4_print_options'] = array_map(fn ($value) => (bool) $value, $profile['a4_print_options']);
        $profile['a4_print_options']['paper_size'] = $business['a4_print_options']['paper_size'];
        $profile['terms'] = $business['configured_terms'];
        $profile['b2b_terms'] = $business['b2b_terms'];
        $profile['logo_data'] = $business['show_logo_on_invoice'] || $business['show_logo_on_thermal_receipt']
            ? $this->embeddedImage($business['logo_path']) : '';

        return $profile;
    }

    private function business(int $businessId, ?object $selectedBranch = null): array
    {
        $company = $businessId && Schema::hasTable('companies') ? DB::table('companies')->where('id', $businessId)->first() : null;
        $branch = $selectedBranch ?? ($businessId && Schema::hasTable('branches') ? DB::table('branches')->where('business_id', $businessId)->where('status', 'active')->orderBy('id')->first() : null);

        $value = fn ($source, string $key, $fallback = '') => $source && property_exists($source, $key) && $source->{$key} !== null ? $source->{$key} : $fallback;

        return [
            // Only what the business has filled in is printed; never a sample name, number or bank.
            'name' => $value($company, 'name'),
            'gstin' => $value($company, 'gstin'),
            'state' => $value($company, 'state') ?: $value($branch, 'state'),
            'address' => $value($branch, 'address') ?: $value($company, 'address'),
            'phone' => $value($company, 'phone'),
            'email' => $value($company, 'email'),
            'bank' => $value($company, 'bank_name'),
            'account_number' => $value($company, 'bank_account_number', ''),
            'ifsc' => $value($company, 'bank_ifsc', ''),
            'account_holder' => $value($company, 'bank_account_holder', $value($company, 'name', '')),
            'terms' => $value($company, 'invoice_terms', "We declare that this invoice shows actual price of the goods described and that particulars are true & correct.\nAll disputes subject to local jurisdiction only."),
            'configured_terms' => $value($company, 'invoice_terms'),
            'b2b_terms' => trim((string) $value($company, 'b2b_invoice_terms', '')),
            'logo_path' => $value($company, 'logo_path', ''),
            'logo_url' => $this->publicFileUrl($value($company, 'logo_path', '')),
            'show_logo_on_invoice' => (bool) $value($company, 'show_logo_on_invoice', true),
            'show_logo_on_thermal_receipt' => (bool) $value($company, 'show_logo_on_thermal_receipt', false),
            'thermal_paper_width' => $value($company, 'thermal_paper_width', '80mm'),
            'thermal_footer_text' => $value($company, 'thermal_footer_text', 'Thank You'),
            'a4_print_options' => $this->printOptions($value($company, 'a4_print_options', null), $this->defaultA4PrintOptions()),
            'thermal_print_options' => $this->printOptions($value($company, 'thermal_print_options', null), $this->defaultThermalPrintOptions()),
            'upi' => trim((string) $value($company, 'upi_id', '')),
        ];
    }

    private function printOptions($stored, array $defaults): array
    {
        if (is_string($stored) && $stored !== '') {
            $stored = json_decode($stored, true);
        }

        return array_merge($defaults, is_array($stored) ? array_intersect_key($stored, $defaults) : []);
    }

    private function defaultA4PrintOptions(): array
    {
        return [
            'paper_size' => 'A4',
            'show_business_info' => true,
            'show_customer_info' => true,
            'show_hsn' => true,
            'show_tax_summary' => true,
            'show_bank_details' => true,
            'show_terms' => true,
            'show_signature' => true,
        ];
    }

    private function defaultThermalPrintOptions(): array
    {
        return [
            'show_business_info' => true,
            'show_gstin' => true,
            'show_customer' => true,
            'show_item_savings' => true,
            'show_tax_breakup' => true,
            'show_payment_details' => true,
        ];
    }

    private function publicFileUrl(?string $path): string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }

        if (preg_match('#^https?://#i', $path) || substr($path, 0, 1) === '/') {
            return $path;
        }

        // public/images (shipped with the code) and public/uploads (uploaded files) are served directly; anything else lives in storage.
        if (str_starts_with(ltrim($path, '/'), 'images/') || str_starts_with(ltrim($path, '/'), 'uploads/')) {
            return asset(ltrim($path, '/'));
        }

        return asset('storage/' . ltrim($path, '/'));
    }

    private function hsnOf(array $item): string
    {
        return (string) (($item['print_hsn'] ?? null) ?: (($item['hsn_code_snapshot'] ?? null) ?: '-'));
    }

    /** What one unit cost the buyer: after the item discount, GST included. */
    private function priceAfterDiscount(array $item): float
    {
        $quantity = (float) ($item['quantity'] ?? 0);

        return $quantity > 0 ? (float) ($item['line_total'] ?? 0) / $quantity : (float) ($item['selling_rate'] ?? 0);
    }

    private function afterBillDiscount(array $items, float $taxable): array
    {
        $before = (float) array_sum(array_column($items, 'taxable_amount'));
        $ratio = $before > 0 ? $taxable / $before : 1;

        return array_map(fn (array $item) => array_merge($item, [
            'taxable_amount' => round($item['taxable_amount'] * $ratio, 2),
            'line_total' => round($item['line_total'] * $ratio, 2),
        ]), $items);
    }

    private function salesHsnTaxRows(array $sale, bool $withTaxable = true): string
    {
        $money = fn ($value): string => 'Rs. ' . number_format((float) $value, 2);
        $interstate = ($sale['tax_type'] ?? 'intrastate') === 'interstate';
        // Sales have saved line components. Proformas can still supply their own summary lines.
        $saleItems = $sale['items'] ?? [];
        $savedComponents = !isset($sale['document_title']) && isset($saleItems[0]['cgst_amount']);
        $source = $savedComponents ? $saleItems : ($sale['tax_summary_items'] ?? $saleItems);
        $groups = collect($source)->groupBy(fn ($item) => $this->hsnOf($item) . '|' . (float) ($item['gst_rate'] ?? 0));
        $fields = ['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'cess_amount'];
        $before = $seen = $allocated = array_fill_keys($fields, 0.0);
        if ($savedComponents) {
            foreach ($fields as $field) {
                $before[$field] = array_sum(array_column($source, $field));
            }
        }
        $rows = [];

        foreach ($groups as $items) {
            $hsn = $this->hsnOf($items->first());
            $rate = (float) $items->avg(fn ($item) => (float) ($item['gst_rate'] ?? 0));
            $taxable = $items->sum(fn ($item) => (float) ($item['taxable_amount'] ?? 0));
            $tax = $items->sum(fn ($item) => max(0, (float) ($item['line_total'] ?? 0) - (float) ($item['taxable_amount'] ?? 0)));
            $cgst = round(round($tax / 2, 6), 2);
            $sgst = round(round($tax, 2) - $cgst, 2);
            $igst = $tax;
            if ($savedComponents) {
                $amounts = [];
                // Cumulative rounding distributes a voucher discount without losing paise across HSN rows.
                foreach ($fields as $field) {
                    $seen[$field] += $items->sum($field);
                    $target = $before[$field] > 0
                        ? round($seen[$field] / $before[$field] * (float) $sale[$field], 2)
                        : 0.0;
                    $amounts[$field] = round($target - $allocated[$field], 2);
                    $allocated[$field] = $target;
                }
                $taxable = $amounts['taxable_amount'];
                $cgst = $amounts['cgst_amount'];
                $sgst = $amounts['sgst_amount'];
                $igst = $amounts['igst_amount'];
                $tax = $cgst + $sgst + $igst + $amounts['cess_amount'];
            }
            $half = fn (float $amount): string => '<td class="center">' . $this->percent($rate / 2) . '</td><td class="right">' . $money($amount) . '</td>';
            $parts = $interstate
                ? '<td class="center">' . $this->percent($rate) . '</td><td class="right">' . $money($igst) . '</td>'
                : $half($cgst) . $half($sgst);

            $rows[] = '<tr><td>' . e($hsn) . '</td>' . ($withTaxable ? '<td class="right">' . $money($taxable) . '</td>' : '') . $parts . '<td class="right">' . $money($tax) . '</td></tr>';
        }

        return implode('', $rows);
    }

    private function salesTaxRows(array $sale): string
    {
        $money = fn ($value): string => 'Rs. ' . number_format((float) $value, 2);
        $groups = collect($sale['items'] ?? [])->groupBy(fn ($item) => number_format((float) ($item['gst_rate'] ?? 0), 2));
        $rows = [];

        foreach ($groups as $rate => $items) {
            $taxable = $items->sum(fn ($item) => (float) ($item['taxable_amount'] ?? 0));
            $tax = $items->sum(fn ($item) => max(0, (float) ($item['line_total'] ?? 0) - (float) ($item['taxable_amount'] ?? 0)));

            if (($sale['tax_type'] ?? 'intrastate') === 'interstate') {
                $rows[] = '<tr><td>IGST</td><td class="center">' . $rate . '%</td><td class="right">' . $money($taxable) . '</td><td class="right">' . $money($tax) . '</td></tr>';
                continue;
            }

            $halfRate = number_format(((float) $rate) / 2, 2);
            $rows[] = '<tr><td>CGST</td><td class="center">' . $halfRate . '%</td><td class="right">' . $money($taxable) . '</td><td class="right">' . $money($tax / 2) . '</td></tr>';
            $rows[] = '<tr><td>SGST</td><td class="center">' . $halfRate . '%</td><td class="right">' . $money($taxable) . '</td><td class="right">' . $money($tax / 2) . '</td></tr>';
        }

        return implode('', $rows);
    }

    private function invoiceTypeLabel(string $type, bool $withoutGstin): string
    {
        if ($type === 'bill_of_supply') {
            return 'Bill of Supply';
        }

        return $withoutGstin ? 'B2C (Without GSTIN)' : 'B2B (With GSTIN)';
    }

    private function date(?string $date): string
    {
        return $date ? date('d-m-Y', strtotime($date)) : '-';
    }

    private function dateTime(?string $dateTime, ?string $fallbackDate = null): string
    {
        if ($dateTime) {
            return date('d-m-Y h:i A', strtotime($dateTime));
        }

        return $this->date($fallbackDate);
    }

    private function invoiceItems(array $sale): array
    {
        return array_map(static function (array $item): array {
            $pack = $item['pack_snapshot'] ?? null;
            if ($pack) {
                $item['product'] .= ' (' . $pack['label'] . ')';
                $item['quantity'] = $pack['count'];
                $item['unit'] = 'Pack';
                $item['selling_rate'] = $pack['price'];
            }

            return $item;
        }, collect($sale['items'] ?? [])->all());
    }

    private function qty($value): string
    {
        $number = (float) $value;

        return rtrim(rtrim(number_format($number, 3), '0'), '.');
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.') . '%';
    }

    private function amountInWords(float $amount): string
    {
        $whole = (int) round($amount);

        return 'Rupees ' . $this->numberWords($whole) . ' Only';
    }

    private function salesInvoiceFilename(array $sale): string
    {
        $number = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($sale['invoice_number'] ?? 'invoice')) ?: 'invoice';

        return $number . '.pdf';
    }

    private function numberWords(int $number): string
    {
        if ($number === 0) {
            return 'Zero';
        }

        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $parts = [];

        foreach ([10000000 => 'Crore', 100000 => 'Lakh', 1000 => 'Thousand', 100 => 'Hundred'] as $value => $label) {
            if ($number >= $value) {
                $parts[] = $this->numberWords((int) floor($number / $value)) . ' ' . $label;
                $number %= $value;
            }
        }

        if ($number > 0) {
            $parts[] = $number < 20 ? $ones[$number] : trim($tens[(int) floor($number / 10)] . ' ' . $ones[$number % 10]);
        }

        return implode(' ', $parts);
    }

    /** The same invoice fitted to half the page. Phones keep the stacked screen layout. */
    private function a5Css(): string
    {
        return '<style>@page{size:A5 portrait;margin:5mm}@media print,(min-width:821px){'
            . 'body{font-size:8.5px}.invoice-page{width:138mm;min-height:0}.title{font-size:11px;padding:2px 0}'
            . '.seller{padding:3px 4px}.seller-logo{height:20mm;max-width:70mm;margin-bottom:2px}.seller h2{font-size:12px;margin-bottom:1px}.seller p,.bill-to p,.footer-grid p{margin:1px 0}'
            . '.meta div{min-height:0;padding:2px 4px}.meta span,.bill-to>span,.amount-row span{font-size:7.5px}.bill-to{min-height:0;padding:3px 4px}.bill-to h3{margin:2px 0;font-size:9px}'
            . '.items th,.items td,.amount-row td,.amount-row th,.tax-summary th,.tax-summary td{padding:2px}.items strong{font-size:8.5px}.items,.tax-summary{font-size:8px}'
            . '.amount-row{grid-template-columns:1fr 1fr}.amount-row>div{min-height:0;padding:3px 4px;border-right:1px solid #555}.you-saved{font-size:13px;margin-top:4px}'
            . '.footer-grid{grid-template-columns:1fr 1fr 1fr}.footer-grid>div{min-height:0;padding:3px 4px;border-right:1px solid #555}.footer-grid>div:last-child{border-right:0}.footer-grid h4{font-size:8px;margin-bottom:2px}.signature p{margin-bottom:14px}'
            . '.upi img{width:18mm;height:18mm}.upi{flex-wrap:wrap}.upi div{font-size:8px}.invoice-page>p.center{font-size:8px!important;margin:3px 0!important}}'
            . '@media print{html,body{width:138mm}}</style>';
    }

    private function a5PdfCss(): string
    {
        return '<style>@page{margin:5mm}body{font-size:7.5px}td,th{padding:2px}.title{font-size:10px;padding:2px}.store{font-size:11px}.party{font-size:8.5px}.label{font-size:7px}.you-saved{font-size:12px}.footer td{height:50px}</style>';
    }

    private function invoiceCss(): string
    {
        return '<style>
.you-saved{margin:8px 0 0;font-size:17px;font-weight:900;line-height:1.25}.item-note{font-weight:400;color:#333}.upi{display:flex;align-items:center;gap:6px;margin-top:4px}.upi img{width:24mm;height:24mm;flex:0 0 auto}.upi div{font-size:9.5px;overflow-wrap:anywhere}.doc-note{padding:4px 8px;border:1px solid #555;border-top:0}.doc-note p{margin:2px 0}
@page{size:A4 portrait;margin:5mm}*{box-sizing:border-box}body{margin:0;background:#f3f4f6;color:#000;font-family:Arial,Helvetica,sans-serif;font-size:10.5px;line-height:1.18}.action-bar{position:sticky;top:0;text-align:center;padding:10px;background:#f3f4f6}.action-bar button{min-height:36px;padding:7px 14px;border:1px solid #111;background:#fff;color:#111;font-weight:700;cursor:pointer}.invoice-page{width:198mm;min-height:281mm;margin:0 auto;background:#fff}.title{margin:0;padding:4px 0;border:1px solid #555;border-bottom:0;text-align:center;font-size:13px;font-weight:800}.invoice-head{border:1px solid #555}.seller{padding:8px 6px;text-align:center;border-bottom:1px solid #555}.seller-logo{display:block;margin:0 auto 5px;max-width:90mm;height:32mm;object-fit:contain}.seller h2{margin:0 0 3px;font-size:15px;text-transform:uppercase}.seller p,.bill-to p,.footer-grid p{margin:2px 0}.meta{display:grid;grid-auto-flow:column;grid-auto-columns:1fr}.meta div{min-height:27px;padding:5px;border-right:1px solid #555}.meta div:last-child{border-right:0}.meta span,.bill-to>span,.amount-row span{display:block;font-size:9px}.meta strong{display:block;margin-top:1px}.bill-to{min-height:72px;padding:5px;border:1px solid #555;border-top:0}.dispatch{padding:5px;border:1px solid #555;border-top:0}.dispatch>span{display:block;margin-bottom:3px;font-size:9px;font-weight:800}.dispatch-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:3px 8px}.dispatch-grid small{display:block;font-size:8.5px;color:#333}.dispatch-grid strong{display:block;overflow-wrap:anywhere}.bill-to h3{margin:5px 0;font-size:11px;text-transform:uppercase}.items,.amount-row table,.tax-summary{width:100%;border-collapse:collapse}.items th,.items td,.amount-row td,.amount-row th,.tax-summary th,.tax-summary td{padding:4px;border:1px solid #555;vertical-align:top}.items th,.tax-summary th{font-weight:800}.items strong{font-size:10.5px}.right{text-align:right}.center{text-align:center}.strong,.total-row td{font-weight:800}.total-row td{background:#fafafa}.amount-row{display:grid;grid-template-columns:1fr 1fr;border-left:1px solid #555;border-right:1px solid #555}.amount-row>div{min-height:70px;padding:6px;border-right:1px solid #555}.amount-row table th,.amount-row table td{border-top:0;border-right:0}.amount-row table tr:last-child td{border-bottom:0}.tax-summary th{text-align:center}.tax-summary .total-row td:first-child{text-align:right}.footer-grid{display:grid;grid-template-columns:1fr 1fr 1fr;border:1px solid #555;border-top:0}.footer-grid>div{min-height:76px;padding:6px;border-right:1px solid #555}.footer-grid>div:last-child{border-right:0}.footer-grid h4{margin:0 0 5px;font-size:10px}.signature{text-align:center}.signature p{margin-bottom:30px}.signature strong{display:block}.invoice-page table{page-break-inside:auto}.invoice-page tr{page-break-inside:avoid;page-break-after:auto}@media screen and (max-width:820px){body{background:#fff}.invoice-page{width:100%;min-height:auto}.amount-row,.footer-grid{grid-template-columns:1fr}.amount-row>div,.footer-grid>div{border-right:0}.items,.tax-summary{font-size:10px}}@media print{html,body{width:200mm;min-height:0;background:#fff}.no-print{display:none}.invoice-page{width:190mm;min-height:0;height:auto;margin:0;break-after:avoid;page-break-after:avoid}.title{padding:3px 0}.seller{padding:5px 6px}.seller-logo{height:29mm}.bill-to{min-height:64px}.amount-row>div{min-height:62px}.footer-grid>div{min-height:68px}.signature p{margin-bottom:22px}}</style>';
    }
}
