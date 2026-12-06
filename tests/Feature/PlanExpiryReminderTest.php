<?php

namespace Tests\Feature;

use App\Mail\PlanExpiryMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PlanExpiryReminderTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $end, string $email): int
    {
        $id = DB::table('companies')->insertGetId(['name' => 'Shop ' . $email, 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['role_id' => 2, 'email' => $email, 'is_active' => 1, 'status' => 'active']);
        DB::table('company_user_access')->insert(['company_id' => $id, 'user_id' => $user->id, 'access_role' => 'owner', 'is_default' => 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $plan = DB::table('subscription_plans')->insertGetId(['name' => 'Quarterly', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('business_subscriptions')->insert(['business_id' => $id, 'subscription_plan_id' => $plan, 'billing_cycle' => 'trial', 'starts_at' => now()->toDateString(), 'ends_at' => $end, 'trial_ends_at' => $end, 'status' => 'trial', 'amount' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_reminds_two_days_before_the_end_and_only_once(): void
    {
        Mail::fake();
        Cache::flush();
        $this->company(now()->addDays(2)->toDateString(), 'soon@example.com');
        $this->company(now()->addDays(5)->toDateString(), 'later@example.com');
        $this->company(now()->subDay()->toDateString(), 'gone@example.com');

        $this->artisan('plans:remind')->assertSuccessful();
        Mail::assertSent(PlanExpiryMail::class, 1);
        Mail::assertSent(PlanExpiryMail::class, fn ($m) => $m->hasTo('soon@example.com') && $m->trial && $m->daysLeft === 2);

        $this->artisan('plans:remind')->assertSuccessful();
        Mail::assertSent(PlanExpiryMail::class, 1);
    }
}
