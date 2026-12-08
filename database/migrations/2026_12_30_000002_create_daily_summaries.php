<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('summaries_enabled')->default(false);
            $table->string('summary_model', 100)->nullable();
            $table->unsignedSmallInteger('chats_per_request')->default(8);
            $table->unsignedInteger('max_chars_per_chat')->default(6000);
            $table->boolean('period_summaries_enabled')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->date('last_run_date')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('daily_conversation_summaries', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('agent_ids')->nullable();
            $table->string('channel', 20)->default('whatsapp');
            $table->unsignedInteger('customer_messages')->default(0);
            $table->unsignedInteger('agent_messages')->default(0);
            $table->unsignedInteger('ai_messages')->default(0);
            $table->unsignedInteger('automation_messages')->default(0);
            $table->boolean('human_intervened')->default(false);
            $table->unsignedInteger('first_response_seconds')->nullable();
            $table->unsignedInteger('first_agent_response_seconds')->nullable();
            $table->boolean('unanswered')->default(false);
            $table->unsignedInteger('orders_created')->default(0);
            $table->decimal('orders_amount', 12, 2)->default(0);
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->string('topic', 120)->nullable();
            $table->string('reason', 60)->nullable();
            $table->string('sentiment', 20)->nullable();
            $table->string('outcome', 30)->nullable();
            $table->text('summary')->nullable();
            $table->string('ai_status', 20)->default('pending'); // pending | ok | skipped | error | budget | off
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 12, 6)->default(0);
            $table->timestamps();

            $table->unique(['date', 'conversation_id']);
            $table->index(['date', 'user_id']);
        });

        Schema::create('agent_daily_metrics', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('chats_attended')->default(0);
            $table->unsignedInteger('messages_sent')->default(0);
            $table->unsignedInteger('first_response_median')->nullable();
            $table->unsignedInteger('first_response_avg')->nullable();
            $table->unsignedInteger('first_response_count')->default(0);
            $table->unsignedInteger('unanswered_chats')->default(0);
            $table->unsignedInteger('orders_closed')->default(0);
            $table->decimal('sales_amount', 12, 2)->default(0);
            $table->unsignedInteger('calls_answered')->default(0);
            $table->unsignedInteger('call_seconds')->default(0);
            $table->unsignedInteger('positive')->default(0);
            $table->unsignedInteger('neutral')->default(0);
            $table->unsignedInteger('negative')->default(0);
            $table->timestamps();

            $table->unique(['date', 'user_id']);
        });

        Schema::create('period_summaries', function (Blueprint $table) {
            $table->id();
            $table->string('period', 10); // week | month
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete(); // null = todo el equipo
            $table->json('metrics')->nullable();
            $table->json('top_reasons')->nullable();
            $table->text('summary')->nullable();
            $table->string('ai_status', 20)->default('pending');
            $table->decimal('cost', 12, 6)->default(0);
            $table->timestamps();

            $table->index(['period', 'period_start']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });
        Schema::dropIfExists('period_summaries');
        Schema::dropIfExists('agent_daily_metrics');
        Schema::dropIfExists('daily_conversation_summaries');
        Schema::dropIfExists('audit_settings');
    }
};
