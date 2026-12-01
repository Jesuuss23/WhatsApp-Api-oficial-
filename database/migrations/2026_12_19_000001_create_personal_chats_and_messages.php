<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp personal (Evolution), fase 2: chats y grupos de cada número (para
 * elegir destino) y el registro de lo que sale por la cola con pausas humanas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_account_id')->constrained('personal_accounts')->cascadeOnDelete();
            $table->string('remote_jid', 128);
            $table->boolean('is_group')->default(false);
            $table->string('name')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
            $table->unique(['personal_account_id', 'remote_jid']);
        });

        Schema::create('personal_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('personal_account_id')->constrained('personal_accounts')->cascadeOnDelete();
            $table->foreignId('personal_chat_id')->nullable()->constrained('personal_chats')->nullOnDelete();
            $table->string('remote_jid', 128);
            $table->string('type', 20)->default('text');
            $table->text('body')->nullable();
            $table->string('media_path')->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->string('filename')->nullable();
            $table->foreignId('source_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('queued');
            $table->string('evolution_message_id', 128)->nullable()->index();
            $table->string('error', 500)->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['personal_account_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_messages');
        Schema::dropIfExists('personal_chats');
    }
};
