<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->enum('unidad', ['kilo', 'unidad']);
            $table->decimal('precio', 10, 2);
            $table->text('descripcion')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('ia_sections', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ia_resources', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('type', ['pdf', 'image', 'link']);
            $table->string('path', 2048);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ia_section_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ia_section_id')->constrained('ia_sections')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unique(['ia_section_id', 'product_id']);
        });

        Schema::create('ia_section_resource', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ia_section_id')->constrained('ia_sections')->cascadeOnDelete();
            $table->foreignId('ia_resource_id')->constrained('ia_resources')->cascadeOnDelete();
            $table->integer('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unique(['ia_section_id', 'ia_resource_id']);
        });

        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('bot_name')->default('Asistente');
            $table->string('bot_role')->default('Asesor de Ventas');
            $table->string('tone')->default('amigable');
            $table->text('system_prompt')->nullable();
            $table->boolean('is_global_active')->default(true);
            $table->boolean('read_audio_enabled')->default(true);
            $table->boolean('read_images_enabled')->default(true);
            $table->json('schedule')->nullable();
            $table->json('handoff_keywords')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('title');
            $table->string('account_number')->nullable();
            $table->string('account_holder')->nullable();
            $table->string('qr_image')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('zone_name');
            $table->json('districts');
            $table->decimal('cost', 10, 2)->default(0);
            $table->decimal('free_shipping_min_amount', 10, 2)->nullable();
            $table->string('estimated_time')->default('24 a 48 horas');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zones');
        Schema::dropIfExists('payment_methods');
        Schema::dropIfExists('ai_settings');
        Schema::dropIfExists('ia_section_resource');
        Schema::dropIfExists('ia_section_product');
        Schema::dropIfExists('ia_resources');
        Schema::dropIfExists('ia_sections');
        Schema::dropIfExists('products');
    }
};
