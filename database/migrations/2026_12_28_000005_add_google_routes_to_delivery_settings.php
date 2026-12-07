<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rutas por calles con Google (opcional): clave, tope mensual de consultas y uso. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_settings', function (Blueprint $table) {
            $table->text('google_routes_key')->nullable(); // cifrada
            $table->unsignedInteger('google_routes_monthly_limit')->default(1000);
            $table->unsignedInteger('google_routes_used')->default(0);
            $table->string('google_routes_month', 7)->nullable(); // «2026-12»
            $table->string('google_routes_last_error', 500)->nullable();
            $table->timestamp('google_routes_last_used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_settings', function (Blueprint $table) {
            $table->dropColumn(['google_routes_key', 'google_routes_monthly_limit', 'google_routes_used', 'google_routes_month', 'google_routes_last_error', 'google_routes_last_used_at']);
        });
    }
};
