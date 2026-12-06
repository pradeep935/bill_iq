<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithCompanyAccess;
use Tests\TestCase;

class LogoutTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithCompanyAccess;

    public function test_logout_from_inside_the_app_leaves_with_a_full_page_load(): void
    {
        $businessId = DB::table('companies')->insertGetId(['name' => 'Logout Co', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->createAccessibleUser($businessId, ['role_id' => 2]);

        // Inertia click: the browser must be told to do a full visit, not to show the login page in a pop-up.
        $this->actingAs($user)->post('/logout', [], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location');
        $this->assertGuest();

        // A plain request still gets the normal redirect.
        $user2 = $this->createAccessibleUser($businessId, ['role_id' => 2]);
        $this->actingAs($user2)->post('/logout')->assertRedirect('/');
    }

    public function test_a_click_after_the_session_ended_goes_to_the_login_page_with_a_full_load(): void
    {
        $this->get('/app', ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location');
    }
}
