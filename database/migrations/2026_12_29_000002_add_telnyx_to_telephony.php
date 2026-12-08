<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telnyx como segundo proveedor de telefonía: su API Key y su llave pública
 * (para validar la firma Ed25519 de los webhooks), y la TeXML Application que
 * el sistema crea en la cuenta del cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->text('telnyx_api_key')->nullable()->after('auth_token');
            $table->text('telnyx_public_key')->nullable()->after('telnyx_api_key');
            $table->string('telnyx_texml_app_id', 64)->nullable()->after('telnyx_public_key');
        });

        Schema::table('telephony_numbers', function (Blueprint $table) {
            // Telnyx: a qué conexión o aplicación estaba ligado antes de conectarlo.
            $table->string('previous_connection_id', 64)->nullable()->after('previous_status_callback');
        });

        Schema::table('calls', function (Blueprint $table) {
            // Los CallSid de Telnyx («v3:…») son más largos que los de Twilio.
            $table->string('provider_sid', 128)->change();
            $table->string('provider_account_sid', 64)->nullable()->after('provider_sid');
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn('provider_account_sid');
        });
        Schema::table('telephony_numbers', function (Blueprint $table) {
            $table->dropColumn('previous_connection_id');
        });
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->dropColumn(['telnyx_api_key', 'telnyx_public_key', 'telnyx_texml_app_id']);
        });
    }
};
