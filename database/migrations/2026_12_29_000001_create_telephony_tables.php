<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telefonía: el cliente conecta su propia cuenta de Twilio (los minutos se
 * cobran ahí), elige sus números y el sistema registra cada llamada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telephony_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->string('provider', 20)->default('twilio');
            $table->string('account_sid', 64)->nullable();
            $table->text('auth_token')->nullable();
            $table->string('account_name')->nullable();
            $table->string('webhook_token', 64);
            // Qué hacer con una llamada entrante mientras no se conteste desde el navegador.
            $table->string('inbound_mode', 20)->default('forward'); // forward | message
            $table->string('forward_to', 32)->nullable();
            $table->unsignedSmallInteger('ring_seconds')->default(25);
            $table->text('greeting')->nullable();
            $table->text('unavailable_message')->nullable();
            // Tarifas para la calculadora de costos (las edita el cliente según su país).
            $table->json('rates')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();
        });

        Schema::create('telephony_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->default('twilio');
            $table->string('provider_sid', 64)->unique();
            $table->string('phone_number', 32)->index();
            $table->string('friendly_name')->nullable();
            // Para devolver el número como estaba al desconectarlo.
            $table->text('previous_voice_url')->nullable();
            $table->string('previous_voice_method', 8)->nullable();
            $table->text('previous_status_callback')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('configured_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('calls', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->default('twilio');
            $table->string('provider_sid', 64)->unique();
            $table->foreignId('telephony_number_id')->nullable()->constrained('telephony_numbers')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 10)->default('inbound'); // inbound | outbound
            $table->string('from', 64);
            $table->string('to', 64);
            $table->string('status', 20)->default('ringing'); // ringing | in-progress | completed | busy | no-answer | failed | canceled
            // Resultado para el equipo: atendida, perdida, ocupado, fallida o en curso.
            $table->string('outcome', 20)->default('in_progress')->index();
            $table->string('answered_by', 64)->nullable(); // número o agente que contestó
            $table->string('caller_city')->nullable();
            $table->string('caller_country', 8)->nullable();
            $table->timestamp('started_at')->nullable()->index();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration')->default(0); // segundos de toda la llamada
            $table->unsignedInteger('talk_seconds')->default(0); // segundos conversando
            $table->decimal('price', 10, 4)->nullable(); // lo que cobró el proveedor (positivo)
            $table->string('price_unit', 8)->nullable();
            $table->timestamp('price_checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
        Schema::dropIfExists('telephony_numbers');
        Schema::dropIfExists('telephony_settings');
    }
};
