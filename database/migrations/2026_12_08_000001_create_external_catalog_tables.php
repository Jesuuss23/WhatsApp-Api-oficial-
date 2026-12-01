<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 8: catálogo externo (productos que vienen de otro sistema) y fuentes
 * de información que la IA puede consultar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('url', 2048);
            $table->string('auth_type', 20)->default('none'); // none | bearer | header
            $table->string('auth_header', 100)->nullable();
            $table->text('auth_secret')->nullable(); // cifrado
            $table->string('items_path', 100)->nullable(); // ej. "data" o "productos"
            $table->json('field_map')->nullable();
            $table->unsignedInteger('sync_minutes')->default(60); // 0 = solo manual o por webhook
            $table->text('webhook_secret')->nullable(); // cifrado
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('last_count')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamps();
        });

        Schema::create('catalog_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_source_id')->constrained()->cascadeOnDelete();
            $table->string('trigger', 20); // schedule | manual | webhook
            $table->string('status', 20); // ok | failed
            $table->unsignedInteger('received')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('updated')->default(0);
            $table->unsignedInteger('deactivated')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->index(['catalog_source_id', 'created_at']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('catalog_source_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->string('external_id', 100)->nullable()->after('catalog_source_id');
            $table->decimal('stock', 12, 3)->nullable()->after('precio'); // null = sin control de stock
            $table->string('categoria', 100)->nullable()->after('stock');
            $table->string('imagen_url', 2048)->nullable()->after('categoria');
            $table->timestamp('synced_at')->nullable();
            $table->unique(['catalog_source_id', 'external_id']);
        });

        Schema::create('info_sources', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique(); // la IA la nombra así
            $table->string('description', 500); // cuándo debe usarla la IA
            $table->string('url', 2048); // admite {consulta}
            $table->string('auth_type', 20)->default('none');
            $table->string('auth_header', 100)->nullable();
            $table->text('auth_secret')->nullable(); // cifrado
            $table->boolean('needs_query')->default(false);
            $table->unsignedInteger('cache_minutes')->default(10);
            $table->unsignedInteger('max_chars')->default(3000);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('info_sources');
        Schema::table('products', function (Blueprint $table) {
            // MySQL: primero la llave foránea, que usa el índice único.
            $table->dropForeign(['catalog_source_id']);
            $table->dropUnique(['catalog_source_id', 'external_id']);
            $table->dropColumn('catalog_source_id');
            $table->dropColumn(['external_id', 'stock', 'categoria', 'imagen_url', 'synced_at']);
        });
        Schema::dropIfExists('catalog_syncs');
        Schema::dropIfExists('catalog_sources');
    }
};
