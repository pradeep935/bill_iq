<?php

namespace Tests\Feature;

use App\Services\SalesInvoiceNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OwnInvoiceSeriesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_business_with_its_own_series_keeps_counting_in_it(): void
    {
        DB::table('companies')->insert(['id' => 991, 'name' => 'Series Shop']);
        $next = fn (int $business, string $date): string => app(SalesInvoiceNumberService::class)->next($business, null, $date)['invoice_number'];
        $add = fn (string $number) => DB::table('sales_vouchers')->insert([
            'business_id' => 991, 'voucher_number' => 'V-' . $number, 'invoice_number' => $number, 'invoice_date' => '2026-11-10',
        ]);

        $this->assertStringStartsWith('INV-', $next(991, '2026-12-16'));

        foreach (['HSJE/914/25-26', 'HSJE/99/26-27', 'HSJE/867/26-27', 'INV-2026-00006', 'HSJE/900/26-27-R1'] as $number) {
            $add($number);
        }

        $this->assertSame('HSJE/868/26-27', $next(991, '2026-12-16'));
        $this->assertSame('HSJE/915/25-26', $next(991, '2026-03-31'));
        $this->assertSame('HSJE/1/27-28', $next(991, '2027-04-01'));
        $this->assertStringStartsWith('INV-', $next(992, '2026-12-16'));
    }
}
