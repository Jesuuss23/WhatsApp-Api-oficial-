<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Varios números de WhatsApp (Plan 14, parte 2). Cada chat y cada mensaje
 * recuerdan por qué línea entraron, para responder por la misma. Una línea
 * extra puede dejar vacíos el token y los secretos: usa los de la principal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->text('access_token')->nullable()->change();
            $table->text('app_secret')->nullable()->change();
            $table->text('verify_token')->nullable()->change();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('whatsapp_account_id')->nullable()->after('contact_id')->constrained('whatsapp_accounts')->nullOnDelete();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('whatsapp_account_id')->nullable()->after('contact_id')->constrained('whatsapp_accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropConstrainedForeignId('whatsapp_account_id'));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropConstrainedForeignId('whatsapp_account_id'));
        // Los secretos vuelven a ser obligatorios solo si ninguna línea los tiene vacíos.
    }
};
