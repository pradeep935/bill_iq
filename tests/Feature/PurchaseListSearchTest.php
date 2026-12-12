<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PurchaseListSearchTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    private function signIn(): int
    {
        $id = DB::table('companies')->insertGetId(['name' => 'Search Test']);
        $this->actingAs($this->createAccessibleUser($id))->withSession(['business_id' => $id]);

        return $id;
    }

    private function bill(int $business, int $supplier, string $number, string $supplierBill): void
    {
        $branch = DB::table('branches')->where('business_id', $business)->value('id')
            ?? DB::table('branches')->insertGetId(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->where('business_id', $business)->value('id')
            ?? DB::table('warehouses')->insertGetId(['business_id' => $business, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'S', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('purchase_vouchers')->insert([
            'business_id' => $business, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'supplier_id' => $supplier,
            'voucher_number' => $number, 'supplier_invoice_number' => $supplierBill, 'purchase_date' => '2026-09-06',
            'purchase_type' => 'credit', 'tax_type' => 'exempt', 'status' => 'approved', 'grand_total' => 100,
            'balance_amount' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_purchase_search_box_finds_bills_by_supplier_name_too(): void
    {
        $business = $this->signIn();
        $global = DB::table('suppliers')->insertGetId(['business_id' => $business, 'name' => 'GLOBAL TRADE LINKERS', 'supplier_name' => 'GLOBAL TRADE LINKERS', 'mobile' => '9811122233', 'status' => 'active']);
        $other = DB::table('suppliers')->insertGetId(['business_id' => $business, 'name' => 'Ashu Saini', 'supplier_name' => 'Ashu Saini', 'status' => 'active']);
        $this->bill($business, $global, 'PUR-1', 'GTL/25');
        $this->bill($business, $global, 'PUR-2', 'GTL/26');
        $this->bill($business, $other, 'PUR-3', 'AS/1');

        $numbers = fn (string $q) => collect($this->getJson('/app/purchase/bills/list?'.http_build_query(['q' => $q]))->assertOk()->json('purchases'))
            ->pluck('voucher_number')->sort()->values()->all();

        $this->assertSame(['PUR-1', 'PUR-2'], $numbers('global trade'));
        $this->assertSame(['PUR-1', 'PUR-2'], $numbers('9811122233'));
        $this->assertSame(['PUR-3'], $numbers('Ashu'));
        $this->assertSame(['PUR-3'], $numbers('PUR-3'));
        $this->assertSame(['PUR-1'], $numbers('GTL/25'));
        $this->assertSame([], $numbers('nobody'));
        // The supplier filter still works on its own.
        $this->assertSame(['PUR-1', 'PUR-2'], collect($this->getJson('/app/purchase/bills/list?supplier_id='.$global)->json('purchases'))->pluck('voucher_number')->sort()->values()->all());
    }
}
