<?php

namespace Tests\Feature;

use App\Services\InvoiceDocumentRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class B2cInvoicePrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_buyer_without_gstin_sees_mrp_and_discounted_price_with_gst_by_hsn_below(): void
    {
        $html = app(InvoiceDocumentRenderer::class)->renderSalesInvoice($this->sale());

        $this->assertStringContainsString('<th>Unit</th><th>MRP</th><th>Discounted Price</th><th>Amount</th>', $html);
        // 2 units with MRP 120, charged 210 in all: 105 each.
        $this->assertStringContainsString('<td class="right">Rs. 120.00</td><td class="right">Rs. 105.00</td><td class="right">Rs. 210.00</td>', $html);
        $this->assertStringContainsString('<td class="right">-</td><td class="right">Rs. 118.00</td>', $html);
        // Same HSN at two rates gives two rows.
        $this->assertStringContainsString('<tr><td>1701</td><td class="center">2.5%</td><td class="right">Rs. 5.00</td>', $html);
        $this->assertStringContainsString('<tr><td>1701</td><td class="center">9%</td><td class="right">Rs. 9.00</td>', $html);
        // A buyer without GSTIN is not shown taxable amounts; MRP 120 charged 105, twice, is 30 saved.
        $this->assertStringNotContainsString('Taxable amount', $html);
        $this->assertStringContainsString('<p class="you-saved">You have saved Rs. 30.00</p>', $html);
        $this->assertStringNotContainsString('Price / Unit', $html);
    }

    public function test_bill_discount_adds_up_and_a_gstin_buyer_keeps_the_old_columns(): void
    {
        $sale = $this->sale();
        // 10% bill discount on taxable 300: taxable 270, tax 25.20, total 295.20 rounded to 295.
        $sale = array_merge($sale, ['voucher_discount_amount' => 30, 'taxable_amount' => 270, 'cgst_amount' => 12.6, 'sgst_amount' => 12.6, 'round_off' => -0.2, 'grand_total' => 295]);
        $html = app(InvoiceDocumentRenderer::class)->renderSalesInvoice($sale);

        $this->assertStringContainsString('<tr><td>Sub Total</td><td class="right">Rs. 328.00</td></tr><tr><td>Bill Discount</td><td class="right">Rs. -32.80</td></tr>', $html);
        $this->assertStringContainsString('<td class="center">2.5%</td><td class="right">Rs. 4.50</td>', $html);

        $b2b = app(InvoiceDocumentRenderer::class)->renderSalesInvoice(array_merge($this->sale(), ['customer_gstin' => '05AAAAA0000A1Z5']));
        $this->assertStringContainsString('<th>Price / Unit</th><th>GST</th><th>Amount</th>', $b2b);
        $this->assertStringNotContainsString('<th>MRP</th>', $b2b);
        $this->assertStringContainsString('<th rowspan="2">Taxable amount</th>', $b2b);
        $this->assertStringNotContainsString('You have saved', $b2b);
    }

    public function test_the_receipt_shows_mrp_price_savings_and_gst_by_hsn(): void
    {
        $html = app(InvoiceDocumentRenderer::class)->renderThermalReceipt($this->sale() + ['payments' => []]);

        $this->assertStringContainsString('2 x 105.00', $html);
        $this->assertStringContainsString('MRP 120.00 | Price 105.00 | Saved 30.00', $html);
        $this->assertStringContainsString('You saved Rs. 30.00', $html);
        $this->assertStringContainsString('<span>HSN 1701 @5%</span>', $html);
        $this->assertStringContainsString('<span>GST</span><strong>18.00</strong>', $html);
        $this->assertStringNotContainsString('<span>Taxable', $html);
        $this->assertStringContainsString('<span>Subtotal</span><strong>328.00</strong>', $html);

        $b2b = app(InvoiceDocumentRenderer::class)->renderThermalReceipt(array_merge($this->sale(), ['customer_gstin' => '05AAAAA0000A1Z5', 'payments' => []]));
        $this->assertStringContainsString('2 x 100.00', $b2b);
        $this->assertStringNotContainsString('HSN 1701', $b2b);
    }

    public function test_the_pdf_is_laid_out_with_tables_and_still_carries_the_same_bill(): void
    {
        $renderer = app(InvoiceDocumentRenderer::class);
        $html = $renderer->renderSalesInvoice($this->sale(), true, true);

        $this->assertStringNotContainsString('display:grid', $html);
        $this->assertStringNotContainsString('display:flex', $html);
        $this->assertStringNotContainsString('Print / Save PDF', $html);
        foreach (['You have saved Rs. 30.00', '<th>MRP</th><th>Discounted Price</th>', 'Rupees Three Hundred Twenty Eight Only', '<td>1701</td>', 'Authorized Signatory', 'INV-1'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringStartsWith('%PDF', $renderer->salesInvoicePdf($this->sale())->getContent());
        $this->assertStringContainsString('Print / Save PDF', $renderer->renderSalesInvoice($this->sale()));
    }

    private function sale(): array
    {
        $line = fn (array $values) => array_merge(['product' => 'Sugar', 'unit' => 'PCS', 'print_hsn' => '1701', 'remarks' => null], $values);

        return [
            'business_id' => 0, 'invoice_number' => 'INV-1', 'invoice_date' => '2026-11-29', 'customer' => 'Walk-in', 'customer_mobile' => null,
            'customer_gstin' => null, 'billing_address' => null, 'shipping_address' => null, 'tax_type' => 'intrastate', 'terms_and_conditions' => null,
            'subtotal' => 300, 'taxable_amount' => 300, 'cgst_amount' => 14, 'sgst_amount' => 14, 'grand_total' => 328, 'paid_amount' => 328, 'balance_amount' => 0,
            'items' => [
                $line(['quantity' => 2, 'selling_rate' => 100, 'print_mrp' => 120, 'gst_rate' => 5, 'taxable_amount' => 200, 'line_total' => 210]),
                $line(['quantity' => 1, 'selling_rate' => 100, 'print_mrp' => null, 'gst_rate' => 18, 'taxable_amount' => 100, 'line_total' => 118]),
            ],
        ];
    }
}
