<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Almacenamiento dinámico: conexiones S3 / Cloudflare R2 que el administrador
 * gestiona desde el panel, y un registro central de archivos. Cada archivo
 * recuerda en qué conexión quedó guardado (vacío = disco local del servidor).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_configs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('provider', 10); // s3 | r2
            $table->string('endpoint')->nullable();
            $table->string('region', 40)->default('auto');
            $table->string('bucket', 120);
            $table->text('access_key_id');
            $table->text('secret_access_key');
            $table->string('public_url')->nullable(); // dominio público del bucket, si lo tiene
            $table->boolean('use_path_style')->default(false);
            $table->boolean('is_active')->default(false);
            $table->boolean('read_only')->default(false);
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('media_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('storage_config_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('file_path');
            $table->char('sha256_hash', 64)->index();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
            $table->index(['storage_config_id', 'file_path']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_files');
        Schema::dropIfExists('storage_configs');
    }
};
