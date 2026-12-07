<?php

namespace Tests\Unit;

use App\Services\SalesCalculationService;
use Tests\TestCase;

class LineDiscountTest extends TestCase
{
    public function test_a_line_discount_without_a_type_is_a_rupee_discount_like_on_the_pos_screen(): void
    {
        $totals = (new SalesCalculationService())->calculateVoucherTotals([
            'tax_type' => 'intrastate',
            'invoice_type' => 'tax_invoice',
            'items' => [
                ['quantity' => 1, 'selling_rate' => 45, 'gst_rate' => 0],
                ['quantity' => 1, 'selling_rate' => 76.2, 'gst_rate' => 5],
                ['quantity' => 1, 'selling_rate' => 80.95, 'gst_rate' => 5, 'discount_type' => null, 'discount_value' => 10],
            ],
        ]);

        $this->assertSame(10.0, (float) $totals['item_discount_amount']);
        $this->assertSame(200.0, (float) $totals['grand_total']);
    }
}
