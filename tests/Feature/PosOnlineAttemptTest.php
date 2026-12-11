<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PosOnlineAttemptTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    public function test_online_checkout_maps_uuid_once_and_flag_disabled_uses_normal_posting(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop']);
        $user = $this->createAccessibleUser($business);
        $salesperson = $this->createAccessibleUser($business);
        $this->actingAs($user)->withSession(['business_id' => $business]);
        $branch = Branch::query()->create(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active']);
        $warehouse = Warehouse::query()->create(['business_id' => $business, 'branch_id' => $branch->id, 'name' => 'Store', 'code' => 'W', 'status' => 'active']);
        $item = Product::query()->create([
            'business_id' => $business, 'company_id' => $business, 'sku' => 'SERVICE', 'name' => 'Service',
            'product_type' => 'service', 'item_type' => 'non_stock', 'status' => 'active', 'selling_price' => 100,
        ]);
        $cash = PaymentMethod::query()->create(['business_id' => $business, 'name' => 'Cash', 'type' => 'cash', 'status' => 'active']);
        $data = [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'invoice_date' => now()->toDateString(),
            'sale_type' => 'cash', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'salesperson_id' => $salesperson->id,
            'items' => [['product_id' => $item->id, 'quantity' => 1, 'selling_rate' => 100, 'gst_rate' => 0]],
            'payments' => [['payment_method_id' => $cash->id, 'amount' => 100]],
        ];
        $headers = [
            'X-BillIQ-Transaction' => (string) Str::uuid(),
            'X-BillIQ-Business' => $business, 'X-BillIQ-Operator' => $user->id,
        ];
        $endpoint = '/app/sales/invoices';
        config(['pos.offline_enabled' => true]);
        $id = $this->postJson($endpoint, $data, $headers)->assertCreated()->assertJsonPath('sale.status', 'approved')->json('sale.id');
        $this->postJson($endpoint, $data, $headers)->assertCreated()->assertJsonPath('sale.id', $id);
        $this->postJson($endpoint, $data + ['remarks' => 'Changed'], $headers)->assertConflict();
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->assertDatabaseCount('sales_payments', 1);
        $this->assertDatabaseHas('pos_online_attempts', ['transaction_uuid' => $headers['X-BillIQ-Transaction'], 'sales_voucher_id' => $id]);

        config(['pos.offline_enabled' => false]);
        $this->postJson($endpoint, $data, $headers)->assertCreated()->assertJsonPath('sale.id', $id);
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->postJson($endpoint, $data)->assertCreated()->assertJsonPath('sale.status', 'approved');
        $this->assertDatabaseCount('sales_vouchers', 2);
        $this->assertDatabaseCount('pos_online_attempts', 1);
        $this->assertDatabaseHas('sales_vouchers', ['id' => $id, 'salesperson_id' => $salesperson->id]);
    }
}
