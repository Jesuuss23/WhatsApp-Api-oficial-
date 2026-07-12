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
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->enum('estado', ['bot', 'en_atencion', 'pendiente', 'cerrada'])->default('bot');
            $table->timestamp('abierta_at')->useCurrent();
            $table->timestamp('cerrada_at')->nullable();
            $table->timestamps();
            $table->index('estado');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
