<?php

namespace Tests\Unit;

use App\Support\SalePacks;
use PHPUnit\Framework\TestCase;

class SalePacksTest extends TestCase
{
    public function test_a_packing_row_keeps_its_own_mrp(): void
    {
        $packs = SalePacks::clean([
            ['quantity' => '0.5', 'label' => '500 g', 'rate' => '', 'mrp' => '150'],
            ['quantity' => '0.25', 'rate' => '130', 'mrp' => ''],
            ['quantity' => '0', 'mrp' => '10'],
        ]);

        $this->assertSame([0.25, 0.5], array_column($packs, 'quantity'));
        $this->assertArrayNotHasKey('mrp', $packs[0]);
        $this->assertSame(150.0, $packs[1]['mrp']);
        $this->assertSame([130.0, null], array_column($packs, 'rate'));
    }
}
