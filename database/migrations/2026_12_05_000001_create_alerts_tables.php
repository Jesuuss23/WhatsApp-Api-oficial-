<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 5: alertas instantáneas (panel, push, WhatsApp interno y correo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'read_at']);
        });

        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            $table->string('type')->unique();
            $table->boolean('is_active')->default(true);
            $table->json('roles')->nullable();
            $table->json('user_ids')->nullable();
            $table->json('channels')->nullable();
            $table->string('severity', 10)->nullable();
            $table->timestamps();
        });

        Schema::create('alert_settings', function (Blueprint $table) {
            $table->id();
            $table->string('vapid_public_key')->nullable();
            $table->text('vapid_private_key')->nullable(); // cifrada
            $table->string('whatsapp_number', 20)->nullable();
            $table->string('email')->nullable();
            $table->unsignedInteger('webhook_silence_hours')->default(12);
            $table->json('health')->nullable();
            $table->timestamp('last_health_at')->nullable();
            $table->timestamps();
        });

        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('endpoint', 500)->unique();
            $table->string('public_key');
            $table->string('auth_token');
            $table->string('user_agent')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('muted_alert_types')->nullable();
            $table->boolean('alert_sound')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['muted_alert_types', 'alert_sound']);
        });
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('alert_settings');
        Schema::dropIfExists('alert_rules');
        Schema::dropIfExists('notifications');
    }
};
