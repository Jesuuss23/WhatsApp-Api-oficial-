<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3: grabación de llamadas. El audio se descarga del proveedor a nuestro
 * almacenamiento (y opcionalmente se borra allá), con transcripción y resumen
 * opcionales y un tiempo de retención.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->boolean('record_calls')->default(false);
            $table->boolean('recording_notice')->default(true);
            $table->text('recording_notice_text')->nullable();
            $table->boolean('recording_delete_remote')->default(true);
            $table->unsignedSmallInteger('recording_retention_days')->nullable(); // null = sin límite
            $table->boolean('recording_transcribe')->default(false);
            $table->boolean('recording_summarize')->default(false);
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->string('recording_sid', 128)->nullable();
            $table->text('recording_url')->nullable();
            $table->string('recording_path')->nullable();
            $table->unsignedInteger('recording_duration')->nullable();
            $table->longText('transcript')->nullable();
            $table->text('summary')->nullable();
            $table->timestamp('transcribed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn(['recording_sid', 'recording_url', 'recording_path', 'recording_duration', 'transcript', 'summary', 'transcribed_at']);
        });
        Schema::table('telephony_settings', function (Blueprint $table) {
            $table->dropColumn(['record_calls', 'recording_notice', 'recording_notice_text', 'recording_delete_remote',
                'recording_retention_days', 'recording_transcribe', 'recording_summarize']);
        });
    }
};
