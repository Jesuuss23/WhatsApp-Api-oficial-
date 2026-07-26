<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Cambiar la columna 'tipo' a VARCHAR para mayor flexibilidad o ampliar el ENUM
        Schema::table('messages', function (Blueprint $table) {
            $table->string('tipo', 50)->default('text')->change();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('tipo', 25)->change();
        });
    }
};