<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha completa del producto: código SKU, peso o presentación, unidad de
 * medida y estado (activo, inactivo o agotado). La categoría ya existía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('sku', 64)->nullable()->unique()->after('id');
            $table->string('presentacion', 60)->nullable()->after('nombre');
            $table->string('unidad_medida', 10)->nullable()->after('unidad');
            $table->string('estado', 10)->default('activo')->after('activo');
        });

        DB::table('products')->update([
            'unidad_medida' => DB::raw("case when unidad = 'kilo' then 'kg' else 'unidad' end"),
            'estado' => DB::raw("case when activo then 'activo' else 'inactivo' end"),
        ]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['sku']);
            $table->dropColumn(['sku', 'presentacion', 'unidad_medida', 'estado']);
        });
    }
};
