<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::firstOrCreate(['nombre' => 'Administrador'], ['descripcion' => 'Acceso total al sistema']);
        Role::firstOrCreate(['nombre' => 'Asesor'], ['descripcion' => 'Atiende chats, pedidos y promociones']);
        Role::firstOrCreate(['nombre' => 'Repartidor'], ['descripcion' => 'Gestiona envíos y entregas']);
        Role::firstOrCreate(['nombre' => 'Almacén'], ['descripcion' => 'Controla inventario y productos']);
        Role::firstOrCreate(['nombre' => 'Supervisor'], ['descripcion' => 'Supervisa agentes y reportes']);
    }
}