<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::firstOrCreate(['nombre' => 'Superadministrador'], ['descripcion' => 'Accesos críticos y configuración global']);
        Role::firstOrCreate(['nombre' => 'Administrador'], ['descripcion' => 'Gestión diaria del equipo y las conversaciones']);
        Role::firstOrCreate(['nombre' => 'Asesor'], ['descripcion' => 'Atiende chats, pedidos y promociones']);
        Role::firstOrCreate(['nombre' => 'Repartidor'], ['descripcion' => 'Gestiona envíos y entregas']);
        Role::firstOrCreate(['nombre' => 'Almacén'], ['descripcion' => 'Controla inventario y productos']);
        Role::firstOrCreate(['nombre' => 'Supervisor'], ['descripcion' => 'Supervisa agentes y reportes']);
    }
}