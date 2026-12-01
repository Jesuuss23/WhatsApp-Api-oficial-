<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 12: IA medible.
 *  - Claude con prompt caching: tokens leídos/escritos de caché por turno y su precio.
 *  - Tope mensual de gasto con alerta (o pausa de la IA).
 *  - Motivo clasificado en cada derivación.
 *  - Conversaciones de prueba que se corren antes de publicar un prompt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->string('ai_effort', 10)->default('low')->after('max_output_tokens');
            $table->decimal('price_cache_read_per_million', 10, 4)->nullable()->after('price_output_per_million');
            $table->decimal('price_cache_write_per_million', 10, 4)->nullable()->after('price_cache_read_per_million');
            $table->decimal('monthly_budget', 10, 2)->nullable()->after('price_cache_write_per_million');
            $table->unsignedTinyInteger('budget_alert_percent')->default(80)->after('monthly_budget');
            $table->string('budget_action', 10)->default('alert')->after('budget_alert_percent');
            $table->json('budget_alerts')->nullable()->after('budget_action');
        });

        Schema::table('ai_turns', function (Blueprint $table) {
            $table->unsignedInteger('cache_read_tokens')->default(0)->after('output_tokens');
            $table->unsignedInteger('cache_write_tokens')->default(0)->after('cache_read_tokens');
            $table->index(['created_at', 'is_simulation']);
        });

        Schema::table('ai_alerts', function (Blueprint $table) {
            $table->string('reason', 30)->nullable()->after('type')->index();
        });

        Schema::create('ai_test_cases', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->json('turns');          // mensajes del cliente, en orden
            $table->json('expect');         // tools_called, tools_not_called, contains, not_contains, max_chars
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ai_test_runs', function (Blueprint $table) {
            $table->id();
            $table->string('sections_hash', 64)->index();
            $table->foreignId('prompt_version_id')->nullable()->constrained('ai_prompt_versions')->nullOnDelete();
            $table->json('results');
            $table->unsignedSmallInteger('passed')->default(0);
            $table->unsignedSmallInteger('failed')->default(0);
            $table->decimal('cost', 10, 6)->default(0);
            $table->string('model', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('ai_prompt_versions', function (Blueprint $table) {
            $table->foreignId('test_run_id')->nullable()->after('note')->constrained('ai_test_runs')->nullOnDelete();
        });

        // Claude pasa a ser el proveedor principal en instalaciones nuevas.
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->string('provider', 20)->default('anthropic')->change();
        });

        // Instalación que aún no guardó llave propia y tiene la de Anthropic en el .env: pasa a Claude.
        if (filled(config('services.anthropic.api_key'))) {
            DB::table('ai_settings')->whereNull('api_key')->update(['provider' => 'anthropic', 'model' => null]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_prompt_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('test_run_id');
        });
        Schema::dropIfExists('ai_test_runs');
        Schema::dropIfExists('ai_test_cases');
        Schema::table('ai_alerts', function (Blueprint $table) {
            $table->dropIndex(['reason']);
            $table->dropColumn('reason');
        });
        Schema::table('ai_turns', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'is_simulation']);
            $table->dropColumn(['cache_read_tokens', 'cache_write_tokens']);
        });
        Schema::table('ai_settings', function (Blueprint $table) {
            $table->dropColumn([
                'ai_effort', 'price_cache_read_per_million', 'price_cache_write_per_million',
                'monthly_budget', 'budget_alert_percent', 'budget_action', 'budget_alerts',
            ]);
            $table->string('provider', 20)->default('openai')->change();
        });
    }
};
