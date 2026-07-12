<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->string('meta_message_id', 255)->nullable()->unique();
            $table->enum('direccion', ['incoming', 'outgoing']);
            $table->enum('tipo', ['text', 'image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts', 'interactive', 'call_log', 'revoked']);
            $table->enum('estado', ['sent', 'delivered', 'read', 'failed'])->default('sent');
            $table->text('texto_cuerpo')->nullable();
            $table->timestamps();
            $table->index(['contact_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
