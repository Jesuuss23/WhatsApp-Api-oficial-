<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('tag_ids');
            $table->enum('last_message_direction', ['incoming', 'outgoing', 'both'])->default('both');
            $table->integer('frequency_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
        });

        Schema::create('automation_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->integer('step_order')->default(1);
            $table->text('message_text')->nullable();
            $table->string('template_name')->nullable();
            $table->string('language', 10)->default('es');
            $table->integer('delay_minutes')->default(0);
            $table->boolean('use_ia_for_message')->default(false);
            $table->text('ia_prompt')->nullable();
            $table->integer('ia_window_messages')->nullable();
            $table->string('attachment_path')->nullable();
            $table->boolean('stop_on_response')->default(true);
            $table->timestamps();
        });

        Schema::create('automation_conversation_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->integer('last_step_order')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['automation_id', 'conversation_id'], 'auto_conv_prog_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_conversation_progress');
        Schema::dropIfExists('automation_steps');
        Schema::dropIfExists('automations');
    }
};
