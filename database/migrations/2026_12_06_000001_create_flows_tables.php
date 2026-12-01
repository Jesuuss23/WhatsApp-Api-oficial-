<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flows', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description', 500)->nullable();
            // draft | active | paused
            $table->string('status', 10)->default('draft')->index();
            // Copia del disparador de la versión publicada, para buscar rápido.
            $table->string('trigger_type', 30)->nullable()->index();
            $table->json('trigger_config')->nullable();
            $table->json('draft_graph')->nullable();
            $table->unsignedBigInteger('published_version_id')->nullable();
            // Cuántas veces puede entrar una misma conversación: always | once | cooldown
            $table->string('reentry', 10)->default('always');
            $table->unsignedInteger('cooldown_minutes')->default(0);
            // Si corre por un mensaje del cliente, la IA no responde ese mensaje.
            $table->boolean('pause_ai')->default(true);
            $table->timestamp('last_scheduled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('migrated_from_automation_id')->nullable()->unique()->constrained('automations')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('flow_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('flows')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('graph');
            $table->string('note', 200)->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['flow_id', 'version']);
        });

        Schema::create('flow_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('flows')->cascadeOnDelete();
            $table->foreignId('flow_version_id')->nullable()->constrained('flow_versions')->nullOnDelete();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            // running | waiting | completed | failed | cancelled
            $table->string('status', 12)->default('running')->index();
            $table->boolean('is_test')->default(false);
            $table->json('graph')->nullable(); // solo en pruebas con el borrador
            $table->string('current_node_id', 64)->nullable();
            // time | reply
            $table->string('waiting_for', 10)->nullable();
            $table->timestamp('wait_until')->nullable();
            $table->json('variables')->nullable();
            $table->json('trigger_data')->nullable();
            $table->unsignedInteger('steps_count')->default(0);
            $table->unsignedInteger('messages_sent')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'wait_until']);
            $table->index(['conversation_id', 'status']);
            $table->index(['flow_id', 'conversation_id']);
        });

        Schema::create('flow_run_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_run_id')->constrained('flow_runs')->cascadeOnDelete();
            $table->string('node_id', 64);
            $table->string('node_type', 30);
            $table->string('label', 120)->nullable();
            // ok | waiting | error
            $table->string('status', 10)->default('ok');
            $table->string('output', 64)->nullable();
            $table->string('detail', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('interactive_reply_id', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('interactive_reply_id');
        });
        Schema::dropIfExists('flow_run_steps');
        Schema::dropIfExists('flow_runs');
        Schema::dropIfExists('flow_versions');
        Schema::dropIfExists('flows');
    }
};
