<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginSessionTest extends TestCase
{
    public function test_login_token_is_current_and_uncached(): void
    {
        $page = $this->get('/login')->assertOk();
        $this->assertTrue($page->headers->hasCacheControlDirective('no-store'));
        $token = session()->token();
        $page->assertSee($token);
        $refresh = $this->getJson('/login', ['X-Login-Form' => '1'])
            ->assertOk()->assertExactJson(['token' => $token]);
        $this->assertTrue($refresh->headers->hasCacheControlDirective('no-store'));
    }

    public function test_expired_forms_recover_without_bypassing_csrf(): void
    {
        // Enable the real CSRF middleware for these requests.
        $this->app->instance('env', 'local');
        $this->post('/login', ['_token' => 'stale'])->assertStatus(303)
            ->assertRedirect('/login?browser=1&expired=1');
        $this->get('/login?browser=1&expired=1')->assertSee('Your session expired');
        $this->postJson('/login', ['_token' => 'stale'])->assertStatus(419);
        $this->post('/login', ['_token' => 'stale'], ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', url('/'));
    }
}
