<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dos niveles de administración. El rol que tenía acceso total pasa a
 * llamarse «Superadministrador» (sus usuarios no pierden nada) y se crea
 * «Administrador» para la gestión diaria del equipo y las conversaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $super = DB::table('roles')->where('nombre', 'Superadministrador')->first();
        $admin = DB::table('roles')->where('nombre', 'Administrador')->first();

        if (! $super && $admin) {
            DB::table('roles')->where('id', $admin->id)->update([
                'nombre' => 'Superadministrador',
                'descripcion' => 'Accesos críticos y configuración global',
                'updated_at' => $now,
            ]);
        } elseif (! $super) {
            DB::table('roles')->insert(['nombre' => 'Superadministrador', 'descripcion' => 'Accesos críticos y configuración global', 'created_at' => $now, 'updated_at' => $now]);
        }

        if (! DB::table('roles')->where('nombre', 'Administrador')->exists()) {
            DB::table('roles')->insert(['nombre' => 'Administrador', 'descripcion' => 'Gestión diaria del equipo y las conversaciones', 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        $super = DB::table('roles')->where('nombre', 'Superadministrador')->first();
        $admin = DB::table('roles')->where('nombre', 'Administrador')->first();
        if (! $super) {
            return;
        }
        // Los Administradores vuelven al rol único con acceso total.
        if ($admin) {
            DB::table('users')->where('rol_id', $admin->id)->update(['rol_id' => $super->id]);
            DB::table('roles')->where('id', $admin->id)->delete();
        }
        DB::table('roles')->where('id', $super->id)->update(['nombre' => 'Administrador', 'descripcion' => 'Acceso total al sistema']);
    }
};
