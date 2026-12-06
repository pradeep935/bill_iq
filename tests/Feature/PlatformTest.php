<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admin_sees_platform(): void
    {
        DB::table('companies')->insert(['name' => 'Alpha Co', 'created_at' => now(), 'updated_at' => now()]);
        $super = User::factory()->create(['tenant_id' => null, 'role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $this->actingAs($super)->get('/app/platform')->assertOk()->assertSee('Alpha Co');

        $this->actingAs($super)->get('/app/platform?view=crm')->assertOk()->assertSee('CRM');

        $this->actingAs($super)->get('/app/platform/plans')->assertOk()->assertSee('Quarterly')->assertSee('Free Trial');
        $this->assertSame(4, DB::table('subscription_plans')->count());
        $this->actingAs($super)->post('/app/platform/plans', ['name' => 'Gold', 'status' => 'active'])->assertRedirect();
        $this->assertSame(1, DB::table('subscription_plans')->where('name', 'Gold')->count());
        $q = DB::table('subscription_plans')->where('name', 'Quarterly')->first();
        $this->actingAs($super)->put("/app/platform/plans/{$q->id}", ['name' => 'Quarterly', 'status' => 'active', 'quarterly_price' => 1199])->assertRedirect();
        $this->getJson('/api/website/plans')->assertOk()->assertJsonPath('quarterly', 1199)->assertJsonPath('monthly', 349)->assertJsonPath('trial_days', 7);
        $this->assertSame(0, (int) DB::table('subscription_plans')->where('name', 'Monthly')->value('user_limit'));
        $this->actingAs($super)->get('/app/setup/saas')->assertRedirect('/app/platform/plans');

        $owner = User::factory()->create(['role_id' => 2, 'is_active' => 1, 'status' => 'active']);
        $this->actingAs($owner)->get('/app/platform')->assertForbidden();
        $this->actingAs($owner)->get('/app/platform/plans')->assertForbidden();
    }

    public function test_super_admin_can_add_edit_and_suspend_company(): void
    {
        DB::table('companies')->insert(['name' => 'Base Co', 'created_at' => now(), 'updated_at' => now()]);
        $super = User::factory()->create(['tenant_id' => null, 'role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $this->actingAs($super)->post('/app/platform/companies', ['name' => 'New Co', 'phone' => '9876543210'])->assertRedirect();
        $id = DB::table('companies')->where('name', 'New Co')->value('id');
        $this->assertNotNull($id);

        $this->actingAs($super)->put("/app/platform/companies/{$id}", ['name' => 'Renamed Co'])->assertRedirect();
        $this->assertSame('Renamed Co', DB::table('companies')->where('id', $id)->value('name'));

        $owner = User::factory()->create(['role_id' => 2, 'is_active' => 1, 'status' => 'active']);
        DB::table('company_user_access')->insert(['company_id' => $id, 'user_id' => $owner->id, 'access_role' => 'owner', 'is_default' => 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($super)->post("/app/platform/companies/{$id}/status", ['action' => 'suspend'])->assertRedirect();
        $this->assertSame('suspended', DB::table('company_user_access')->where('user_id', $owner->id)->value('status'));
        $this->actingAs($super)->post("/app/platform/companies/{$id}/status", ['action' => 'activate'])->assertRedirect();
        $this->assertSame('active', DB::table('company_user_access')->where('user_id', $owner->id)->value('status'));

        $this->actingAs($super)->post("/app/platform/companies/{$id}/followups", ['channel' => 'whatsapp', 'stage' => 'contacted', 'note' => 'Called'])->assertRedirect();
        $this->assertSame(1, DB::table('platform_followups')->where('company_id', $id)->count());
        $this->actingAs($super)->get('/app/platform')->assertOk()->assertSee('Renamed Co');

        DB::table('company_user_access')->where('user_id', $owner->id)->update(['status' => 'active']);
        $this->actingAs($super)->post("/app/platform/companies/{$id}/plan", ['name' => 'Starter', 'billing_cycle' => 'yearly', 'starts_at' => '2026-12-01', 'ends_at' => '2027-12-01', 'amount' => 999])->assertRedirect();
        $this->assertSame('active', DB::table('business_subscriptions')->where('business_id', $id)->value('status'));
        $this->actingAs($super)->get('/app/platform')->assertOk()->assertSee('Starter');

        $before = substr((string) DB::table('business_subscriptions')->where('business_id', $id)->value('ends_at'), 0, 10);
        $this->actingAs($super)->post("/app/platform/companies/{$id}/extend", ['days' => 10])->assertRedirect();
        $this->assertSame(\Illuminate\Support\Carbon::parse($before)->addDays(10)->toDateString(), substr((string) DB::table('business_subscriptions')->where('business_id', $id)->value('ends_at'), 0, 10));

        $this->actingAs($owner)->post('/app/platform/companies', ['name' => 'Hack'])->assertForbidden();
    }
}
