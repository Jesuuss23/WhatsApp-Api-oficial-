<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quick_replies', function (Blueprint $table) {
            $table->id();
            $table->string('atajo', 50)->unique();
            $table->string('tipo', 20)->default('texto'); 
            $table->string('titulo', 150)->nullable();
            $table->text('mensaje');
            $table->foreignId('category_id')->nullable()->constrained('quick_reply_categories')->nullOnDelete();
            $table->unsignedBigInteger('archivo_id')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_replies');
    }
};