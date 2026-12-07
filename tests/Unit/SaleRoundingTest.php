<?php

namespace Tests\Unit;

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
}
