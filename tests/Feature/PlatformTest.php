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

        $owner = User::factory()->create(['role_id' => 2, 'is_active' => 1, 'status' => 'active']);
        $this->actingAs($owner)->get('/app/platform')->assertForbidden();
    }
}
