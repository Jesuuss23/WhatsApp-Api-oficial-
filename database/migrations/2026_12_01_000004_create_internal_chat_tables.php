<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internal_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();
            $table->boolean('is_group')->default(false);
            $table->timestamps();
        });

        Schema::create('internal_conversation_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('internal_conversation_id')->constrained('internal_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['internal_conversation_id', 'user_id'], 'internal_conv_user_unique');
        });

        Schema::create('internal_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('internal_conversation_id')->constrained('internal_conversations')->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('mime_type')->nullable();
            $table->timestamps();
        });

        Schema::create('internal_message_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('internal_conversation_id')->constrained('internal_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('read_at')->useCurrent();
            $table->unique(['internal_conversation_id', 'user_id'], 'internal_reads_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_message_reads');
        Schema::dropIfExists('internal_messages');
        Schema::dropIfExists('internal_conversation_user');
        Schema::dropIfExists('internal_conversations');
    }
};
