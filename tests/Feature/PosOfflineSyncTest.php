<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\StockLedger;
use App\Models\Warehouse;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PosOfflineSyncTest extends TestCase
{
    use InteractsWithCompanyAccess, RefreshDatabase;

    private const URL = '/app/sales/pos/offline-sync';

    public function test_recovery_requires_a_supervised_same_scope_grant_and_preserves_original_mapping(): void
    {
        [$original, $bill] = $this->counter();
        $operator = auth()->user();
        $this->postJson(self::URL, $original + ['action' => 'register'])->assertOk();
        $posted = $this->postJson(self::URL, $original + $bill + ['action' => 'submit'])->assertOk()->json();
        [$target] = $this->anotherDevice($original, $bill);
        $this->postJson(self::URL, $target + ['action' => 'register'])->assertOk();
        $recovery = ['recovery_source_uuid' => $original['device_uuid']];
        $verify = fn () => $this->postJson(self::URL, $target + $bill + $recovery + ['action' => 'verify', 'source' => 'offline']);
        $verify()->assertForbidden()->assertJsonPath('reason', 'recovery_review');
        $url = '/app/platform/companies/'.$original['business_id'].'/offline-pos/recovery';
        $grant = ['source_uuid' => $original['device_uuid'], 'target_uuid' => $target['device_uuid'], 'enabled' => true];
        $this->putJson($url, $grant)->assertForbidden();
        $supervisor = $this->createAccessibleUser($original['business_id'], ['role_id' => 1]);
        $this->actingAs($supervisor)->putJson($url, $grant)->assertOk();
        $this->actingAs($operator);
        $verify()->assertOk()->assertExactJson($posted);
        $this->postJson(self::URL, $target + $bill + $recovery + ['action' => 'submit', 'manual_retry' => true])
            ->assertOk()->assertExactJson($posted);
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->assertDatabaseCount('sales_payments', 1);
        DB::table('pos_offline_recovery_grants')->update(['expires_at' => now()->subMinute()]);
        $verify()->assertForbidden()->assertJsonPath('reason', 'recovery_expired');
        $this->actingAs($supervisor)->putJson($url, $grant)->assertOk();
        DB::table('pos_offline_devices')->where('device_uuid', $target['device_uuid'])->update(['revoked_at' => now()]);
        $this->actingAs($operator);
        $verify()->assertForbidden()->assertJsonPath('reason', 'device_unauthorized');
        $this->assertDatabaseCount('pos_offline_sales', 1);
        $this->assertDatabaseCount('pos_offline_stock_events', 1);
    }

    public function test_committed_offline_uuid_replays_when_master_switch_is_off(): void
    {
        [$device, $bill] = $this->counter();
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $first = $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk()->json();
        config(['pos.offline_enabled' => false]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk()->assertExactJson($first);
        [$another, $unposted] = $this->anotherDevice($device, $bill);
        $this->postJson(self::URL, $another + ['action' => 'register'])->assertNotFound();
        $unposted['temporary_reference'] = $bill['temporary_reference'];
        $this->postJson(self::URL, $device + $unposted + ['action' => 'submit'])->assertNotFound();
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->assertDatabaseCount('sales_payments', 1);
    }

    public function test_offline_salesperson_is_derived_and_cross_company_attribution_is_rejected(): void
    {
        [$device, $bill] = $this->counter();
        $foreign = $this->createAccessibleUser(DB::table('companies')->insertGetId(['name' => 'Foreign company']));
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $bill['payload']['salesperson_id'] = $foreign->id;
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])
            ->assertUnprocessable()->assertJsonPath('reason', 'salesperson_unauthorized');
        $this->assertDatabaseCount('sales_vouchers', 0);
        unset($bill['payload']['salesperson_id']);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $this->assertDatabaseHas('sales_vouchers', ['salesperson_id' => $device['operator_id']]);
    }

    public function test_sync_errors_do_not_flash_return_or_log_device_secrets(): void
    {
        [$device] = $this->counter();
        $secret = $device['device_secret'];
        $captured = new \Monolog\Handler\TestHandler;
        Log::swap(new \Monolog\Logger('offline-pos-test', [$captured]));
        $this->post(self::URL, $device + ['action' => 'register'])
            ->assertStatus(415)->assertHeader('Content-Type', 'application/json')->assertSessionMissing('_old_input');
        $this->call('POST', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"device_secret":"'.$secret.'"')
            ->assertBadRequest()->assertDontSee($secret)->assertSessionMissing('_old_input');
        $this->postJson(self::URL, array_replace($device, ['device_uuid' => 'invalid']) + ['action' => 'register'])
            ->assertUnprocessable()->assertDontSee($secret)->assertSessionMissing('_old_input');
        DB::table('pos_offline_pilots')->update(['enabled' => false]);
        $this->postJson(self::URL, $device + ['action' => 'register'])
            ->assertForbidden()->assertDontSee($secret)->assertSessionMissing('_old_input');
        $this->grantPilot($device);
        $this->mock(\App\Services\PosOfflineSync::class)->shouldReceive('register')->once()
            ->andThrow(new \RuntimeException('Injected exception containing '.$secret));
        $this->postJson(self::URL, $device + ['action' => 'register'])
            ->assertInternalServerError()->assertExactJson(['message' => 'Offline POS could not process the request.'])
            ->assertSessionMissing('_old_input');
        $this->assertTrue($captured->hasError('Offline POS request failed unexpectedly.'));
        $this->assertStringNotContainsString($secret, print_r($captured->getRecords(), true));
    }

    public function test_pilot_is_opt_in_and_admin_can_revoke_counter_without_removing_history(): void
    {
        [$device, $bill] = $this->counter(grantPilot: false);
        $scope = array_intersect_key($device, array_flip(['business_id', 'operator_id', 'branch_id', 'warehouse_id']));
        $catalog = '/app/sales/pos/offline-catalog?'.http_build_query($scope + ['section' => 'settings']);
        $pilot = '/app/platform/companies/'.$device['business_id'].'/offline-pos';
        $this->getJson($catalog)->assertForbidden();
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertForbidden();
        $this->putJson($pilot, $scope + ['enabled' => true])->assertForbidden();
        $operator = auth()->user();
        $admin = $this->createAccessibleUser($device['business_id'], ['role_id' => 1]);
        $this->actingAs($admin)->putJson($pilot, $scope + ['enabled' => true])->assertOk();
        $this->actingAs($operator)->getJson($catalog)->assertOk()->assertJsonStructure(['settings' => ['offline_authorized_until']]);
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $this->actingAs($admin)->putJson($pilot, $scope + ['enabled' => false])->assertOk();
        $this->actingAs($operator)->getJson($catalog)->assertForbidden();
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertForbidden();
        $this->assertDatabaseCount('pos_offline_devices', 1);
        $this->assertDatabaseCount('pos_offline_sales', 1);
        $this->assertDatabaseCount('pos_offline_stock_events', 1);
    }

    public function test_reconciliation_distinguishes_absence_evidence_and_confirmed_payments(): void
    {
        [$device, $bill] = $this->counter();
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $verify = fn ($candidate) => $this->postJson(self::URL, $device + $candidate + ['action' => 'verify', 'source' => 'offline']);
        $verify($bill)->assertOk()->assertJsonPath('reconciliation', 'not_found');
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $verify($bill)->assertOk()->assertJsonPath('state', 'synced')->assertJsonCount(1, 'recorded_payments');
        $verify(array_replace($bill, ['transaction_uuid' => (string) Str::uuid()]))
            ->assertOk()->assertJsonPath('reconciliation', 'manual_review');
        $this->assertDatabaseCount('sales_vouchers', 1);
    }

    public function test_posting_and_lost_response_verification_reuse_the_original_invoice(): void
    {
        [$device, $bill] = $this->counter();
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $first = $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk()
            ->assertJsonPath('state', 'synced')->assertJsonPath('temporary_reference', $bill['temporary_reference'])->json();
        $this->postJson(self::URL, $device + $bill + ['action' => 'verify', 'source' => 'offline'])
            ->assertOk()->assertExactJson($first);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk()->assertExactJson($first);
        $modified = array_replace($bill, ['grand_total' => 111]);
        $this->postJson(self::URL, $device + $modified + ['action' => 'submit'])->assertConflict()->assertJsonPath('reason', 'duplicate_payload');
        $this->assertDatabaseCount('pos_offline_sales', 1);
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->assertDatabaseCount('sales_payments', 1);
        $this->assertDatabaseHas('sales_vouchers', ['id' => $first['sale_id'], 'invoice_number' => $first['invoice_number'], 'status' => 'approved']);
    }

    public function test_stock_conflict_rolls_back_and_the_same_uuid_can_retry(): void
    {
        [$device, $bill, $product] = $this->counter('goods');
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $entries = DB::table('journal_entries')->count();
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertConflict()->assertJsonPath('reason', 'stock_conflict');
        $this->assertDatabaseCount('pos_offline_sales', 0);
        $this->assertDatabaseCount('pos_online_attempts', 0);
        $this->assertDatabaseCount('sales_vouchers', 0);
        $this->assertDatabaseCount('sales_payments', 0);
        $this->assertDatabaseCount('journal_entries', $entries);
        $this->postJson(self::URL, $device + $bill + ['action' => 'verify', 'source' => 'offline'])
            ->assertOk()->assertJsonPath('state', 'unknown');
        StockLedger::query()->create([
            'business_id' => $device['business_id'], 'branch_id' => $device['branch_id'], 'warehouse_id' => $device['warehouse_id'],
            'product_id' => $product->id, 'transaction_type' => 'opening_stock', 'reference_type' => Product::class,
            'reference_id' => $product->id, 'quantity_in' => 2, 'quantity_out' => 0, 'unit_cost' => 10, 'stock_value' => 20,
        ]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $this->assertDatabaseCount('sales_vouchers', 1);
        $this->assertDatabaseHas('stock_ledgers', ['transaction_type' => 'sale', 'product_id' => $product->id, 'quantity_out' => 1]);
    }

    public function test_rejects_invalid_counter_device_product_customer_and_totals(): void
    {
        [$device, $bill] = $this->counter();
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertForbidden()->assertJsonPath('reason', 'device_unauthorized');
        foreach (['business_id', 'branch_id', 'warehouse_id', 'operator_id'] as $field) {
            $this->postJson(self::URL, array_replace($device, [$field => 9999]) + ['action' => 'register'])
                ->assertForbidden()->assertJsonPath('reason', 'scope_changed');
        }
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $this->postJson(self::URL, array_replace($device, ['device_secret' => str_repeat('d', 64)]) + $bill + ['action' => 'submit'])
            ->assertForbidden()->assertJsonPath('reason', 'device_unauthorized');
        foreach (['product_id', 'product_variant_id'] as $field) {
            $invalid = $bill;
            $invalid['payload']['items'][0][$field] = 9999;
            $this->postJson(self::URL, $device + $invalid + ['action' => 'submit'])->assertConflict()->assertJsonPath('reason', 'product_unavailable');
        }
        $invalid = $bill;
        $invalid['payload']['customer_id'] = 9999;
        $this->postJson(self::URL, $device + $invalid + ['action' => 'submit'])->assertConflict()->assertJsonPath('reason', 'customer_unavailable');
        $this->postJson(self::URL, $device + array_replace($bill, ['grand_total' => 20]) + ['action' => 'submit'])
            ->assertConflict()->assertJsonPath('reason', 'total_mismatch');
        $this->assertDatabaseCount('sales_vouchers', 0);
        $this->assertDatabaseCount('pos_offline_sales', 0);
        config(['pos.offline_enabled' => false]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertNotFound();
    }

    public function test_failure_after_posting_rolls_back_accounting_and_both_uuid_records(): void
    {
        [$device, $bill] = $this->counter();
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $before = DB::table('journal_entries')->count();
        $postedEntries = 0;
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, &$postedEntries) {
            if ($armed && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'pos_offline_sales')
                && str_contains($query->sql, 'sales_voucher_id')) {
                $armed = false;
                $postedEntries = DB::table('journal_entries')->count();
                throw new \RuntimeException('Simulated write failure after sale posting.');
            }
        });

        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertServerError();
        $this->assertGreaterThan($before, $postedEntries);
        foreach (['pos_online_attempts', 'pos_offline_sales', 'sales_vouchers', 'sales_items', 'sales_payments'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('journal_entries', $before);
        $this->assertDatabaseHas('pos_offline_stock_events', [
            'transaction_uuid' => $bill['transaction_uuid'], 'outcome' => 'failed', 'reason' => 'posting_error',
        ]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $this->assertDatabaseCount('sales_vouchers', 1);
    }

    public function test_existing_online_attempt_is_verified_without_creating_an_offline_sale(): void
    {
        [$device, $bill] = $this->counter();
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $uuid = $bill['transaction_uuid'];
        $verify = $device + ['action' => 'verify', 'source' => 'online', 'transaction_uuid' => $uuid];
        $this->postJson(self::URL, $verify)->assertOk()->assertJsonPath('state', 'unknown');
        $sale = $this->postJson('/app/sales/invoices', $bill['payload'], [
            'X-BillIQ-Transaction' => $uuid, 'X-BillIQ-Business' => $device['business_id'], 'X-BillIQ-Operator' => $device['operator_id'],
        ])->assertCreated()->json('sale');
        $this->postJson(self::URL, $verify)->assertOk()->assertJsonPath('state', 'synced')->assertJsonPath('sale_id', $sale['id']);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertConflict()->assertJsonPath('reason', 'duplicate_payload');
        $this->assertDatabaseCount('pos_offline_sales', 0);
        $this->assertDatabaseCount('sales_vouchers', 1);
    }

    public function test_second_device_conflict_and_manual_retry_record_original_bill_and_stock(): void
    {
        [$device, $bill, $product] = $this->counter('goods');
        $this->receiveStock($device, $product);
        [$otherDevice, $otherBill] = $this->anotherDevice($device, $bill);
        foreach ([$device, $otherDevice] as $registered) {
            $this->postJson(self::URL, $registered + ['action' => 'register'])->assertOk();
        }

        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $this->postJson(self::URL, $otherDevice + $otherBill + ['action' => 'submit'])
            ->assertConflict()->assertJsonPath('reason', 'stock_conflict')
            ->assertJsonPath('details.product_id', $product->id)
            ->assertJsonPath('details.requested_quantity', 1)
            ->assertJsonPath('details.available_quantity', 0)
            ->assertJsonStructure(['verified_at']);
        $this->assertDatabaseCount('sales_vouchers', 1);

        $this->receiveStock($device, $product);
        $result = $this->postJson(self::URL, $otherDevice + $otherBill + ['action' => 'submit', 'manual_retry' => true])
            ->assertOk()->json();
        $events = DB::table('pos_offline_stock_events')->where('transaction_uuid', $otherBill['transaction_uuid'])->orderBy('id')->get();
        $this->assertSame(['conflict', 'posted'], $events->pluck('outcome')->all());
        $this->assertSame('manual_retry', $events[1]->action);
        $this->assertSame($otherBill['temporary_reference'], $events[1]->temporary_reference);
        $this->assertSame($otherDevice['operator_id'], (int) $events[1]->operator_id);
        $this->assertSame($result['invoice_number'], $events[1]->invoice_number);
        $this->assertEquals(1, json_decode($events[1]->stock_before, true)[0]['saleable_on_hand']);
        $this->assertEquals(0, json_decode($events[1]->stock_after, true)[0]['saleable_on_hand']);
        $this->assertDatabaseCount('sales_vouchers', 2);
    }

    public function test_online_sale_wins_against_stale_offline_stock_and_negative_policy_still_applies(): void
    {
        [$device, $bill, $product] = $this->counter('goods');
        $this->receiveStock($device, $product);
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $this->postJson('/app/sales/invoices', $bill['payload'])->assertCreated();
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])
            ->assertConflict()->assertJsonPath('details.available_quantity', 0);

        $product->update(['allow_negative_stock' => true]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit', 'manual_retry' => true])->assertOk();
        $event = DB::table('pos_offline_stock_events')->where('transaction_uuid', $bill['transaction_uuid'])->where('outcome', 'posted')->first();
        $this->assertEquals(-1, json_decode($event->stock_after, true)[0]['saleable_on_hand']);
        $this->assertDatabaseCount('sales_vouchers', 2);
    }

    public function test_warehouse_and_branch_stock_are_isolated_and_revoked_device_is_rejected(): void
    {
        [$device, $bill, $product] = $this->counter('goods');
        $this->receiveStock($device, $product);
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $otherWarehouse = Warehouse::query()->create([
            'business_id' => $device['business_id'], 'branch_id' => $device['branch_id'],
            'name' => 'Empty warehouse', 'code' => 'E', 'status' => 'active',
        ]);
        [$otherDevice, $otherBill] = $this->anotherDevice(array_replace($device, ['warehouse_id' => $otherWarehouse->id]), $bill);
        $this->postJson(self::URL, $otherDevice + ['action' => 'register'])->assertOk();
        $this->postJson(self::URL, $otherDevice + $otherBill + ['action' => 'submit'])
            ->assertConflict()->assertJsonPath('details.available_quantity', 0);
        $branch = Branch::query()->create([
            'business_id' => $device['business_id'], 'name' => 'Other branch', 'code' => 'O', 'status' => 'active',
        ]);
        $warehouse = Warehouse::query()->create([
            'business_id' => $device['business_id'], 'branch_id' => $branch->id, 'name' => 'Other store', 'code' => 'X', 'status' => 'active',
        ]);
        $this->withSession(['branch_id' => $branch->id]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertForbidden()->assertJsonPath('reason', 'scope_changed');
        [$branchDevice, $branchBill] = $this->anotherDevice(array_replace($device, ['branch_id' => $branch->id, 'warehouse_id' => $warehouse->id]), $bill);
        $this->postJson(self::URL, $branchDevice + ['action' => 'register'])->assertOk();
        $this->postJson(self::URL, $branchDevice + $branchBill + ['action' => 'submit'])
            ->assertConflict()->assertJsonPath('details.available_quantity', 0);
        $this->withSession(['branch_id' => $device['branch_id']]);
        DB::table('pos_offline_devices')->where('device_uuid', $device['device_uuid'])->update(['revoked_at' => now()]);
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertForbidden()->assertJsonPath('reason', 'device_unauthorized');
        $this->assertDatabaseHas('pos_offline_stock_events', ['transaction_uuid' => $bill['transaction_uuid'], 'reason' => 'device_unauthorized']);
        $this->assertDatabaseCount('sales_vouchers', 0);
        $this->assertDatabaseCount('stock_ledgers', 1);
    }

    public function test_variant_conflict_reports_sellable_stock_after_active_reservations(): void
    {
        [$device, $bill, $product] = $this->counter('goods');
        $variant = $product->variantItems()->create(['business_id' => $device['business_id'], 'sku' => 'HELD']);
        $other = $product->variantItems()->create(['business_id' => $device['business_id'], 'sku' => 'FREE']);
        $this->receiveStock($device, $product, $variant->id);
        $this->receiveStock($device, $product, $other->id);
        DB::table('stock_reservations')->insert([
            'business_id' => $device['business_id'], 'branch_id' => $device['branch_id'], 'warehouse_id' => $device['warehouse_id'],
            'product_id' => $product->id, 'product_variant_id' => $variant->id,
            'reserved_quantity' => 1, 'fulfilled_quantity' => 0, 'released_quantity' => 0,
            'reference_type' => Product::class, 'reference_id' => $product->id, 'status' => 'active',
        ]);
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();
        $bill['payload']['items'][0]['product_variant_id'] = $variant->id;
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertConflict()
            ->assertJsonPath('details.product_variant_id', $variant->id)->assertJsonPath('details.variant_sku', 'HELD')
            ->assertJsonPath('details.available_quantity', 0)->assertJsonPath('details.measure', 'available_to_sell');
        $bill['payload']['items'][0]['product_variant_id'] = $other->id;
        $bill['transaction_uuid'] = (string) Str::uuid();
        $bill['temporary_reference'] = substr($bill['temporary_reference'], 0, -1).'2';
        $this->postJson(self::URL, $device + $bill + ['action' => 'submit'])->assertOk();
        $this->assertDatabaseHas('stock_ledgers', ['product_variant_id' => $other->id, 'transaction_type' => 'sale']);
        $this->assertDatabaseMissing('stock_ledgers', ['product_variant_id' => $variant->id, 'transaction_type' => 'sale']);
    }

    public function test_a_fixed_pack_and_a_pack_mrp_post_with_the_money_taken_offline(): void
    {
        [$device, $bill, $product] = $this->counter();
        $product->update(['mrp' => 700, 'sale_packs' => [
            ['quantity' => 0.15, 'label' => '150 g jar', 'pack_price' => 100, 'mrp' => 120, 'pack_cost' => 60],
            ['quantity' => 0.5, 'label' => '500 g', 'rate' => 90, 'mrp' => 95],
        ]]);
        $this->postJson(self::URL, $device + ['action' => 'register'])->assertOk();

        // Three jars at 100 each, plus 6% tax.
        $jars = $bill;
        $jars['grand_total'] = 318;
        $jars['payload']['payments'][0]['amount'] = 318;
        $jars['payload']['items'][0] = [
            'product_id' => $product->id, 'quantity' => 0.45, 'selling_rate' => 666.67, 'mrp' => 120, 'gst_rate' => 5, 'cess_rate' => 1,
            'pack_snapshot' => ['factor' => 0.15, 'count' => 3, 'price' => 100, 'label' => '150 g jar'],
        ];
        $this->postJson(self::URL, $device + $jars + ['action' => 'submit'])->assertOk();
        $this->assertDatabaseHas('sales_vouchers', ['grand_total' => 318]);
        $this->assertDatabaseHas('sales_items', ['product_id' => $product->id, 'mrp' => 120]);

        // A smaller quantity with its own MRP; any other MRP still needs a review.
        $half = $bill;
        $half['transaction_uuid'] = (string) Str::uuid();
        $half['temporary_reference'] = substr($half['temporary_reference'], 0, -1).'2';
        $half['grand_total'] = 48;
        $half['payload']['payments'][0]['amount'] = 48;
        $half['payload']['items'][0] = ['product_id' => $product->id, 'quantity' => 0.5, 'selling_rate' => 90, 'mrp' => 99, 'gst_rate' => 5, 'cess_rate' => 1];
        $this->postJson(self::URL, $device + $half + ['action' => 'submit'])->assertConflict()->assertJsonPath('reason', 'product_changed');
        $half['payload']['items'][0]['mrp'] = 95;
        $this->postJson(self::URL, $device + $half + ['action' => 'submit'])->assertOk();
        $this->assertDatabaseCount('sales_vouchers', 2);
    }

    public function test_catalog_keeps_pack_cost_and_packing_materials_away_from_the_counter(): void
    {
        [$device, , $product] = $this->counter();
        $product->update(['sale_packs' => [['quantity' => 0.15, 'label' => '150 g jar', 'pack_price' => 100, 'pack_cost' => 60, 'packing_cost' => 4]]]);
        Product::query()->create([
            'business_id' => $device['business_id'], 'company_id' => $device['business_id'], 'name' => 'Empty jar', 'sku' => 'JAR',
            'status' => 'active', 'is_packing_material' => true,
        ]);
        $scope = array_intersect_key($device, array_flip(['business_id', 'operator_id', 'branch_id', 'warehouse_id']));

        $this->getJson('/app/sales/pos/offline-catalog?'.http_build_query($scope + ['section' => 'products']))->assertOk()
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.sale_packs.0.pack_price', 100)
            ->assertJsonMissingPath('items.0.sale_packs.0.pack_cost')
            ->assertJsonMissingPath('items.0.sale_packs.0.packing_cost')->assertJsonPath('items.0.requires_packing_selection', false);
    }

    private function receiveStock(array $scope, Product $product, ?int $variant = null): void
    {
        StockLedger::query()->create(array_intersect_key($scope, array_flip(['business_id', 'branch_id', 'warehouse_id'])) + [
            'product_id' => $product->id, 'product_variant_id' => $variant, 'transaction_type' => 'opening_stock', 'reference_type' => Product::class,
            'reference_id' => $product->id, 'quantity_in' => 1, 'quantity_out' => 0, 'unit_cost' => 10, 'stock_value' => 10,
        ]);
    }

    private function anotherDevice(array $scope, array $bill): array
    {
        $this->grantPilot($scope);
        $scope['device_uuid'] = (string) Str::uuid();
        $bill['transaction_uuid'] = (string) Str::uuid();
        $bill['temporary_reference'] = 'OFF-'.strtoupper(str_replace('-', '', $scope['device_uuid'])).'-000001';
        $bill['payload']['branch_id'] = $scope['branch_id'];
        $bill['payload']['warehouse_id'] = $scope['warehouse_id'];

        return [$scope, $bill];
    }

    private function grantPilot(array $scope): void
    {
        DB::table('pos_offline_pilots')->updateOrInsert(
            array_intersect_key($scope, array_flip(['business_id', 'operator_id', 'branch_id', 'warehouse_id'])),
            ['enabled' => true, 'updated_by' => $scope['operator_id']],
        );
    }

    private function counter(string $type = 'service', bool $grantPilot = true): array
    {
        config(['pos.offline_enabled' => true]);
        $business = DB::table('companies')->insertGetId(['name' => 'Offline shop']);
        $user = $this->createAccessibleUser($business);
        $branch = Branch::query()->create(['business_id' => $business, 'name' => 'Main', 'code' => 'M', 'status' => 'active']);
        $warehouse = Warehouse::query()->create(['business_id' => $business, 'branch_id' => $branch->id, 'name' => 'Store', 'code' => 'W', 'status' => 'active']);
        $this->actingAs($user)->withSession(['business_id' => $business, 'branch_id' => $branch->id]);
        $product = Product::query()->create([
            'business_id' => $business, 'company_id' => $business, 'name' => 'Sample', 'sku' => 'S-1', 'status' => 'active',
            'product_type' => $type, 'item_type' => $type === 'goods' ? 'stock' : 'non_stock', 'gst_rate' => 5, 'cess_rate' => 1,
            'selling_price' => 100, 'track_inventory' => true,
        ]);
        $cash = PaymentMethod::query()->create(['business_id' => $business, 'name' => 'Cash', 'type' => 'cash', 'status' => 'active']);
        $device = [
            'business_id' => $business, 'operator_id' => $user->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'device_uuid' => (string) Str::uuid(), 'device_secret' => str_repeat('a', 64),
        ];
        $bill = [
            'transaction_uuid' => (string) Str::uuid(),
            'temporary_reference' => 'OFF-'.strtoupper(str_replace('-', '', $device['device_uuid'])).'-000001',
            'created_at' => now()->subSecond()->toIso8601String(), 'grand_total' => 106,
            'payload' => [
                'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'invoice_date' => now()->toDateString(),
                'status' => 'approved', 'sale_type' => 'cash', 'invoice_type' => 'retail_invoice', 'tax_type' => 'intrastate',
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'selling_rate' => 100, 'gst_rate' => 5, 'cess_rate' => 1]],
                'payments' => [['payment_method_id' => $cash->id, 'amount' => 106]],
            ],
        ];

        if ($grantPilot) {
            $this->grantPilot($device);
        }

        return [$device, $bill, $product];
    }
}
