<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use App\Models\Role;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $adminRole = Role::where('nombre', 'Administrador')->first();

        User::create([
            'nombre'    => 'Admin',
            'apellido'  => 'Principal',
            'name'      => 'Admin Principal', 
            'email'     => 'admin@admin.com',
            'password'  => bcrypt('password'),
            'rol_id'    => $adminRole ? $adminRole->id : null,
            'activo'    => true,
        ]);
    }
}