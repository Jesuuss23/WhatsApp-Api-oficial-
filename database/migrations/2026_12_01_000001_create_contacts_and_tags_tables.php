<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('whatsapp_id', 30)->unique();
            $table->string('nombre_whatsapp', 150)->nullable();
            $table->string('nombre_personalizado', 150)->nullable();
            $table->unsignedInteger('contador_sin_leer')->default(0);
            $table->boolean('esta_intervenido')->default(false);
            $table->timestamps();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 50)->unique();
            $table->string('color_hex', 7)->default('#CCCCCC');
            $table->timestamps();
        });

        Schema::create('contact_tag', function (Blueprint $table) {
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->primary(['contact_id', 'tag_id']);
        });

        Schema::create('tag_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tag_id')->constrained('tags')->cascadeOnDelete();
            $table->enum('disparador', ['incoming', 'outgoing', 'both'])->default('both');
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('tag_rule_keywords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tag_rule_id')->constrained('tag_rules')->cascadeOnDelete();
            $table->string('palabra_clave', 255)->index();
            $table->enum('tipo_coincidencia', ['exact', 'contains'])->default('contains');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tag_rule_keywords');
        Schema::dropIfExists('tag_rules');
        Schema::dropIfExists('contact_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('contacts');
    }
};
