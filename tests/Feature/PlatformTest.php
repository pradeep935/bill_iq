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

    public function test_the_super_admins_own_workspace_is_not_listed_as_a_client(): void
    {
        $own = DB::table('companies')->insertGetId(['name' => 'Own Workspace', 'created_at' => now(), 'updated_at' => now()]);
        $client = DB::table('companies')->insertGetId(['name' => 'Client Co', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('companies')->insert(['name' => 'Just Added Co', 'created_at' => now(), 'updated_at' => now()]);
        $super = User::factory()->create(['tenant_id' => null, 'role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $owner = User::factory()->create(['role_id' => 2, 'is_active' => 1, 'status' => 'active']);
        foreach ([[$own, $super, 'owner'], [$client, $owner, 'owner']] as [$company, $user, $role]) {
            DB::table('company_user_access')->insert(['company_id' => $company, 'user_id' => $user->id, 'access_role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->actingAs($super)->get('/app/platform')->assertOk()->assertInertia(fn ($page) => $page
            ->where('stats.companies', 2)->where('stats.users', 1)
            ->where('companies', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['Client Co', 'Just Added Co']));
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

    public function test_super_admin_posts_notices_businesses_see_them(): void
    {
        $cid = DB::table('companies')->insertGetId(['name' => 'Base Co', 'created_at' => now(), 'updated_at' => now()]);
        $super = User::factory()->create(['tenant_id' => null, 'role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $owner = User::factory()->create(['role_id' => 2, 'is_active' => 1, 'status' => 'active']);
        DB::table('company_user_access')->insert(['company_id' => $cid, 'user_id' => $owner->id, 'access_role' => 'owner', 'is_default' => 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($super)->get('/app/platform/notices')->assertOk()->assertSee('Government Notices');
        $this->actingAs($owner)->get('/app/platform/notices')->assertForbidden();
        $this->actingAs($owner)->post('/app/platform/notices', ['title' => 'x', 'category' => 'gst', 'is_active' => true])->assertForbidden();

        $this->actingAs($super)->post('/app/platform/notices', ['title' => 'GSTR-3B date extended', 'category' => 'gst', 'is_active' => true, 'link' => 'https://www.gst.gov.in'])->assertRedirect();
        $this->actingAs($super)->post('/app/platform/notices', ['title' => 'Old one', 'category' => 'tax', 'is_active' => true, 'starts_on' => '2020-01-01', 'ends_on' => '2020-02-01'])->assertRedirect();
        $this->actingAs($super)->post('/app/platform/notices', ['title' => 'Hidden one', 'category' => 'general', 'is_active' => false])->assertRedirect();

        $this->actingAs($owner)->getJson('/app/notices/active')->assertOk()
            ->assertJsonCount(1, 'notices')->assertJsonPath('notices.0.title', 'GSTR-3B date extended');

        $id = DB::table('platform_notices')->where('title', 'GSTR-3B date extended')->value('id');
        $this->actingAs($super)->delete("/app/platform/notices/{$id}")->assertRedirect();
        $this->actingAs($owner)->getJson('/app/notices/active')->assertJsonCount(0, 'notices');
    }

    public function test_super_admin_decides_who_may_log_in_from_a_browser(): void
    {
        $id = DB::table('companies')->insertGetId(['name' => 'Gate Co', 'created_at' => now(), 'updated_at' => now()]);
        $super = User::factory()->create(['tenant_id' => null, 'role_id' => 1, 'is_active' => 1, 'status' => 'active']);
        $staff = User::factory()->create(['role_id' => 3, 'is_active' => 1, 'status' => 'active']);
        DB::table('company_user_access')->insert(['company_id' => $id, 'user_id' => $staff->id, 'access_role' => 'staff', 'is_default' => 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($super)->get('/app/platform')->assertOk()->assertSee($staff->email);

        $this->actingAs($super)->post("/app/platform/users/{$staff->id}/browser-login", ['allowed' => true])->assertRedirect();
        $this->assertSame(1, (int) DB::table('users')->where('id', $staff->id)->value('browser_login_allowed'));
        $this->actingAs($super)->post("/app/platform/users/{$staff->id}/browser-login", ['allowed' => false])->assertRedirect();
        $this->assertSame(0, (int) DB::table('users')->where('id', $staff->id)->value('browser_login_allowed'));

        // Nobody else may switch it, and a super admin row is never touched.
        $this->actingAs($staff)->post("/app/platform/users/{$staff->id}/browser-login", ['allowed' => true])->assertForbidden();
        $this->actingAs($super)->post("/app/platform/users/{$super->id}/browser-login", ['allowed' => true])->assertNotFound();
    }
}
