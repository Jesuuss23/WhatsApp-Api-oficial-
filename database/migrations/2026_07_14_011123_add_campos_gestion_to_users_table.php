<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Solo si no existen ya (por si acaso)
            if (!Schema::hasColumn('users', 'rol_id')) {
                $table->foreignId('rol_id')->nullable()->constrained('roles')->after('id');
            }
            if (!Schema::hasColumn('users', 'nombre')) {
                $table->string('nombre', 100)->nullable()->after('name');
            }
            if (!Schema::hasColumn('users', 'apellido')) {
                $table->string('apellido', 100)->nullable()->after('nombre');
            }
            if (!Schema::hasColumn('users', 'activo')) {
                $table->boolean('activo')->default(true)->after('password');
            }
            if (!Schema::hasColumn('users', 'ultima_conexion')) {
                $table->timestamp('ultima_conexion')->nullable()->after('activo');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['rol_id']);
            $table->dropColumn(['rol_id', 'nombre', 'apellido', 'activo', 'ultima_conexion']);
        });
    }
};