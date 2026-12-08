<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Horario de atención, cola con música de espera y buzón de voz. Los mensajes
 * de voz se descargan del proveedor y se guardan en nuestro almacenamiento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->boolean('business_hours_enabled')->default(false);
            // {"1": [{"open": "09:00", "close": "18:00"}], …} por día ISO (1 = lunes).
            $table->json('business_hours')->nullable();
            $table->text('after_hours_message')->nullable();
            $table->boolean('queue_enabled')->default(false);
            $table->unsignedSmallInteger('queue_max_wait')->default(120); // segundos
            $table->text('hold_music_url')->nullable();
            $table->text('hold_message')->nullable();
            $table->boolean('voicemail_enabled')->default(false);
            $table->text('voicemail_message')->nullable();
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->string('voicemail_sid', 128)->nullable();
            $table->text('voicemail_url')->nullable(); // en el proveedor (para descargarlo)
            $table->string('voicemail_path')->nullable(); // en nuestro almacenamiento
            $table->unsignedInteger('voicemail_duration')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn(['voicemail_sid', 'voicemail_url', 'voicemail_path', 'voicemail_duration']);
        });
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->dropColumn([
                'business_hours_enabled', 'business_hours', 'after_hours_message', 'queue_enabled', 'queue_max_wait',
                'hold_music_url', 'hold_message', 'voicemail_enabled', 'voicemail_message',
            ]);
        });
    }
};
