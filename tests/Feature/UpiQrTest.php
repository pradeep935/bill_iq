<?php

namespace Tests\Feature;

use App\Services\InvoiceDocumentRenderer;
use App\Support\QrCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class UpiQrTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_the_qr_squares_stay_as_verified_with_a_scanner(): void
    {
        // This pattern was decoded back to the same text by a barcode scanner library.
        $this->assertSame('141e06d84dfd9aff9f58e655dc31c132', md5(json_encode(QrCode::matrix('upi://pay?pa=shop@okhdfcbank&pn=Shop&am=125.00&cu=INR'))));
        $this->assertCount(21, QrCode::matrix('a'));
    }

    public function test_a_bill_with_money_due_carries_the_qr_and_a_paid_one_does_not(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop', 'upi_id' => 'shop@okhdfcbank', 'created_at' => now(), 'updated_at' => now()]);
        $sale = [
            'business_id' => $business, 'invoice_number' => 'INV-1', 'invoice_date' => '2026-11-29', 'customer' => 'Buyer', 'customer_mobile' => null,
            'customer_gstin' => null, 'billing_address' => null, 'shipping_address' => null, 'status' => 'approved',
            'grand_total' => 125, 'paid_amount' => 25, 'balance_amount' => 100, 'items' => [], 'payments' => [],
        ];
        $renderer = app(InvoiceDocumentRenderer::class);

        foreach (['renderSalesInvoice', 'renderThermalReceipt'] as $method) {
            $html = $renderer->$method($sale);
            $this->assertStringContainsString('Scan to pay Rs. 100.00', $html);
            $this->assertMatchesRegularExpression('#data:image/(png|svg\+xml);base64,#', $html);
            $this->assertStringNotContainsString('Scan to pay', $renderer->$method(array_merge($sale, ['balance_amount' => 0])));
            $this->assertStringNotContainsString('Scan to pay', $renderer->$method(array_merge($sale, ['status' => 'cancelled'])));
        }
        $this->assertStringContainsString('Scan to pay Rs. 125.00', $renderer->renderSalesInvoice(array_merge($sale, ['document_title' => 'Proforma Invoice', 'balance_amount' => 0])));

        DB::table('companies')->where('id', $business)->update(['upi_id' => null]);
        $this->assertStringNotContainsString('Scan to pay', $renderer->renderSalesInvoice($sale));
    }

    public function test_a_bill_prints_only_the_bank_and_business_details_that_were_filled(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop', 'created_at' => now(), 'updated_at' => now()]);
        $sale = [
            'business_id' => $business, 'invoice_number' => 'INV-1', 'invoice_date' => '2026-11-29', 'customer' => 'Buyer', 'customer_mobile' => null,
            'customer_gstin' => null, 'billing_address' => null, 'shipping_address' => null, 'status' => 'approved',
            'grand_total' => 125, 'paid_amount' => 125, 'balance_amount' => 0, 'items' => [], 'payments' => [],
        ];
        $renderer = app(InvoiceDocumentRenderer::class);
        $all = fn () => $renderer->renderSalesInvoice($sale) . $renderer->renderSalesInvoice($sale, true, true) . $renderer->renderThermalReceipt($sale);

        foreach (['HDFC', 'ABC Enterprises', 'XXXX', 'info@abc.in', 'Business Park', 'Bank Details', 'Uttar Pradesh'] as $sample) {
            $this->assertStringNotContainsString($sample, $all());
        }

        DB::table('companies')->where('id', $business)->update(['bank_name' => 'State Bank', 'bank_account_number' => '12345']);
        $html = $renderer->renderSalesInvoice($sale);
        $this->assertStringContainsString('<p>Name : State Bank</p><p>Account No. : 12345</p><p>Account holder name : Shop</p>', $html);
        $this->assertStringNotContainsString('IFSC', $html);
        $this->assertStringContainsString('State Bank', $renderer->renderSalesInvoice($sale, true, true));
    }

    public function test_settings_save_the_upi_id_and_refuse_a_wrong_one(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($business, ['role_id' => 1]);
        $this->grantCompanyAccess($user, $business, 'owner');
        $save = fn (string $upi) => $this->actingAs($user)->postJson('/app/setup/settings/business-profile', ['name' => 'Shop', 'upi_id' => $upi]);

        $save('not a upi id')->assertStatus(422)->assertJsonValidationErrors('upi_id');
        $save('shop@okhdfcbank')->assertOk()->assertJsonPath('businessProfile.upi_id', 'shop@okhdfcbank');
    }
}
