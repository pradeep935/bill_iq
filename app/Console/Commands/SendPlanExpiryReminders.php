<?php

namespace App\Console\Commands;

use App\Mail\PlanExpiryMail;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/** Emails the owner two days before a trial or plan ends. Each end date is reminded only once. */
class SendPlanExpiryReminders extends Command
{
    protected $signature = 'plans:remind {--days=2 : How many days before the end}';
    protected $description = 'Email owners whose trial or plan ends in two days';

    public function handle(): int
    {
        if (!Schema::hasTable('business_subscriptions')) {
            return self::SUCCESS;
        }
        $days = max(0, (int) $this->option('days'));
        $today = now()->startOfDay();

        $current = DB::table('business_subscriptions')
            ->leftJoin('subscription_plans', 'subscription_plans.id', '=', 'business_subscriptions.subscription_plan_id')
            ->select('business_subscriptions.*', 'subscription_plans.name as plan_name')
            ->orderByDesc('business_subscriptions.id')->get()
            ->unique('business_id');

        $sent = 0;
        foreach ($current as $sub) {
            $end = $sub->ends_at ?? $sub->trial_ends_at;
            if (!$end || !in_array($sub->status, ['trial', 'active'], true)) {
                continue;
            }
            $left = (int) $today->diffInDays(Carbon::parse($end)->startOfDay(), false);
            // Within the window and still ahead: a missed day does not lose the reminder.
            if ($left < 0 || $left > $days) {
                continue;
            }
            $key = 'plan-reminder:' . $sub->id . ':' . substr((string) $end, 0, 10);
            if (Cache::has($key) || $this->alreadyLogged($sub->business_id, $key)) {
                continue;
            }
            $owner = DB::table('company_user_access')
                ->join('users', 'users.id', '=', 'company_user_access.user_id')
                ->where('company_user_access.company_id', $sub->business_id)
                ->where('users.role_id', '!=', 1)
                ->orderByRaw("company_user_access.access_role = 'owner' desc")
                ->select('users.name', 'users.email')->first();
            $company = DB::table('companies')->where('id', $sub->business_id)->first();
            $to = $owner->email ?? ($company->email ?? null);
            if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                Mail::to($to)->send(new PlanExpiryMail(
                    $owner->name ?? 'there', $company->name ?? 'your business', $sub->plan_name ?? 'Bill IQ',
                    $sub->status === 'trial', Carbon::parse($end)->format('d M Y'), $left,
                    'https://billiq.co.in/pricing', url('/login'),
                ));
            } catch (\Throwable $e) {
                report($e);
                continue;
            }
            Cache::put($key, 1, now()->addDays(60));
            $this->log($sub->business_id, $key);
            $sent++;
        }
        $this->info("Plan expiry reminders sent: {$sent}");

        return self::SUCCESS;
    }

    private function alreadyLogged(int $companyId, string $key): bool
    {
        return Schema::hasTable('platform_followups')
            && DB::table('platform_followups')->where('company_id', $companyId)->where('note', 'Auto reminder sent (' . $key . ')')->exists();
    }

    /** Shows in the company's follow-up history so the Super Admin can see the reminder went out. */
    private function log(int $companyId, string $key): void
    {
        if (!Schema::hasTable('platform_followups')) {
            return;
        }
        $stage = DB::table('platform_followups')->where('company_id', $companyId)->orderByDesc('id')->value('stage') ?? 'new';
        DB::table('platform_followups')->insert([
            'company_id' => $companyId, 'channel' => 'email', 'stage' => $stage,
            'note' => 'Auto reminder sent (' . $key . ')', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
