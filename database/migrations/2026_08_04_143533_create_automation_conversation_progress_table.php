<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_conversation_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->onDelete('cascade');
            $table->foreignId('conversation_id')->constrained('conversations')->onDelete('cascade');
            $table->integer('last_step_order')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();

            // 💡 Nombre personalizado corto para evitar el límite de 64 caracteres de MySQL
            $table->unique(['automation_id', 'conversation_id'], 'auto_conv_prog_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_conversation_progress');
    }
};