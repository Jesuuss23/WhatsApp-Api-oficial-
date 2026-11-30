<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Conexión con WhatsApp Business configurable desde el panel (credenciales cifradas).
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('Principal');
            $table->string('phone_number_id', 64)->unique();
            $table->string('business_account_id', 64)->nullable();
            $table->string('app_id', 64)->nullable();
            $table->text('access_token');
            $table->text('app_secret');
            $table->text('verify_token');
            $table->string('graph_version', 10)->default('v21.0');
            $table->string('display_phone_number', 30)->nullable();
            $table->string('verified_name')->nullable();
            $table->string('quality_rating', 20)->nullable();
            $table->string('messaging_limit', 40)->nullable();
            $table->boolean('is_default')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_verified_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();
        });

        // Cada evento recibido de Meta se guarda tal cual y se procesa en cola.
        Schema::create('whatsapp_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->json('payload');
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table) {
            // Clave de idempotencia generada por el navegador: un doble clic no crea dos mensajes.
            $table->uuid('client_id')->nullable()->unique()->after('meta_message_id');
            // Lo que hay que enviar a Meta (tipo, texto, archivo, respuesta citada...).
            $table->json('outbound_payload')->nullable()->after('transcripcion');
            $table->string('error_code', 20)->nullable()->after('outbound_payload');
            $table->string('error_message', 500)->nullable()->after('error_code');
            $table->unsignedSmallInteger('send_attempts')->default(0)->after('error_message');
            $table->timestamp('sent_at')->nullable()->after('send_attempts');
            $table->timestamp('delivered_at')->nullable()->after('sent_at');
            $table->timestamp('read_at')->nullable()->after('delivered_at');
            $table->timestamp('failed_at')->nullable()->after('read_at');

            $table->index(['conversation_id', 'direccion', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['conversation_id', 'direccion', 'created_at']);
            $table->dropUnique(['client_id']);
            $table->dropColumn([
                'client_id', 'outbound_payload', 'error_code', 'error_message', 'send_attempts',
                'sent_at', 'delivered_at', 'read_at', 'failed_at',
            ]);
        });

        Schema::dropIfExists('whatsapp_webhook_events');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
