<?php

namespace Tests\Unit;

use App\Services\InvoiceDocumentRenderer;
use App\Services\SalesCalculationService;
use PHPUnit\Framework\TestCase;

class SaleRoundingTest extends TestCase
{
    /** The billing screens round the same way (resources/js/Support/saleTotals.js). */
    public function test_half_paise_on_loose_weight_round_up(): void
    {
        $calc = new SalesCalculationService();

        $this->assertSame(56.48, $calc->calculateLineSubtotal(['quantity' => 1.255, 'selling_rate' => 45]));
        $this->assertSame(64.29, $calc->calculateLineSubtotal(['quantity' => 0.5, 'selling_rate' => 128.57]));

        $totals = $calc->calculateVoucherTotals(['tax_type' => 'intrastate', 'invoice_type' => 'tax_invoice',
            'items' => [['quantity' => 0.5, 'selling_rate' => 128.57, 'gst_rate' => 5]], 'payments' => []]);

        $this->assertSame(68.0, (float) $totals['grand_total']);
    }

    public function test_fixed_pack_price_uses_count_and_inclusive_gst_uses_the_pack_amount(): void
    {
        $calculator = new SalesCalculationService();
        $half = ['quantity' => 0.5, 'selling_rate' => 430, 'gst_rate' => 5, 'tax_inclusive' => true,
            'pack_snapshot' => ['factor' => 0.5, 'count' => 1, 'price' => 215]];
        $litre = ['quantity' => 1, 'selling_rate' => 400, 'gst_rate' => 5, 'tax_inclusive' => true,
            'pack_snapshot' => ['factor' => 1, 'count' => 1, 'price' => 400]];

        $totals = $calculator->calculateVoucherTotals(['items' => [$half, $litre], 'tax_type' => 'intrastate', 'invoice_type' => 'retail_invoice']);
        $this->assertSame(615.0, $totals['subtotal']);
        $this->assertSame(585.71, $totals['taxable_amount']);
        $this->assertEqualsWithDelta(29.29, $totals['cgst_amount'] + $totals['sgst_amount'], 0.00001);
        $this->assertSame(615.0, $totals['grand_total']);

        $half['pack_snapshot']['count'] = 2;
        $half['quantity'] = 1;
        $this->assertSame(430.0, $calculator->calculateLineSubtotal($half));
    }

    public function test_exclusive_pack_total_discounts_exact_pack_price_before_gst(): void
    {
        $calculator = new SalesCalculationService();
        $line = $calculator->calculateLineTax([
            'quantity' => 10,
            'selling_rate' => 1.01,
            'gst_rate' => 5,
            'tax_inclusive' => false,
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'pack_snapshot' => ['factor' => 10, 'count' => 1, 'price' => 10.07],
        ], 'interstate');
        $this->assertSame(10.07, $line['gross_amount']);
        $this->assertSame(1.01, $line['discount_amount']);
        $this->assertSame(9.06, $line['taxable_amount']);
        $this->assertSame(0.45, $line['igst_amount']);
        $this->assertSame(9.51, $line['line_total']);
    }

    public function test_invoice_print_uses_saved_pack_quantity_price_and_gst_components(): void
    {
        $items = array_fill(0, 2, [
            'product' => 'Groundnut Oil', 'quantity' => 0.5, 'selling_rate' => 800,
            'pack_snapshot' => ['factor' => 0.5, 'count' => 1, 'price' => 400, 'label' => '500 ml'],
            'gst_rate' => 5, 'taxable_amount' => 380.95, 'line_total' => 400,
            'cgst_amount' => 9.53, 'sgst_amount' => 9.52, 'igst_amount' => 0, 'cess_amount' => 0,
        ]);
        $html = (new InvoiceDocumentRenderer())->renderSalesInvoice([
            'billing_address' => null, 'shipping_address' => null, 'customer' => null,
            'customer_mobile' => null, 'customer_gstin' => null,
            'invoice_number' => 'TEST-1', 'tax_type' => 'intrastate', 'grand_total' => 800, 'items' => $items,
            'taxable_amount' => 761.90, 'cgst_amount' => 19.06, 'sgst_amount' => 19.04, 'igst_amount' => 0, 'cess_amount' => 0,
        ]);

        $this->assertStringContainsString('Groundnut Oil (500 ml)', $html);
        $this->assertStringContainsString('<td class="right">1</td><td class="right">Pack</td>', $html);
        $this->assertStringContainsString('Rs. 400.00', $html);
        $this->assertStringContainsString('Rs. 19.06', $html);
        $this->assertStringContainsString('Rs. 19.04', $html);
    }
}
