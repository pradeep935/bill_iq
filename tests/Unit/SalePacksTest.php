<?php

namespace Tests\Unit;

use App\Support\SalePacks;
use PHPUnit\Framework\TestCase;

class SalePacksTest extends TestCase
{
    public function test_a_packing_row_keeps_its_own_mrp(): void
    {
        $packs = SalePacks::clean([
            ['quantity' => '0.5', 'label' => '500 g', 'rate' => '', 'mrp' => '150', 'pack_cost' => '48.25'],
            ['quantity' => '0.25', 'rate' => '130', 'mrp' => ''],
            ['quantity' => '0', 'mrp' => '10'],
        ]);

        $this->assertSame([0.25, 0.5], array_column($packs, 'quantity'));
        $this->assertArrayNotHasKey('mrp', $packs[0]);
        $this->assertArrayNotHasKey('pack_cost', $packs[0]);
        $this->assertSame(48.25, SalePacks::clean(json_encode($packs))[1]['pack_cost']);
        $this->assertSame(150.0, $packs[1]['mrp']);
        $this->assertSame([130.0, null], array_column($packs, 'rate'));
    }

    public function test_fixed_pack_and_legacy_rate_can_share_a_conversion_quantity(): void
    {
        $this->assertSame([
            ['quantity' => 0.5, 'label' => 'Loose', 'rate' => 215.0],
            ['quantity' => 0.5, 'label' => '500 ml', 'rate' => null, 'pack_price' => 215.0, 'pack_cost' => 0.0],
            ['quantity' => 1.0, 'label' => '1 L', 'rate' => null, 'pack_price' => 400.0],
        ], SalePacks::clean([
            ['quantity' => 0.5, 'label' => 'Loose', 'rate' => 215],
            ['quantity' => 0.5, 'label' => '500 ml', 'pack_price' => 215, 'pack_cost' => 0],
            ['quantity' => 1, 'label' => '1 L', 'pack_price' => 400],
        ]));
    }
}
