<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bandeja única: los números de Evolution (WhatsApp personal) son líneas de la
 * bandeja de chats, como las líneas oficiales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            // Por dónde se responde el chat: un número personal (o null = línea oficial).
            $table->foreignId('personal_account_id')->nullable()->constrained('personal_accounts')->nullOnDelete();
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('personal_account_id')->nullable()->constrained('personal_accounts')->nullOnDelete();
        });
        Schema::table('personal_messages', function (Blueprint $table) {
            // Mensaje de la bandeja que este envío representa (respuestas desde Chats).
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('personal_messages', function (Blueprint $table) {
            $table->dropForeign(['message_id']);
            $table->dropColumn('message_id');
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->dropForeign(['personal_account_id']);
            $table->dropColumn('personal_account_id');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropForeign(['personal_account_id']);
            $table->dropColumn('personal_account_id');
        });
    }
};
