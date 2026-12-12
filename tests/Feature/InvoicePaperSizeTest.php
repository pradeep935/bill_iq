<?php

namespace Tests\Feature;

use App\Services\InvoiceDocumentRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvoicePaperSizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_invoice_follows_the_paper_size_chosen_in_setup(): void
    {
        $sale = ['invoice_number' => 'T-1', 'invoice_date' => '2026-12-12', 'items' => [], 'customer' => 'Walk-in Customer', 'customer_mobile' => '', 'customer_gstin' => '', 'billing_address' => '', 'shipping_address' => ''];
        $render = function (?array $options) use ($sale): string {
            DB::table('companies')->updateOrInsert(['id' => 991], ['name' => 'Paper Shop', 'a4_print_options' => $options ? json_encode($options) : null]);

            return app(InvoiceDocumentRenderer::class)->renderSalesInvoice($sale + ['business_id' => 991]);
        };

        $this->assertStringNotContainsString('size:A5', $render(null));
        $this->assertStringContainsString('@page{size:A5 portrait', $render(['paper_size' => 'A5']));
        $this->assertSame('A5', app(InvoiceDocumentRenderer::class)->offlinePrintProfile(991, [])['a4_print_options']['paper_size']);
    }
}
