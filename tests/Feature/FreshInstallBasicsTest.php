<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class FreshInstallBasicsTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_a_fresh_database_has_supplier_email_and_the_state_list(): void
    {
        $this->assertTrue(Schema::hasColumn('suppliers', 'email'));
        $this->assertTrue(Schema::hasTable('cities'));
        $this->assertSame(36, DB::table('states')->count());
        $this->assertSame('Karnataka', DB::table('states')->where('code', 'KA')->value('name'));
    }

    public function test_financial_year_can_be_created_once_and_only_by_those_who_open_accounts(): void
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $admin = $this->createAccessibleUser($businessId, ['role_id' => 2]);
        $sales = $this->createAccessibleUser($businessId, ['role_id' => 4]);

        $this->actingAs($sales)->postJson('/app/accounting/financial-years')->assertForbidden();

        $this->actingAs($admin)->postJson('/app/accounting/financial-years')->assertOk()->assertJson(['created' => true]);
        $this->actingAs($admin)->postJson('/app/accounting/financial-years')->assertOk()->assertJson(['created' => false]);
        $this->assertSame(1, DB::table('accounting_periods')->where('business_id', $businessId)->count());

        $row = DB::table('accounting_periods')->where('business_id', $businessId)->first();
        $this->assertTrue($row->start_date <= now()->toDateString() && $row->end_date >= now()->toDateString());
        $this->assertSame('open', $row->status);

        $this->actingAs($admin)->getJson('/app/accounting/references')->assertOk()->assertJsonPath('periods.0.financial_year', $row->financial_year);
    }
}
