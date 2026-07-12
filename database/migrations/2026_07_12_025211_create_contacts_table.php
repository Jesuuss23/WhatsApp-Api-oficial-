<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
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
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
