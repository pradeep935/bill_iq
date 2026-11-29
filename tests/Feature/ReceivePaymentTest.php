<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class ReceivePaymentTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_sales_and_admin_logins_receive_money_on_a_bill_and_others_cannot(): void
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $users = [];
        foreach ([1, 2, 3, 4, 5] as $role) {
            $users[$role] = $this->createAccessibleUser($businessId, ['role_id' => $role]);
        }
        $branch = DB::table('branches')->insertGetId(['business_id' => $businessId, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $warehouse = DB::table('warehouses')->insertGetId(['business_id' => $businessId, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $customer = DB::table('customers')->insertGetId(['company_id' => $businessId, 'name' => 'Acme', 'business_id' => $businessId, 'customer_name' => 'Acme', 'mobile' => '9999999999', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $bill = DB::table('sales_vouchers')->insertGetId([
            'business_id' => $businessId, 'branch_id' => $branch, 'warehouse_id' => $warehouse, 'customer_id' => $customer,
            'voucher_number' => 'INV-1', 'invoice_number' => 'INV-1', 'invoice_date' => now()->toDateString(), 'sale_type' => 'credit',
            'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved', 'grand_total' => 125,
            'paid_amount' => 0, 'balance_amount' => 125, 'payment_status' => 'unpaid', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // The default accounts BillIQ sets up for a business.
        $posting = app(\App\Services\AccountingPostingService::class);
        (new \ReflectionMethod($posting, 'settings'))->invoke($posting, $businessId);
        $cash = DB::table('accounts')->where('business_id', $businessId)->where('account_type', 'cash')->value('id');
        $this->assertNotNull($cash);

        $pay = fn (float $amount) => ['amount' => $amount, 'receipt_date' => now()->toDateString(), 'receipt_mode' => 'cash', 'cash_bank_account_id' => $cash];
        $url = "/app/sales/invoices/{$bill}/receive-payment";

        foreach ([3, 5] as $role) {
            $this->actingAs($users[$role])->postJson($url, $pay(10))->assertForbidden();
        }
        $this->actingAs($users[4])->getJson('/app/sales/invoices/payment-accounts')->assertOk()->assertJsonFragment(['id' => $cash]);
        $this->actingAs($users[4])->postJson($url, $pay(200))->assertStatus(422);
        $this->actingAs($users[4])->postJson($url, $pay(25))->assertCreated();
        $this->assertDatabaseHas('sales_vouchers', ['id' => $bill, 'payment_status' => 'partial', 'balance_amount' => 100]);
        $this->actingAs($users[2])->postJson($url, $pay(100))->assertCreated();
        $this->assertDatabaseHas('sales_vouchers', ['id' => $bill, 'payment_status' => 'paid', 'balance_amount' => 0]);
        $this->actingAs($users[4])->postJson($url, $pay(1))->assertStatus(422);

        $this->assertSame(2, DB::table('receipt_vouchers')->count());
        $this->assertEquals(125, (float) DB::table('journal_vouchers')->where('voucher_type', 'receipt')->sum('total_debit'));
        // The rest of Accounting stays closed to the Sales login.
        $this->actingAs($users[4])->postJson('/app/accounting/receipts', [])->assertForbidden();
        $this->actingAs($users[4])->getJson('/app/accounting/references')->assertForbidden();
    }
}
