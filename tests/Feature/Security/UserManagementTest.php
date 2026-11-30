<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_user_and_action_is_audited(): void
    {
        $admin = User::factory()->admin()->create();
        $rol = Role::firstOrCreate(['nombre' => 'Asesor']);

        $this->actingAs($admin)->post('/admin/users', [
            'nombre' => 'Ana',
            'apellido' => 'Pérez',
            'email' => 'ana@example.com',
            'password' => 'ClaveSegura123',
            'rol_id' => $rol->id,
        ])->assertRedirect('/admin/users');

        $user = User::where('email', 'ana@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('ClaveSegura123', $user->password));

        $log = AuditLog::where('action', 'user.created')->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertStringNotContainsString('ClaveSegura123', json_encode($log->changes));
    }

    public function test_admin_can_deactivate_and_change_role(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->role('Asesor')->create();
        $supervisor = Role::firstOrCreate(['nombre' => 'Supervisor']);

        $this->actingAs($admin)->put("/admin/users/{$user->id}", [
            'nombre' => $user->nombre,
            'apellido' => $user->apellido,
            'email' => $user->email,
            'rol_id' => $supervisor->id,
            'activo' => false,
        ])->assertRedirect('/admin/users');

        $user->refresh();
        $this->assertFalse($user->activo);
        $this->assertSame($supervisor->id, $user->rol_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.updated', 'auditable_id' => $user->id]);
    }

    public function test_admin_cannot_lock_themselves_out(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put("/admin/users/{$admin->id}", [
            'nombre' => $admin->nombre,
            'apellido' => $admin->apellido,
            'email' => $admin->email,
            'rol_id' => $admin->rol_id,
            'activo' => false,
        ])->assertSessionHasErrors('rol_id');

        $this->assertTrue($admin->fresh()->activo);
    }

    public function test_seeder_never_uses_a_default_password(): void
    {
        $this->seed();

        $admin = User::where('email', env('ADMIN_EMAIL', 'admin@example.com'))->firstOrFail();

        $this->assertFalse(Hash::check('password', $admin->password));
        $this->assertTrue($admin->isSuperAdmin());
    }
}
