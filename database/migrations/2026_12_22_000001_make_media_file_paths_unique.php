<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada ruta de archivo existe una sola vez en el registro: la ruta (que lleva
 * la huella sha256) es la llave con la que el chat encuentra en qué conexión
 * quedó guardado. Migrar un archivo cambia su conexión, no su ruta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_files', function (Blueprint $table) {
            // Primero el índice nuevo: MySQL no deja quitar el compuesto mientras la llave foránea lo usa.
            $table->index('storage_config_id');
            $table->unique('file_path');
            $table->dropIndex(['storage_config_id', 'file_path']);
        });
    }

    public function down(): void
    {
        Schema::table('media_files', function (Blueprint $table) {
            $table->index(['storage_config_id', 'file_path']);
            $table->dropUnique(['file_path']);
            $table->dropIndex(['storage_config_id']);
        });
    }
};
