<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PurchaseDateTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_year_typed_as_two_digits_is_refused_with_a_clear_message(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Date Test']);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $bill = [
            'supplier_id' => 1, 'purchase_date' => '0026-10-25', 'purchase_type' => 'credit', 'tax_type' => 'exempt',
            'status' => 'draft', 'items' => [['product_id' => 1, 'quantity' => 1, 'purchase_rate' => 10]],
        ];

        $this->postJson('/app/purchase/bills', $bill)->assertStatus(422)
            ->assertJsonPath('errors.purchase_date.0', 'Purchase Date has a wrong year. Write the full year, for example 2026.');
        $this->assertSame(0, DB::table('purchase_vouchers')->count());
    }
}
