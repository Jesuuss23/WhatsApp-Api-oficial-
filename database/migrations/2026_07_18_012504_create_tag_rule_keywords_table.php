<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tag_rule_keywords', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tag_rule_id')->constrained('tag_rules')->onDelete('cascade');
            $table->string('palabra_clave', 255);
            $table->enum('tipo_coincidencia', ['exact', 'contains'])->default('contains');
            $table->index('palabra_clave');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tag_rule_keywords');
    }
};