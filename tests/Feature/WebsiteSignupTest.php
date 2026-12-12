<?php

namespace Tests\Feature;

use App\Mail\NewSignupNoticeMail;
use App\Mail\WelcomeAccountMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WebsiteSignupTest extends TestCase
{
    use RefreshDatabase;

    private array $body = ['name' => 'Asha Verma', 'mobile' => '9876543210', 'email' => 'Asha@Example.com'];

    private function post_(array $body, ?string $key = 'secret-key')
    {
        return $this->postJson('/api/website/signup', $body, $key === null ? [] : ['X-Signup-Key' => $key]);
    }

    public function test_it_is_off_without_a_key_and_refuses_a_wrong_key(): void
    {
        config(['services.website_signup.key' => '']);
        $this->post_($this->body)->assertNotFound();

        config(['services.website_signup.key' => 'secret-key']);
        $this->post_($this->body, null)->assertForbidden();
        $this->post_($this->body, 'wrong')->assertForbidden();
        $this->assertSame(0, User::query()->count());
    }

    public function test_signup_records_the_plan_asked_for_as_a_trial(): void
    {
        config(['services.website_signup.key' => 'secret-key']);
        Mail::fake();

        $this->post_($this->body + ['plan' => 'quarterly'])->assertCreated();
        $companyId = User::query()->where('email', 'asha@example.com')->value('tenant_id');
        $sub = DB::table('business_subscriptions')->where('business_id', $companyId)->first();
        $this->assertSame('trial', $sub->status);
        $this->assertSame('Quarterly', DB::table('subscription_plans')->where('id', $sub->subscription_plan_id)->value('name'));
        $this->assertSame(now()->addDays(7)->toDateString(), substr((string) $sub->ends_at, 0, 10));
        $this->post_(['name' => 'B', 'mobile' => '9876543211', 'email' => 'b@example.com', 'plan' => 'gold'])->assertStatus(422);
    }

    public function test_signup_makes_a_working_account_and_emails_the_login(): void
    {
        config(['services.website_signup.key' => 'secret-key']);
        Mail::fake();

        $this->post_($this->body)->assertCreated();

        $user = User::query()->where('email', 'asha@example.com')->firstOrFail();
        $this->assertSame(2, (int) $user->role_id);
        $this->assertSame('9876543210', $user->phone);
        $this->assertNotNull($user->tenant_id);
        $this->assertSame(1, DB::table('branches')->where('business_id', $user->tenant_id)->count());
        $this->assertSame(1, DB::table('warehouses')->where('business_id', $user->tenant_id)->count());
        $this->assertSame(1, DB::table('accounting_periods')->where('business_id', $user->tenant_id)->count());
        $this->assertDatabaseHas('company_user_access', ['user_id' => $user->id, 'company_id' => $user->tenant_id]);

        $password = null;
        Mail::assertSent(NewSignupNoticeMail::class, fn (NewSignupNoticeMail $mail) => $mail->hasTo('sales@billiq.co.in') && $mail->email === 'asha@example.com');
        Mail::assertSent(WelcomeAccountMail::class, function (WelcomeAccountMail $mail) use (&$password) {
            $password = $mail->password;
            return $mail->hasTo('asha@example.com') && strlen($mail->password) === 12;
        });
        $this->assertTrue(Hash::check($password, $user->password));

        // The emailed details really open the app.
        // A browser tab is refused; the installed app (app_mode) may log in.
        $this->post('/login', ['username' => 'asha@example.com', 'password' => $password])->assertSessionHas('failure');
        $this->assertGuest();
        $this->post('/login', ['username' => 'asha@example.com', 'password' => $password, 'app_mode' => '1'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_same_email_cannot_sign_up_twice_and_bad_input_is_refused(): void
    {
        config(['services.website_signup.key' => 'secret-key']);
        Mail::fake();

        $this->post_($this->body)->assertCreated();
        $this->post_(array_merge($this->body, ['email' => 'ASHA@example.com']))->assertStatus(409)->assertJson(['exists' => true]);
        $this->assertSame(1, User::query()->count());

        $this->post_(array_merge($this->body, ['email' => 'new@example.com', 'mobile' => '12345']))->assertStatus(422)->assertJsonValidationErrors('mobile');
        $this->post_(array_merge($this->body, ['email' => 'not-an-email']))->assertStatus(422)->assertJsonValidationErrors('email');
        $this->post_(['name' => '', 'mobile' => '', 'email' => ''])->assertStatus(422);
    }

    public function test_nothing_is_kept_when_the_email_cannot_be_sent(): void
    {
        config(['services.website_signup.key' => 'secret-key']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->post_($this->body)->assertStatus(502);

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, DB::table('companies')->count());
    }
}
