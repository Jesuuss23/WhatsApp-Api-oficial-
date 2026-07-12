<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::create(['nombre' => 'Administrador', 'descripcion' => 'Acceso total al sistema']);
        Role::create(['nombre' => 'Asesor', 'descripcion' => 'Atiende chats, pedidos y promociones']);
        Role::create(['nombre' => 'Supervisor', 'descripcion' => 'Supervisa agentes y reportes']);
    }
}