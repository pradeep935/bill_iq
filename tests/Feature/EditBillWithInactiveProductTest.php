<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Bills imported from Tally can hold products and customers that are inactive now. Correcting such a bill
 * (its date, say) must still save; only a new line with an inactive product is stopped, with a clear message.
 */
class EditBillWithInactiveProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_posted_bill_keeps_its_inactive_product_and_customer_when_edited(): void
    {
        $biz = DB::table('companies')->insertGetId(['name' => 'Edit Co', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $branch = DB::table('branches')->insertGetId(['business_id' => $biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $wh = DB::table('warehouses')->insertGetId(['business_id' => $biz, 'branch_id' => $branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $ghee = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Gir Ghee 500ML', 'sku' => 'GHEE', 'status' => 'active']);
        $honey = Product::query()->create(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Forest Honey', 'sku' => 'HONEY', 'status' => 'active']);
        $customer = DB::table('customers')->insertGetId(['business_id' => $biz, 'company_id' => $biz, 'name' => 'Mukesh', 'customer_name' => 'Mukesh', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($user)->withSession(['business_id' => $biz]);

        $this->postJson('/app/inventory/opening-stock', ['branch_id' => $branch, 'warehouse_id' => $wh, 'opening_date' => date('Y-m-01'), 'status' => 'posted',
            'items' => [['product_id' => $ghee->id, 'quantity' => 5, 'purchase_cost' => 500], ['product_id' => $honey->id, 'quantity' => 5, 'purchase_cost' => 100]]])->assertCreated();

        $bill = [
            'branch_id' => $branch, 'warehouse_id' => $wh, 'customer_id' => $customer, 'invoice_date' => date('Y-m-d'), 'sale_type' => 'cash',
            'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate', 'status' => 'approved',
            'items' => [['product_id' => $ghee->id, 'quantity' => 1, 'selling_rate' => 790, 'gst_rate' => 5]],
        ];
        $id = $this->postJson('/app/sales/invoices', $bill)->assertCreated()->json('sale.id');

        $ghee->update(['status' => 'inactive']);
        DB::table('customers')->where('id', $customer)->update(['status' => 'inactive']);

        $bill['invoice_date'] = date('Y-m-02');
        $this->putJson("/app/sales/invoices/$id", $bill)->assertSuccessful()
            ->assertJsonPath('sale.invoice_date', fn ($date) => str_starts_with((string) $date, date('Y-m-02')));

        // A new bill, or a line added to this one, still needs the product to be active.
        $this->postJson('/app/sales/invoices', $bill)->assertUnprocessable();
        $honey->update(['status' => 'inactive']);
        $edited = DB::table('sales_vouchers')->where('business_id', $biz)->whereNotIn('status', ['reversed', 'cancelled'])->value('id');
        $bill['items'][] = ['product_id' => $honey->id, 'quantity' => 1, 'selling_rate' => 185, 'gst_rate' => 5];
        $this->putJson("/app/sales/invoices/$edited", $bill)->assertUnprocessable()
            ->assertJsonPath('errors', fn ($errors) => str_contains(json_encode($errors), 'Forest Honey is inactive'));
    }
}
