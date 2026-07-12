<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;
use App\Models\Tag;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        Role::create(['nombre' => 'Administrador', 'descripcion' => 'Acceso total al sistema']);
        Role::create(['nombre' => 'Asesor', 'descripcion' => 'Atiende chats, pedidos y promociones']);
        Role::create(['nombre' => 'Supervisor', 'descripcion' => 'Supervisa agentes y reportes']);
        Tag::firstOrCreate(['nombre' => 'Cliente VIP'], ['color_hex' => '#FFD700']);
        Tag::firstOrCreate(['nombre' => 'Interesado'], ['color_hex' => '#3498DB']);
        Tag::firstOrCreate(['nombre' => 'Soporte'], ['color_hex' => '#E74C3C']);
    }
}