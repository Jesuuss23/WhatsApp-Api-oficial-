<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dispositivos desde los que cada usuario entró. Un dispositivo «de
 * confianza» no vuelve a pedir el código del celular hasta que vence o se
 * revoca. Y la lista de redes desde las que puede entrar el Superadministrador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->string('name', 100);
            $table->string('user_agent', 255)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('trusted_until')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::table('system_settings', function (Blueprint $table) {
            $table->json('superadmin_allowed_ips')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('system_settings', function (Blueprint $table) {
            $table->dropColumn('superadmin_allowed_ips');
        });
        Schema::dropIfExists('trusted_devices');
    }
};
