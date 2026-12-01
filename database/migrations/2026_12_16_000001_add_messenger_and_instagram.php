<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messenger e Instagram (Plan 14, parte 3). Cada página de Facebook guarda su
 * token; si tiene una cuenta de Instagram profesional vinculada, también se
 * atienden esos mensajes. Los contactos de esos canales se guardan con un
 * identificador propio («fb:…» o «ig:…») y su canal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_pages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('page_id', 64)->unique();
            $table->text('access_token');
            $table->string('instagram_account_id', 64)->nullable()->unique();
            $table->string('instagram_username')->nullable();
            $table->boolean('messenger_enabled')->default(true);
            $table->boolean('instagram_enabled')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_verified_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->string('channel', 20)->default('whatsapp')->after('whatsapp_id')->index();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('meta_page_id')->nullable()->after('whatsapp_account_id')->constrained('meta_pages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->dropConstrainedForeignId('meta_page_id'));
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['channel']);
            $table->dropColumn('channel');
        });
        Schema::dropIfExists('meta_pages');
    }
};
