<?php

namespace Tests\Feature;

use App\Models\PurchaseVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PurchaseBulkPaymentTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    private int $business;
    private int $branch;

    private function supplier(string $name): int
    {
        return DB::table('suppliers')->insertGetId(['business_id' => $this->business, 'name' => $name, 'supplier_name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function bill(string $number, int $supplier, float $total, array $more = []): int
    {
        return DB::table('purchase_vouchers')->insertGetId($more + [
            'business_id' => $this->business, 'branch_id' => $this->branch, 'supplier_id' => $supplier, 'voucher_number' => $number, 'purchase_date' => now()->toDateString(),
            'purchase_type' => 'credit', 'tax_type' => 'intrastate', 'grand_total' => $total, 'paid_amount' => 0, 'balance_amount' => $total, 'payment_status' => 'unpaid',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_many_bills_of_many_suppliers_are_paid_at_once_one_voucher_per_supplier(): void
    {
        $this->business = DB::table('companies')->insertGetId(['name' => 'Pay Co', 'created_at' => now(), 'updated_at' => now()]);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $this->business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $admin = $this->createAccessibleUser($this->business, ['role_id' => 2]);
        $staff = $this->createAccessibleUser($this->business, ['role_id' => 3]);
        $posting = app(\App\Services\AccountingPostingService::class);
        (new \ReflectionMethod($posting, 'settings'))->invoke($posting, $this->business);
        $cash = DB::table('accounts')->where('business_id', $this->business)->where('account_type', 'cash')->value('id');

        $a = $this->supplier('Supplier A');
        $b = $this->supplier('Supplier B');
        $a1 = $this->bill('PUR-1', $a, 1000);
        $a2 = $this->bill('PUR-2', $a, 500.50);
        $b1 = $this->bill('PUR-3', $b, 250);
        $draft = $this->bill('PUR-4', $b, 99, ['status' => 'draft']);
        $body = fn (array $ids, array $more = []) => $more + ['purchase_ids' => $ids, 'payment_date' => now()->toDateString(), 'payment_mode' => 'cash', 'cash_bank_account_id' => $cash];

        $this->actingAs($staff)->postJson('/app/accounting/payments/bulk', $body([$a1]))->assertForbidden();
        $this->actingAs($admin)->getJson('/app/accounting/payments/accounts')->assertOk()->assertJsonFragment(['id' => $cash]);
        $this->actingAs($staff)->getJson('/app/accounting/payments/accounts')->assertForbidden();

        // A draft cannot be paid, and then nothing at all is paid.
        $this->actingAs($admin)->postJson('/app/accounting/payments/bulk', $body([$a1, $draft]))->assertStatus(422)->assertJsonValidationErrors('purchase_ids');
        $this->assertSame(0, DB::table('payment_vouchers')->count());

        $res = $this->actingAs($admin)->postJson('/app/accounting/payments/bulk', $body([$a1, $a2, $b1]))->assertCreated();
        $this->assertCount(2, $res->json('vouchers'), 'one voucher for each supplier');
        $this->assertStringContainsString('₹1,750.50', $res->json('message'));
        foreach ([$a1, $a2, $b1] as $id) {
            $this->assertDatabaseHas('purchase_vouchers', ['id' => $id, 'payment_status' => 'paid', 'balance_amount' => 0]);
        }
        $this->assertSame(1500.5, (float) DB::table('payment_vouchers')->where('supplier_id', $a)->value('amount'));
        $this->assertSame(250.0, (float) DB::table('payment_vouchers')->where('supplier_id', $b)->value('amount'));
        $this->assertDatabaseHas('purchase_vouchers', ['id' => $draft, 'status' => 'draft', 'paid_amount' => 0]);

        // Paying the same bills again is refused.
        $this->actingAs($admin)->postJson('/app/accounting/payments/bulk', $body([$a1]))->assertStatus(422)->assertJsonValidationErrors('purchase_ids');
        $this->assertSame(2, DB::table('payment_vouchers')->count());
    }

    public function test_a_part_paid_bill_is_paid_for_what_is_left_and_other_companies_bills_are_untouched(): void
    {
        $this->business = DB::table('companies')->insertGetId(['name' => 'Pay Co', 'created_at' => now(), 'updated_at' => now()]);
        $other = DB::table('companies')->insertGetId(['name' => 'Other Co', 'created_at' => now(), 'updated_at' => now()]);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $this->business, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $admin = $this->createAccessibleUser($this->business, ['role_id' => 2]);
        $posting = app(\App\Services\AccountingPostingService::class);
        (new \ReflectionMethod($posting, 'settings'))->invoke($posting, $this->business);
        $cash = DB::table('accounts')->where('business_id', $this->business)->where('account_type', 'cash')->value('id');
        $s = $this->supplier('Supplier A');
        $part = $this->bill('PUR-1', $s, 1000, ['paid_amount' => 400, 'balance_amount' => 600, 'payment_status' => 'partial']);
        $foreignSupplier = DB::table('suppliers')->insertGetId(['business_id' => $other, 'name' => 'Theirs', 'supplier_name' => 'Theirs', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $foreign = DB::table('purchase_vouchers')->insertGetId(['business_id' => $other, 'supplier_id' => $foreignSupplier, 'voucher_number' => 'PUR-9', 'purchase_date' => now()->toDateString(), 'grand_total' => 50, 'balance_amount' => 50, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($admin)->postJson('/app/accounting/payments/bulk', ['purchase_ids' => [$part, $foreign], 'payment_date' => now()->toDateString(), 'payment_mode' => 'cash', 'cash_bank_account_id' => $cash])->assertStatus(422);
        $this->actingAs($admin)->postJson('/app/accounting/payments/bulk', ['purchase_ids' => [$part], 'payment_date' => now()->toDateString(), 'payment_mode' => 'cash', 'cash_bank_account_id' => $cash])->assertCreated();
        $this->assertSame(600.0, (float) DB::table('payment_vouchers')->value('amount'));
        $this->assertDatabaseHas('purchase_vouchers', ['id' => $part, 'payment_status' => 'paid', 'balance_amount' => 0]);
        $this->assertDatabaseHas('purchase_vouchers', ['id' => $foreign, 'balance_amount' => 50]);
    }
}
