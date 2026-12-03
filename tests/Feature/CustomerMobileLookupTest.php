<?php

namespace Tests\Feature;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class CustomerMobileLookupTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_pos_lookup_finds_old_customers_and_names_the_owner_of_a_number_that_cannot_be_added_again(): void
    {
        $business = DB::table('companies')->insertGetId(['name' => 'Shop']);
        $this->actingAs($this->createAccessibleUser($business))->withSession(['business_id' => $business]);
        $make = fn (string $mobile, array $values = []) => Customer::query()->forceCreate(array_merge(['business_id' => $business, 'company_id' => $business, 'name' => 'Vineeta', 'customer_name' => 'Vineeta', 'customer_type' => 'retail', 'mobile' => $mobile, 'normalized_mobile' => $mobile, 'status' => 'active'], $values));
        $make('9000000001');
        $make('9000000002', ['customer_name' => 'Blocked One', 'status' => 'blocked']);
        $make('9000000003', ['customer_name' => 'Removed One'])->delete();

        $look = fn (string $mobile) => $this->getJson('/app/sales/customers/lookup?mobile='.$mobile)->assertOk();
        $look('9000000001')->assertJsonPath('status', 'found');
        $look('9000000009')->assertJsonPath('status', 'new');
        foreach (['9000000002' => 'Blocked One', '9000000003' => 'Removed One'] as $mobile => $name) {
            $response = $look((string) $mobile)->assertJsonPath('status', 'unavailable');
            $this->assertStringContainsString($name, $response->json('message'));
        }
    }
}
