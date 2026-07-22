<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('bot_name')->default('DonguBot');
            $table->string('bot_role')->default('Asesor de Ventas');
            $table->string('tone')->default('amigable'); // amigable, formal, vendedor
            $table->text('system_prompt')->nullable();
            $table->boolean('is_global_active')->default(true);
            $table->boolean('read_audio_enabled')->default(true);
            $table->boolean('read_images_enabled')->default(true);
            $table->json('schedule')->nullable(); // Horarios de atención
            $table->json('handoff_keywords')->nullable(); // Palabras clave para apagar bot (ej: "asesor", "reclamo")
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_settings');
    }
};