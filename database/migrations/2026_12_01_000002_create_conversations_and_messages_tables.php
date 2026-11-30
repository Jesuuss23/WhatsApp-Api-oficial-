<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // bot | humano | pendiente | cerrada
            $table->string('estado', 30)->default('bot')->index();
            $table->foreignId('ultimo_lector_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('abierta_at')->useCurrent();
            $table->timestamp('cerrada_at')->nullable();
            $table->timestamps();
        });

        // Respuestas rápidas (comandos)
        Schema::create('quick_reply_categories', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100);
            $table->string('icono', 10)->nullable();
            $table->timestamps();
        });

        Schema::create('archivos_comandos', function (Blueprint $table) {
            $table->id();
            $table->string('nombre_original');
            $table->string('ruta_archivo');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('tamano_bytes')->nullable();
            $table->enum('tipo_archivo', ['imagen', 'documento']);
            $table->timestamps();
        });

        Schema::create('links_comandos', function (Blueprint $table) {
            $table->id();
            $table->string('url', 2048);
            $table->string('titulo')->nullable();
            $table->text('descripcion')->nullable();
            $table->string('imagen', 2048)->nullable();
            $table->string('domain')->nullable();
            $table->timestamps();
        });

        Schema::create('quick_replies', function (Blueprint $table) {
            $table->id();
            $table->string('atajo', 50)->unique();
            $table->string('tipo', 20)->default('texto');
            $table->string('titulo', 150)->nullable();
            $table->text('mensaje');
            $table->foreignId('category_id')->nullable()->constrained('quick_reply_categories')->nullOnDelete();
            $table->foreignId('archivo_id')->nullable()->constrained('archivos_comandos')->nullOnDelete();
            $table->foreignId('link_id')->nullable()->constrained('links_comandos')->nullOnDelete();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Único: un reintento del webhook de Meta nunca duplica un mensaje.
            $table->string('meta_message_id')->nullable()->unique();
            $table->foreignId('reply_to_message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->foreignId('quick_reply_id')->nullable()->constrained('quick_replies')->nullOnDelete();
            $table->enum('direccion', ['incoming', 'outgoing']);
            $table->string('tipo', 30)->default('text');
            $table->string('estado', 20)->default('sent');
            $table->text('texto_cuerpo')->nullable();
            $table->json('referral_data')->nullable();
            $table->text('transcripcion')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
            $table->index(['contact_id', 'created_at']);
        });

        Schema::create('message_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->string('meta_media_id')->nullable();
            $table->string('ruta_archivo');
            $table->string('nombre_original')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('tamano_bytes')->nullable();
        });

        Schema::create('message_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('messages')->cascadeOnDelete();
            $table->decimal('latitud', 10, 8);
            $table->decimal('longitud', 11, 8);
            $table->string('nombre_lugar', 150)->nullable();
            $table->string('direccion_lugar', 255)->nullable();
        });

        Schema::create('message_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('read_at')->useCurrent();
            $table->unique(['conversation_id', 'user_id']);
        });

        Schema::create('favorite_stickers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('ruta_archivo');
            $table->string('nombre')->nullable();
            $table->timestamps();
        });

        Schema::create('link_previews', function (Blueprint $table) {
            $table->id();
            $table->string('url', 2048);
            $table->char('url_hash', 64)->unique();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('image', 2048)->nullable();
            $table->string('domain')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('link_previews');
        Schema::dropIfExists('favorite_stickers');
        Schema::dropIfExists('message_reads');
        Schema::dropIfExists('message_locations');
        Schema::dropIfExists('message_attachments');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('quick_replies');
        Schema::dropIfExists('links_comandos');
        Schema::dropIfExists('archivos_comandos');
        Schema::dropIfExists('quick_reply_categories');
        Schema::dropIfExists('conversations');
    }
};
