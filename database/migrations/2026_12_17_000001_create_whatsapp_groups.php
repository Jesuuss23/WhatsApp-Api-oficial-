<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grupos de WhatsApp creados con la Groups API (solo cuentas oficiales).
 * Cada grupo tiene su chat en la bandeja (contacto «grp:<id>», canal «group»)
 * y en los mensajes entrantes se guarda quién del grupo escribió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts')->nullOnDelete();
            $table->string('group_id', 128)->nullable()->unique();
            $table->string('request_id', 128)->nullable()->index();
            $table->string('subject', 128);
            $table->text('description')->nullable();
            $table->boolean('approval_required')->default(false);
            $table->string('invite_link')->nullable();
            $table->string('status', 20)->default('creating')->index();
            $table->json('participants')->nullable();
            $table->json('join_requests')->nullable();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('sender_wa_id', 32)->nullable()->after('contact_id');
            $table->string('sender_name')->nullable()->after('sender_wa_id');
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn(['sender_wa_id', 'sender_name']));
        Schema::dropIfExists('whatsapp_groups');
    }
};
