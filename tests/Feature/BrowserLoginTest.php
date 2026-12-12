<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BrowserLoginTest extends TestCase
{
    use RefreshDatabase;

    private function person(int $role, array $extra = []): User
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Person', 'email' => "role{$role}-".uniqid().'@example.com', 'role_id' => $role,
            'password' => Hash::make('Secret#123'), 'status' => 'active', 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ] + $extra);

        return User::findOrFail($id);
    }

    private function login(User $user, array $extra = [])
    {
        return $this->post('/login', ['username' => $user->email, 'password' => 'Secret#123'] + $extra);
    }

    public function test_a_normal_user_cannot_log_in_from_a_browser_tab(): void
    {
        $user = $this->person(2);
        $this->login($user)->assertSessionHas('failure');
        $this->assertGuest();
    }

    public function test_the_installed_app_may_log_in(): void
    {
        $user = $this->person(2);
        $this->login($user, ['app_mode' => '1'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_super_admin_may_log_in_from_a_browser_tab(): void
    {
        $user = $this->person(1);
        $this->login($user)->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_user_the_super_admin_allowed_may_log_in_from_a_browser_tab(): void
    {
        $user = $this->person(2, ['browser_login_allowed' => 1]);
        $this->login($user)->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_is_still_just_invalid(): void
    {
        $user = $this->person(2);
        $this->post('/login', ['username' => $user->email, 'password' => 'nope'])->assertSessionHas('failure', 'Invalid email or password');
    }
}
