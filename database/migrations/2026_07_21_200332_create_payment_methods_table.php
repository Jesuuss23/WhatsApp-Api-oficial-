<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('type'); // yape, plin, bcp, bbva, interbank
            $table->string('title'); // ej: "Yape Oficial Donguando"
            $table->string('account_number')->nullable();
            $table->string('account_holder')->nullable(); // Titular de la cuenta
            $table->string('qr_image_path')->nullable(); // Ruta de la imagen del QR
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};