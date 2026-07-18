<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('links_comandos', function (Blueprint $table) {
            $table->id();
            $table->string('url', 2048);
            $table->string('titulo')->nullable();
            $table->text('descripcion')->nullable();
            $table->string('imagen', 2048)->nullable();
            $table->string('domain')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('links_comandos');
    }
};