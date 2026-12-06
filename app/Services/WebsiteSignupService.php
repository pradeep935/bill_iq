<?php

namespace App\Services;

use App\Mail\NewSignupNoticeMail;
use App\Mail\WelcomeAccountMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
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
    public function register(string $name, string $mobile, string $email): ?array
    {
        $email = strtolower(trim($email));
        if (User::query()->where('email', $email)->exists()) {
            return null;
        }

        $password = $this->newPassword();

        // The email goes out inside the transaction: if it cannot be sent, nothing is kept and
        // the person can simply try again instead of owning an account they cannot open.
        $result = DB::transaction(function () use ($name, $mobile, $email, $password) {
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

            Mail::to($email)->send(new WelcomeAccountMail($name, $email, $password, url('/login')));

            return ['user' => $user, 'company_id' => (int) $made['company']->id];
        });

        $this->tellSales($name, $mobile, $email);

        return $result;
    }

    /** The account already exists by now, so a failure here is only logged, never shown to the visitor. */
    private function tellSales(string $name, string $mobile, string $email): void
    {
        $to = (string) config('services.website_signup.notify');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        try {
            Mail::to($to)->send(new NewSignupNoticeMail($name, $mobile, $email, url('/login')));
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
