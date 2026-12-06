<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A brand-new company's first bill must show up as revenue in Reports, with no manual mapping step. */
class NewCompanyFinancialStatementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_sale_shows_revenue_and_profit_in_reports(): void
    {
        $biz = DB::table('companies')->insertGetId(['name' => 'New Co', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $branch = DB::table('branches')->insertGetId(['business_id' => $biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $wh = DB::table('warehouses')->insertGetId(['business_id' => $biz, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $p = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Atta', 'sku' => 'ATTA', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $biz]);

        $this->postJson('/app/inventory/opening-stock', ['branch_id' => $branch, 'warehouse_id' => $wh, 'opening_date' => date('Y-m-d'), 'status' => 'posted',
            'items' => [['product_id' => $p->id, 'quantity' => 10, 'purchase_cost' => 50]]])->assertCreated();
        $this->postJson('/app/sales/invoices', ['branch_id' => $branch, 'warehouse_id' => $wh, 'invoice_date' => date('Y-m-d'), 'sale_type' => 'cash',
            'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => [['product_id' => $p->id, 'quantity' => 2, 'selling_rate' => 100, 'gst_rate' => 5]]])->assertCreated();

        $pl = app(FinancialReportService::class)->getProfitAndLoss([]);
        $revenue = collect($pl['sections'])->firstWhere('section', 'Sales Revenue')['total'] ?? 0;
        $this->assertEqualsWithDelta(200.0, $revenue, 0.01);
        $this->assertGreaterThan(0, $pl['gross_profit']);
        $this->assertSame(0, DB::table('accounts')->where('business_id', $biz)->whereNull('financial_statement_section')->count());

        // Running it again changes nothing.
        $before = DB::table('accounts')->where('business_id', $biz)->pluck('financial_statement_section', 'id')->all();
        app(FinancialReportService::class)->getProfitAndLoss([]);
        $this->assertSame($before, DB::table('accounts')->where('business_id', $biz)->pluck('financial_statement_section', 'id')->all());
    }
}
