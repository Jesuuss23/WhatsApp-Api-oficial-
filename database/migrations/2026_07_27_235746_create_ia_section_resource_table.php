<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ia_section_resource', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ia_section_id')->constrained('ia_sections')->onDelete('cascade');
            $table->foreignId('ia_resource_id')->constrained('ia_resources')->onDelete('cascade');
            $table->integer('order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unique(['ia_section_id', 'ia_resource_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ia_section_resource');
    }
};