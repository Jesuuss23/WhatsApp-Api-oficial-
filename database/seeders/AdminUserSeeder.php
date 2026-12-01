<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Crea el primer administrador. Usa ADMIN_EMAIL y ADMIN_PASSWORD del .env;
 * si no hay contraseña definida genera una aleatoria y la muestra una sola vez.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('ADMIN_EMAIL', 'admin@example.com');

        if (User::where('email', $email)->exists()) {
            $this->command?->info("El administrador {$email} ya existe, no se modifica.");

            return;
        }

        $password = env('ADMIN_PASSWORD') ?: Str::password(16);

        User::create([
            'nombre'   => 'Administrador',
            'apellido' => 'Principal',
            'name'     => 'Administrador Principal',
            'email'    => $email,
            'password' => $password,
            'rol_id'   => Role::where('nombre', 'Superadministrador')->value('id'),
            'activo'   => true,
        ]);

        if (! env('ADMIN_PASSWORD')) {
            $this->command?->warn("Administrador creado: {$email}");
            $this->command?->warn("Contraseña temporal: {$password}  (cámbiala al ingresar)");
        }
    }
}
