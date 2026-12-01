<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 9: copias de seguridad, registro de errores, segundo factor y
 * conservación de datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_backups', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 20)->default('schedule'); // schedule | manual
            $table->string('status', 20);                        // ok | failed
            $table->string('disk', 50);
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('verified_at')->nullable();
            $table->string('verify_result', 20)->nullable();     // ok | failed
            $table->text('verify_message')->nullable();
            $table->timestamp('pruned_at')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });

        // Errores agrupados por huella: una fila por error distinto, con contador.
        Schema::create('error_reports', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('exception', 255);
            $table->text('message');
            $table->string('file', 500)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('url', 500)->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->timestamp('resolved_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable()->after('password');
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
        });

        // Configuración general del sistema (una sola fila).
        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('retention_messages_days')->default(0); // 0 = conservar siempre
            $table->unsignedInteger('retention_media_days')->default(0);
            $table->unsignedInteger('retention_closed_contacts_days')->default(0);
            $table->timestamp('last_pruned_at')->nullable();
            $table->json('last_prune_stats')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_settings');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
        });
        Schema::dropIfExists('error_reports');
        Schema::dropIfExists('system_backups');
    }
};
