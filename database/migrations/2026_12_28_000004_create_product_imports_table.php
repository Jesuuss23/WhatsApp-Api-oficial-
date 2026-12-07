<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Importaciones de productos desde Excel: archivo leído, columnas elegidas y resultado. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('filename', 255);
            $table->json('headers');
            $table->longText('rows'); // JSON: filas del archivo tal como vienen
            $table->json('mapping')->nullable(); // campo → índice de columna
            $table->json('values')->nullable(); // valores de unidad y estado traducidos
            $table->json('ai')->nullable(); // lo que propuso la IA (o por qué no se usó)
            $table->string('status', 20)->default('draft'); // draft, queued, running, done, failed
            $table->json('report')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_imports');
    }
};
