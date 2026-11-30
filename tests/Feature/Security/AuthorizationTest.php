<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_registration_is_disabled(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Intruso',
            'email' => 'intruso@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'intruso@example.com']);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/chat')->assertRedirect('/login');
        $this->get('/admin/users')->assertRedirect('/login');
    }

    public function test_asesor_cannot_access_admin_areas(): void
    {
        $asesor = User::factory()->role('Asesor')->create();

        $this->actingAs($asesor)->get('/admin/users')->assertForbidden();
        $this->actingAs($asesor)->post('/admin/users', [])->assertForbidden();
        $this->actingAs($asesor)->get('/admin/export/download')->assertForbidden();
        $this->actingAs($asesor)->post('/ai-settings/update', ['bot_name' => 'X'])->assertForbidden();
        $this->actingAs($asesor)->get('/automations')->assertForbidden();
    }

    public function test_repartidor_cannot_open_customer_chats(): void
    {
        $repartidor = User::factory()->role('Repartidor')->create();

        $this->actingAs($repartidor)->get('/chat')->assertForbidden();
        $this->actingAs($repartidor)->get('/ai-alerts')->assertForbidden();
    }

    public function test_user_without_role_only_reaches_common_pages(): void
    {
        $user = User::factory()->create(['rol_id' => null]);

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->get('/chat')->assertForbidden();
    }

    public function test_admin_can_access_user_management(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin/users')->assertOk();
    }

    public function test_shared_abilities_reflect_role(): void
    {
        $asesor = User::factory()->role('Asesor')->create();

        $this->actingAs($asesor)->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('auth.rol', 'Asesor')
                ->where('auth.abilities', fn ($abilities) => collect($abilities)->contains('chat')
                    && ! collect($abilities)->contains('users.manage'))
                ->missing('auth.user.password'));
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $user = User::factory()->inactive()->create();

        $this->post('/login', ['email' => $user->email, 'password' => 'password']);

        $this->assertGuest();
    }

    public function test_deactivated_user_is_logged_out_on_next_request(): void
    {
        $user = User::factory()->role('Asesor')->create();
        $this->actingAs($user);

        $user->update(['activo' => false]);

        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_security_headers_are_present(): void
    {
        $this->get('/login')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
