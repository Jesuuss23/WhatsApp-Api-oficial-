<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 3: motor de IA propio (sin n8n).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->string('business_name')->nullable()->after('id');
            $table->string('provider', 20)->default('openai');
            $table->string('model', 100)->nullable();
            $table->text('api_key')->nullable();               // cifrada
            $table->text('transcription_api_key')->nullable(); // cifrada (OpenAI, para audios)
            $table->decimal('temperature', 3, 2)->default(0.40);
            $table->unsignedInteger('max_output_tokens')->default(800);
            $table->unsignedInteger('history_messages')->default(20);
            $table->unsignedInteger('debounce_seconds')->default(8);
            $table->unsignedInteger('max_ai_replies')->nullable()->default(15);
            $table->decimal('price_input_per_million', 10, 4)->default(0);
            $table->decimal('price_output_per_million', 10, 4)->default(0);
            $table->json('system_messages')->nullable();
            $table->foreignId('active_prompt_version_id')->nullable();
        });

        Schema::create('ai_prompt_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('version');
            $table->json('sections');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->cascadeOnDelete();
            $table->boolean('is_simulation')->default(false)->index();
            $table->foreignId('prompt_version_id')->nullable();
            $table->string('provider', 20);
            $table->string('model', 100)->nullable();
            $table->json('trigger_message_ids')->nullable();
            $table->json('input')->nullable();      // lo que vio la IA (sin el prompt de sistema completo)
            $table->json('tool_calls')->nullable(); // herramientas usadas con argumentos y resultado
            $table->text('reply')->nullable();
            $table->string('status', 20)->default('ok')->index(); // ok | error | skipped
            $table->text('error')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 12, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
            $table->index(['conversation_id', 'created_at']);
        });

        Schema::table('messages', function (Blueprint $table) {
            // agent | ai | automation | system (solo salientes)
            $table->string('origin', 20)->nullable()->after('direccion');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->json('items')->nullable()->after('order_details');
            $table->foreignId('delivery_zone_id')->nullable()->after('delivery_cost')->constrained('delivery_zones')->nullOnDelete();
        });

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->text('instructions')->nullable()->after('account_holder');
            $table->unsignedInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropColumn(['instructions', 'sort_order']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_zone_id');
            $table->dropColumn('items');
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('origin');
        });
        Schema::dropIfExists('ai_turns');
        Schema::dropIfExists('ai_prompt_versions');
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->dropColumn([
                'business_name', 'provider', 'model', 'api_key', 'transcription_api_key', 'temperature',
                'max_output_tokens', 'history_messages', 'debounce_seconds', 'max_ai_replies',
                'price_input_per_million', 'price_output_per_million', 'system_messages', 'active_prompt_version_id',
            ]);
        });
    }
};
