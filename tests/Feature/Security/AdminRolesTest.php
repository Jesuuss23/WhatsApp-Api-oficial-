<?php

namespace Tests\Feature\Security;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Dos niveles de administración: el Superadministrador gestiona accesos
 * críticos y configuración global; el Administrador, el día a día.
 */
class AdminRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_old_full_access_role_becomes_superadmin_without_losing_anyone(): void
    {
        DB::table('users')->delete();
        DB::table('roles')->delete();
        $oldId = DB::table('roles')->insertGetId(['nombre' => 'Administrador', 'descripcion' => 'Acceso total al sistema', 'created_at' => now(), 'updated_at' => now()]);
        $owner = User::factory()->create(['rol_id' => $oldId]);

        $migration = include database_path('migrations/2026_12_24_000001_split_superadmin_and_admin_roles.php');
        $migration->up();

        $this->assertSame('Superadministrador', Role::find($oldId)->nombre, 'mismo rol, nuevo nombre');
        $this->assertTrue($owner->fresh()->isSuperAdmin());
        $this->assertTrue(Role::where('nombre', 'Administrador')->exists());

        $migration->up(); // se puede correr dos veces
        $this->assertSame(2, Role::count());

        $migration->down();
        $this->assertSame('Administrador', Role::find($oldId)->nombre);
        $this->assertSame(1, Role::count());
    }

    public function test_the_administrator_runs_the_day_to_day_but_not_critical_settings(): void
    {
        $admin = User::factory()->administrator()->create();

        foreach (['chat.index', 'reports.index', 'admin.users.index', 'campaigns.index', 'settings.alerts.edit', 'ai-settings.index'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertOk();
        }
        foreach (['system.index', 'settings.storage.index', 'settings.whatsapp.edit', 'settings.culqi.edit', 'admin.exports.index', 'catalog.index'] as $route) {
            $this->actingAs($admin)->get(route($route))->assertForbidden();
        }
        $this->assertFalse($admin->isSuperAdmin());
        $this->assertTrue($admin->isAdmin());
    }

    public function test_only_the_superadmin_creates_or_edits_administrators(): void
    {
        $admin = User::factory()->administrator()->create();
        $super = User::factory()->admin()->create();
        $asesor = User::factory()->role('Asesor')->create();
        $adminRole = Role::where('nombre', 'Administrador')->value('id');
        $superRole = Role::where('nombre', 'Superadministrador')->value('id');
        $asesorRole = Role::where('nombre', 'Asesor')->value('id');
        $new = fn (int $rol) => ['nombre' => 'Ana', 'apellido' => 'Ruiz', 'email' => "ana{$rol}@x.pe", 'password' => 'Clave-Segura-2026!', 'rol_id' => $rol];

        $this->actingAs($admin)->get(route('admin.users.index'))->assertInertia(fn ($p) => $p
            ->where('roles', fn ($roles) => collect($roles)->pluck('nombre')->intersect(['Administrador', 'Superadministrador'])->isEmpty())
            ->where('users', fn ($users) => collect($users)->firstWhere('id', $super->id)['editable'] === false
                && collect($users)->firstWhere('id', $asesor->id)['editable'] === true));

        // El Administrador gestiona al equipo…
        $this->actingAs($admin)->post(route('admin.users.store'), $new($asesorRole))->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('admin.users.update', $asesor), ['nombre' => 'Luis', 'apellido' => 'P', 'email' => $asesor->email, 'rol_id' => $asesorRole, 'activo' => true])->assertSessionHasNoErrors();

        // …pero no crea, asciende ni toca administradores.
        $this->actingAs($admin)->post(route('admin.users.store'), $new($superRole))->assertSessionHasErrors('rol_id');
        $this->actingAs($admin)->post(route('admin.users.store'), $new($adminRole))->assertSessionHasErrors('rol_id');
        $this->actingAs($admin)->put(route('admin.users.update', $asesor), ['nombre' => 'Luis', 'apellido' => 'P', 'email' => $asesor->email, 'rol_id' => $superRole, 'activo' => true])->assertSessionHasErrors('rol_id');
        $this->assertSame($asesorRole, $asesor->fresh()->rol_id);
        $this->actingAs($admin)->put(route('admin.users.update', $super), ['nombre' => 'X', 'apellido' => 'Y', 'email' => $super->email, 'rol_id' => $superRole, 'activo' => false])->assertForbidden();
        $this->actingAs($admin)->delete(route('admin.users.two-factor.reset', $super))->assertForbidden();
        $this->assertTrue($super->fresh()->activo);
        $this->assertTrue($super->fresh()->hasTwoFactor());

        // El Superadministrador sí.
        $this->actingAs($super)->post(route('admin.users.store'), $new($adminRole))->assertSessionHasNoErrors();
        $this->assertSame($adminRole, User::where('email', "ana{$adminRole}@x.pe")->value('rol_id'));
        $this->actingAs($super)->delete(route('admin.users.two-factor.reset', $admin))->assertSessionHas('success');
    }

    public function test_the_superadmin_always_needs_a_second_factor(): void
    {
        config(['security.two_factor_roles' => ['Supervisor']]);
        $super = User::factory()->admin()->withoutTwoFactor()->create();

        $this->assertTrue($super->requiresTwoFactor());
        $this->actingAs($super)->get(route('dashboard'))->assertRedirect();
    }
}
