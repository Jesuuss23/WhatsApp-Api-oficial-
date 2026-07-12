<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasTable('roles')) {
                $table->foreignId('rol_id')->nullable()->constrained('roles')->after('id');
            } else {
                $table->unsignedBigInteger('rol_id')->nullable()->after('id');
            }
            $table->string('nombre', 100)->nullable()->after('name');
            $table->string('apellido', 100)->nullable()->after('nombre');
            $table->boolean('esta_en_linea')->default(false)->after('password');
            $table->timestamp('ultima_conexion')->nullable()->after('esta_en_linea');
            $table->timestamp('ultima_actividad')->nullable()->after('ultima_conexion');
            $table->boolean('activo')->default(true)->after('ultima_actividad');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['rol_id']);
            $table->dropColumn(['rol_id', 'nombre', 'apellido', 'esta_en_linea', 'ultima_conexion', 'ultima_actividad', 'activo']);
        });
    }
};