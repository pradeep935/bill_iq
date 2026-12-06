<?php

namespace Tests\Feature;

use App\Mail\PaymentReminderMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class PaymentReminderEmailTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', $parts));
        }
    }

    public function test_reminder_goes_by_email_and_is_refused_without_an_address_or_balance(): void
    {
        Mail::fake();
        $businessId = DB::table('companies')->insertGetId(['name' => 'Bill IQ Test', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 1]);
        $this->grantCompanyAccess($user, $businessId, 'owner');
        Auth::login($user);
        session(['business_id' => $businessId]);
        $make = fn (string $name, ?string $email) => DB::table('customers')->insertGetId(['company_id' => $businessId, 'name' => $name, 'business_id' => $businessId, 'customer_name' => $name, 'email' => $email, 'mobile' => '9999999999', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $withMail = $make('Has Mail', 'buyer@example.com');
        $noMail = $make('No Mail', null);
        DB::table('sales_vouchers')->insert(['business_id' => $businessId, 'customer_id' => $withMail, 'voucher_number' => 'INV-1', 'invoice_number' => 'INV-1', 'invoice_date' => now()->subDays(10)->toDateString(), 'status' => 'approved', 'grand_total' => 500, 'balance_amount' => 500, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sales_vouchers')->insert(['business_id' => $businessId, 'customer_id' => $noMail, 'voucher_number' => 'INV-2', 'invoice_number' => 'INV-2', 'invoice_date' => now()->toDateString(), 'status' => 'approved', 'grand_total' => 100, 'balance_amount' => 100, 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($user)->withSession(['business_id' => $businessId])->postJson("/app/sales/payment-reminders/{$withMail}/email")->assertOk();
        Mail::assertSent(PaymentReminderMail::class, fn ($mail) => $mail->hasTo('buyer@example.com') && str_contains($mail->body, 'INV-1'));
        $this->assertSame('sent', DB::table('document_share_logs')->where('channel', 'email')->value('status'));

        $this->actingAs($user)->withSession(['business_id' => $businessId])->postJson("/app/sales/payment-reminders/{$noMail}/email")->assertStatus(422);
        Mail::assertSentCount(1);
    }
}
