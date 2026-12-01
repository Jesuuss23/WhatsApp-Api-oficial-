<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 14 (parte 1): reparto automático de chats entre asesores.
 *  - Horario, tope de chats abiertos y pausa de cada asesor.
 *  - Configuración del reparto y cola de chats que esperan a alguien de turno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_routing_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active')->default(false);
            $table->unsignedSmallInteger('default_max_chats')->nullable(); // tope si el asesor no tiene uno propio
            $table->unsignedSmallInteger('alert_after_minutes')->default(10); // aviso si un chat espera sin nadie de turno
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('chat_shift')->nullable();                     // {"1":[["09:00","13:00"],["15:00","19:00"]], …} lunes = 1
            $table->unsignedSmallInteger('max_open_chats')->nullable();
            $table->timestamp('chat_paused_at')->nullable();
            $table->timestamp('last_chat_assigned_at')->nullable();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('assigned_at')->nullable();
            $table->string('assigned_by', 10)->nullable();              // auto | manual | flujo
            $table->timestamp('queued_at')->nullable();                 // esperando a alguien de turno
            $table->timestamp('queue_alerted_at')->nullable();
            $table->index(['estado', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['estado', 'user_id']);
            $table->dropColumn(['assigned_at', 'assigned_by', 'queued_at', 'queue_alerted_at']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['chat_shift', 'max_open_chats', 'chat_paused_at', 'last_chat_assigned_at']);
        });
        Schema::dropIfExists('chat_routing_settings');
    }
};
