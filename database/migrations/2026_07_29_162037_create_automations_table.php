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
            $table->json('tag_ids'); // IDs de las etiquetas
            $table->text('message_text')->nullable(); // Mensaje para <24h
            $table->string('template_name')->nullable(); // Template para >24h
            $table->string('language')->default('es');
            $table->integer('delay_minutes')->default(0);
            $table->boolean('use_ia_for_message')->default(false);
            $table->integer('ia_window_messages')->default(10);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automations');
    }
};