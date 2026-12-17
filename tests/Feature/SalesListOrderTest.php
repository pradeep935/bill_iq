<?php

namespace Tests\Feature;

use App\Services\SalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class SalesListOrderTest extends TestCase
{
    use InteractsWithCompanyAccess;
    use RefreshDatabase;

    public function test_bills_are_listed_by_date_and_number_not_by_when_they_were_entered(): void
    {
        DB::table('companies')->insert(['id' => 991, 'name' => 'Order Shop']);
        $user = $this->createAccessibleUser(991);
        foreach ([['HSJE/937/26-27', '2026-12-01'], ['HSJE/999/26-27', '2026-12-15'], ['HSJE/1000/26-27', '2026-12-15'], ['HSJE/881/26-27', '2026-11-15']] as [$number, $date]) {
            DB::table('sales_vouchers')->insert(['business_id' => 991, 'voucher_number' => 'V-' . $number, 'invoice_number' => $number, 'invoice_date' => $date, 'status' => 'approved']);
        }
        $this->actingAs($user)->withSession(['business_id' => 991]);
        session(['business_id' => 991]);

        $listed = collect(app(SalesService::class)->list([])->items())->pluck('invoice_number')->all();

        $this->assertSame(['HSJE/1000/26-27', 'HSJE/999/26-27', 'HSJE/937/26-27', 'HSJE/881/26-27'], $listed);
    }
}
