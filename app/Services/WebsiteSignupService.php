<?php

namespace App\Services;

use App\Mail\NewSignupNoticeMail;
use App\Mail\WelcomeAccountMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A person fills name, mobile and email on the website. This makes their login and an empty
 * company (financial year, main branch, main warehouse), then emails them the login details.
 */
class WebsiteSignupService
{
    public function __construct(private CompanyOnboardingService $onboarding)
    {
    }

    /** @return array{user: User, company_id: int}|null null when the email already has an account */
    public function register(string $name, string $mobile, string $email, ?string $plan = null): ?array
    {
        $email = strtolower(trim($email));
        if (User::query()->where('email', $email)->exists()) {
            return null;
        }

        $password = $this->newPassword();

        // The email goes out inside the transaction: if it cannot be sent, nothing is kept and
        // the person can simply try again instead of owning an account they cannot open.
        $result = DB::transaction(function () use ($name, $mobile, $email, $password, $plan) {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'phone' => $mobile,
                'password' => Hash::make($password),
                'role_id' => 2,
                'status' => 'active',
                'is_active' => true,
            ]);

            $year = now()->month >= 4 ? now()->year : now()->year - 1;
            $made = $this->onboarding->create([
                'legal_name' => $name . ' Business',
                'state' => '',
                'financial_year' => $year . '-' . substr((string) ($year + 1), -2),
                'period_start_date' => $year . '-04-01',
                'period_end_date' => ($year + 1) . '-03-31',
                'default_branch_name' => 'Main Branch',
                'default_branch_code' => 'MAIN',
                'default_warehouse_name' => 'Main Store',
                'default_warehouse_code' => 'MAIN',
            ], $user);

            $this->startTrial((int) $made['company']->id, $plan);

            Mail::to($email)->send(new WelcomeAccountMail($name, $email, $password, url('/login')));

            return ['user' => $user, 'company_id' => (int) $made['company']->id];
        });

        $this->tellSales($name, $mobile, $email, $plan);

        return $result;
    }

    /** Website plan key => [name, price per cycle, months]. Same prices as the website's pricing page. */
    public const PLANS = ['monthly' => ['Monthly', 349, 1], 'quarterly' => ['Quarterly', 999, 3], 'yearly' => ['Yearly', 3499, 12]];
    private const TRIAL_DAYS = 7;

    /**
     * Records what the visitor asked for, so the Super Admin can see it: a trial of the plan card they
     * clicked, or a plain "Free Trial". It is a trial subscription that ends when the free days end.
     */
    private function startTrial(int $companyId, ?string $plan): void
    {
        if (!Schema::hasTable('business_subscriptions') || !Schema::hasTable('subscription_plans')) {
            return;
        }
        [$label, $price, $months] = self::PLANS[$plan] ?? ['Free Trial', 0, 0];
        $planId = DB::table('subscription_plans')->whereRaw('lower(name) = ?', [strtolower($label)])->value('id')
            ?: DB::table('subscription_plans')->insertGetId([
                'name' => $label,
                'monthly_price' => $months === 1 ? $price : 0,
                'yearly_price' => $months === 12 ? $price : 0,
                'trial_days' => self::TRIAL_DAYS,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        $ends = now()->addDays(self::TRIAL_DAYS)->toDateString();
        DB::table('business_subscriptions')->insert([
            'business_id' => $companyId,
            'subscription_plan_id' => $planId,
            'billing_cycle' => 'trial',
            'starts_at' => now()->toDateString(),
            'ends_at' => $ends,
            'trial_ends_at' => $ends,
            'status' => 'trial',
            'amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The account already exists by now, so a failure here is only logged, never shown to the visitor. */
    private function tellSales(string $name, string $mobile, string $email, ?string $plan = null): void
    {
        $to = (string) config('services.website_signup.notify');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            Mail::to($to)->send(new NewSignupNoticeMail($name, $mobile, $email, url('/login'), self::PLANS[$plan][0] ?? 'Free trial'));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** 12 characters without look-alikes (0/O, 1/l/I), always with a letter and a number. */
    private function newPassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $pick = fn (string $set) => $set[random_int(0, strlen($set) - 1)];
        $chars = [$pick($digits), $pick($digits), $pick($letters)];
        while (count($chars) < 12) {
            $chars[] = $pick($letters . $digits);
        }
        shuffle($chars);

        return implode('', $chars);
    }
}
