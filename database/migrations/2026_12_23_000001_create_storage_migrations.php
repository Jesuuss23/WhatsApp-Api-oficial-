<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Migraciones de archivos entre conexiones de almacenamiento, en segundo
 * plano: cuántos van, cuáles fallaron y si se pausó o se canceló.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_migrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_storage_config_id')->nullable()->constrained('storage_configs')->nullOnDelete(); // null = disco local
            $table->string('target_name', 80);
            $table->string('status', 12)->default('pending'); // pending | running | paused | completed | cancelled | failed
            $table->boolean('delete_source')->default(false);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('moved')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedBigInteger('bytes_moved')->default(0);
            $table->unsignedBigInteger('last_media_file_id')->default(0);
            $table->json('errors')->nullable(); // las últimas fallas, para mostrarlas
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_migrations');
    }
};
