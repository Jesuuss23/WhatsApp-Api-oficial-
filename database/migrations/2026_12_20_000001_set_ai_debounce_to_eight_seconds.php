<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La IA espera entre 7 y 8 segundos sin mensajes nuevos antes de responder
 * todo junto. Las configuraciones con menos espera pasan a 8 segundos.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ai_settings')->where('debounce_seconds', '<', 7)->update(['debounce_seconds' => 8]);
    }

    public function down(): void
    {
        // Sin vuelta atrás: no se sabe qué valor tenía cada instalación.
    }
};
