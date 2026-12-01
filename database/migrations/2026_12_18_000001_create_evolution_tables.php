<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp personal por QR (Evolution API v2.3.7), fase 1. Todo vive aparte
 * de la API oficial: servidor, números (instancias), permisos por número y
 * los avisos que manda Evolution. Uso interno, no para atender clientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('evolution_settings', function (Blueprint $table) {
            $table->id();
            $table->string('base_url')->nullable();
            $table->text('api_key')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('personal_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('instance_name', 64)->unique();
            $table->text('instance_token')->nullable();
            $table->string('webhook_token', 64)->unique();
            $table->string('status', 20)->default('pending_qr')->index();
            $table->string('phone', 32)->nullable();
            $table->string('profile_name')->nullable();
            $table->string('profile_picture_url', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('min_delay_seconds')->default(4);
            $table->unsignedSmallInteger('max_delay_seconds')->default(12);
            $table->unsignedSmallInteger('daily_limit')->default(150);
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamp('last_disconnected_at')->nullable();
            $table->string('disconnect_reason', 255)->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();
        });

        Schema::create('personal_account_user', function (Blueprint $table) {
            $table->foreignId('personal_account_id')->constrained('personal_accounts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['personal_account_id', 'user_id']);
        });

        Schema::create('evolution_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_account_id')->nullable()->constrained('personal_accounts')->nullOnDelete();
            $table->string('event', 60)->index();
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evolution_webhook_events');
        Schema::dropIfExists('personal_account_user');
        Schema::dropIfExists('personal_accounts');
        Schema::dropIfExists('evolution_settings');
    }
};
