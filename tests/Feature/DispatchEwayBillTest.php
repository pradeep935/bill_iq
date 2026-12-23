<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Dispatch details on a B2B invoice, the e-Way Bill JSON made from it, and the e-Way Bill number recorded back. */
class DispatchEwayBillTest extends TestCase
{
    use RefreshDatabase;

    private int $biz;
    private int $branch;
    private int $warehouse;
    private int $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->biz = DB::table('companies')->insertGetId(['name' => 'Hill Traders', 'gstin' => '05AAAAA0000A1Z5', 'state' => 'Uttarakhand',
            'address' => 'Rajpur Road, Dehradun', 'city' => 'Dehradun', 'pincode' => '248001', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $this->branch = DB::table('branches')->insertGetId(['business_id' => $this->biz, 'name' => 'Main', 'code' => 'MAIN', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->warehouse = DB::table('warehouses')->insertGetId(['business_id' => $this->biz, 'branch_id' => $this->branch, 'name' => 'Store', 'code' => 'ST', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->customer = DB::table('customers')->insertGetId(['business_id' => $this->biz, 'company_id' => $this->biz, 'name' => 'Noida Mart', 'customer_name' => 'Noida Mart',
            'customer_type' => 'business', 'gstin' => '09BBBBB1111B1Z5', 'billing_address' => 'Sector 18, Noida', 'city' => 'Noida', 'pincode' => '201301',
            'state_id' => DB::table('states')->where('lgd_code', 9)->value('id'), 'status' => 'active', 'credit_limit' => 10000000, 'created_at' => now(), 'updated_at' => now()]);
        $this->product = Product::query()->create(['business_id' => $this->biz, 'company_id' => $this->biz, 'name' => 'Herbal Soap', 'sku' => 'SOAP', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $this->biz]);
        $this->postJson('/app/inventory/opening-stock', ['branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'opening_date' => date('Y-m-d'), 'status' => 'posted',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2000, 'purchase_cost' => 20]]])->assertCreated();
    }

    private function invoice(array $extra = []): array
    {
        return array_merge([
            'branch_id' => $this->branch, 'warehouse_id' => $this->warehouse, 'customer_id' => $this->customer, 'invoice_date' => date('Y-m-d'),
            'sale_type' => 'credit', 'invoice_type' => 'tax_invoice', 'tax_type' => 'interstate', 'status' => 'approved',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1000, 'selling_rate' => 60, 'gst_rate' => 18, 'hsn_code' => '3401']],
            'dispatched_through' => 'Road', 'destination' => 'Noida', 'carrier_name' => 'Shiv Transport', 'vehicle_no' => 'uk 07 ab-1234',
            'lr_rr_no' => 'LR-55', 'lr_rr_date' => date('Y-m-d'), 'delivery_note_no' => 'DC-9', 'transport_distance_km' => 250,
        ], $extra);
    }

    public function test_dispatch_details_are_saved_printed_and_make_a_valid_eway_bill(): void
    {
        $id = $this->postJson('/app/sales/invoices', $this->invoice())->assertCreated()->json('sale.id');
        $this->assertSame('UK07AB1234', DB::table('sales_vouchers')->where('id', $id)->value('vehicle_no'));

        $sale = $this->getJson("/app/sales/invoices/{$id}")->assertOk();
        $sale->assertJsonPath('carrier_name', 'Shiv Transport')->assertJsonPath('transport_distance_km', 250);

        $print = $this->get("/app/sales/invoices/{$id}/print")->assertOk()->getContent();
        $this->assertStringContainsString('Dispatch Details', $print);
        $this->assertStringContainsString('UK07AB1234', $print);
        $this->assertStringContainsString('LR-55 dt. ' . date('d-m-Y'), $print);

        $result = $this->getJson("/app/sales/invoices/{$id}/eway-bill")->assertOk()->json();
        $this->assertTrue($result['ready'], implode(' | ', $result['errors']));
        $bill = $result['payload']['billLists'][0];
        $this->assertSame('1.0.0621', $result['payload']['version']);
        $this->assertSame(['05AAAAA0000A1Z5', '09BBBBB1111B1Z5', 5, 9, 248001, 201301], [$bill['fromGstin'], $bill['toGstin'], $bill['fromStateCode'], $bill['toStateCode'], $bill['fromPincode'], $bill['toPincode']]);
        $this->assertSame(['INV', date('d/m/Y'), 1, 'UK07AB1234', 'R', 250, 'LR-55'], [$bill['docType'], $bill['docDate'], $bill['transMode'], $bill['vehicleNo'], $bill['vehicleType'], $bill['transDistance'], $bill['transDocNo']]);
        $this->assertSame('Noida', $bill['toPlace']);
        $this->assertEqualsWithDelta(60000, $bill['totalValue'], 0.01);
        $this->assertEqualsWithDelta(10800, $bill['igstValue'], 0.01);
        $this->assertEqualsWithDelta($bill['totalValue'] + $bill['igstValue'] + $bill['OthValue'], $bill['totInvValue'], 0.01);
        $this->assertEquals(['hsnCode' => 3401, 'quantity' => 1000, 'qtyUnit' => 'NOS', 'igstRate' => 18, 'cgstRate' => 0], array_intersect_key($bill['itemList'][0], array_flip(['hsnCode', 'quantity', 'qtyUnit', 'igstRate', 'cgstRate'])));
        $this->assertSame(3401, $bill['mainHsnCode']);
    }

    public function test_eway_bill_number_is_recorded_printed_kept_on_edit_and_dropped_on_copy(): void
    {
        $id = $this->postJson('/app/sales/invoices', $this->invoice())->assertCreated()->json('sale.id');
        $this->patchJson("/app/sales/invoices/{$id}/dispatch", ['vehicle_no' => 'UK07CD9999', 'eway_bill_no' => '1234 5678 9012',
            'eway_bill_date' => date('Y-m-d') . 'T10:30', 'eway_bill_valid_until' => date('Y-m-d', strtotime('+2 days')) . 'T23:59'])
            ->assertOk()->assertJsonPath('sale.eway_bill_no', '123456789012')->assertJsonPath('sale.vehicle_no', 'UK07CD9999');
        // Only the dispatch details change; the invoice's amounts stay.
        $this->assertSame('approved', DB::table('sales_vouchers')->where('id', $id)->value('status'));
        $this->assertStringContainsString('1234 5678 9012', $this->get("/app/sales/invoices/{$id}/print")->getContent());
        $this->patchJson("/app/sales/invoices/{$id}/dispatch", ['eway_bill_no' => '12345'])->assertUnprocessable()->assertJsonValidationErrors('eway_bill_no');

        $result = $this->getJson("/app/sales/invoices/{$id}/eway-bill")->json();
        $this->assertTrue($result['ready']);
        $this->assertStringContainsString('already recorded', implode(' ', $result['warnings']));

        // Editing the posted invoice keeps its e-Way Bill on the corrected invoice.
        $edited = $this->putJson("/app/sales/invoices/{$id}", $this->invoice(['vehicle_no' => 'UK07CD9999']))->assertOk()->json('sale.id');
        $this->assertSame('123456789012', DB::table('sales_vouchers')->where('id', $edited)->value('eway_bill_no'));

        $copy = $this->postJson("/app/sales/invoices/{$edited}/duplicate")->assertOk()->json('sale.id');
        $this->assertNull(DB::table('sales_vouchers')->where('id', $copy)->value('eway_bill_no'));
        $this->assertSame('UK07CD9999', DB::table('sales_vouchers')->where('id', $copy)->value('vehicle_no'));
    }

    public function test_eway_bill_lists_what_is_missing_instead_of_making_a_bad_file(): void
    {
        DB::table('companies')->where('id', $this->biz)->update(['pincode' => null, 'address' => 'Rajpur Road']);
        DB::table('customers')->where('id', $this->customer)->update(['pincode' => null]);
        $id = $this->postJson('/app/sales/invoices', $this->invoice(['vehicle_no' => null, 'tax_type' => 'intrastate', 'items' => [
            ['product_id' => $this->product->id, 'quantity' => 10, 'selling_rate' => 60, 'gst_rate' => 18, 'hsn_code' => ''],
        ]]))->assertCreated()->json('sale.id');

        $result = $this->getJson("/app/sales/invoices/{$id}/eway-bill")->assertOk()->json();
        $this->assertFalse($result['ready']);
        $this->assertNull($result['payload']);
        $errors = implode(' | ', $result['errors']);
        foreach (['business PIN code', 'Customer PIN code', 'Motor Vehicle No.', 'HSN code is missing', 'CGST + SGST but the buyer is in another state'] as $expected) {
            $this->assertStringContainsString($expected, $errors);
        }
        $this->assertStringContainsString('below Rs. 50,000', implode(' ', $result['warnings']));
    }

    public function test_bill_to_prints_customer_city_pin_and_own_state(): void
    {
        DB::table('customers')->where('id', $this->customer)->update(['billing_address' => 'Shop 4, Sector 18']);
        $id = $this->postJson('/app/sales/invoices', $this->invoice())->assertCreated()->json('sale.id');

        $print = $this->get("/app/sales/invoices/{$id}/print")->assertOk()->getContent();
        $this->assertStringContainsString('<p>Shop 4, Sector 18</p><p>Noida - 201301</p>', $print);
        $state = DB::table('states')->where('lgd_code', 9)->value('name');
        $this->assertStringContainsString('<p>State: ' . e($state) . '</p>', $print);

        // A part already written in the address is not printed twice.
        DB::table('customers')->where('id', $this->customer)->update(['billing_address' => 'Sector 18, Noida']);
        $id = $this->postJson('/app/sales/invoices', $this->invoice())->assertCreated()->json('sale.id');
        $this->assertStringContainsString('<p>Sector 18, Noida</p><p>201301</p>', $this->get("/app/sales/invoices/{$id}/print")->getContent());
    }

    public function test_a_pin_code_written_in_the_address_is_used(): void
    {
        DB::table('customers')->where('id', $this->customer)->update(['pincode' => null, 'billing_address' => 'Sector 18, Noida, UP - 201 301']);
        $id = $this->postJson('/app/sales/invoices', $this->invoice())->assertCreated()->json('sale.id');

        $result = $this->getJson("/app/sales/invoices/{$id}/eway-bill")->json();
        $this->assertTrue($result['ready'], implode(' | ', $result['errors']));
        $this->assertSame(201301, $result['payload']['billLists'][0]['toPincode']);
    }

    public function test_b2b_declaration_prints_only_on_b2b_tax_invoices(): void
    {
        $this->postJson('/app/setup/settings/business-profile', ['name' => 'Hill Traders', 'invoice_terms' => 'Goods once sold will not be taken back.',
            'b2b_invoice_terms' => "1.Shipping charge will be extra.\n4. Payments Terms : 100 % advance order payment"])->assertOk()
            ->assertJsonPath('businessProfile.b2b_invoice_terms', "1.Shipping charge will be extra.\n4. Payments Terms : 100 % advance order payment");
        $b2b = $this->postJson('/app/sales/invoices', $this->invoice())->assertCreated()->json('sale.id');
        $b2c = $this->postJson('/app/sales/invoices', $this->invoice(['invoice_type' => 'retail_invoice', 'items' => [
            ['product_id' => $this->product->id, 'quantity' => 1, 'selling_rate' => 60, 'gst_rate' => 18, 'hsn_code' => '3401'],
        ]]))->assertCreated()->json('sale.id');

        $print = $this->get("/app/sales/invoices/{$b2b}/print")->getContent();
        $this->assertStringContainsString('1.Shipping charge will be extra.<br />', $print);
        $this->assertStringContainsString('100 % advance order payment', $print);
        $this->assertStringNotContainsString('Goods once sold', $print);

        $retail = $this->get("/app/sales/invoices/{$b2c}/print")->getContent();
        $this->assertStringContainsString('Goods once sold will not be taken back.', $retail);
        $this->assertStringNotContainsString('advance order payment', $retail);
    }
}
