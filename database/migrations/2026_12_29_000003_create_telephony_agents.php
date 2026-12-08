<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2: contestar desde el navegador. Cada agente tiene su identidad en el
 * proveedor (Twilio: «agent_{id}»; Telnyx: una credencial SIP) y marca si
 * está disponible. El sistema crea solo la API Key (Twilio) o la conexión de
 * credenciales (Telnyx) en la cuenta del cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->string('twilio_api_key_sid', 64)->nullable()->after('auth_token');
            $table->text('twilio_api_key_secret')->nullable()->after('twilio_api_key_sid');
            $table->string('telnyx_credential_connection_id', 64)->nullable()->after('telnyx_texml_app_id');
        });

        Schema::create('telephony_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('provider', 20)->default('twilio');
            // Telnyx: credencial SIP del agente (su teléfono web se registra con ella).
            $table->string('credential_id', 64)->nullable();
            $table->string('sip_username', 64)->nullable();
            $table->boolean('is_available')->default(false);
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telephony_agents');
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->dropColumn(['twilio_api_key_sid', 'twilio_api_key_secret', 'telnyx_credential_connection_id']);
        });
    }
};
