<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class QuickCustomerGstTypeTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        }
    }

    public function test_a_customer_added_while_billing_keeps_the_chosen_gst_type(): void
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 1]);
        $add = fn (array $data) => $this->actingAs($user)->postJson('/app/sales/customers/quick-create', $data);

        $add(['customer_name' => 'Composition Shop', 'mobile' => '9000000001', 'gstin' => '05AAAAA0000A1Z5', 'gst_type' => 'composition'])
            ->assertCreated()->assertJsonPath('customer.gst_type', 'composition');
        $add(['customer_name' => 'Regular Shop', 'mobile' => '9000000002', 'gstin' => '05BBBBB0000B1Z5'])
            ->assertCreated()->assertJsonPath('customer.gst_type', 'regular');
        $add(['customer_name' => 'Walk In Buyer', 'mobile' => '9000000003', 'gst_type' => 'unregistered'])
            ->assertCreated()->assertJsonPath('customer.gst_type', 'unregistered');
        $add(['customer_name' => 'Wrong', 'mobile' => '9000000004', 'gstin' => '05CCCCC0000C1Z5', 'gst_type' => 'unregistered'])
            ->assertStatus(422)->assertJsonValidationErrors('gst_type');
    }
}
