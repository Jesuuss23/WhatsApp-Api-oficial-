<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('zone_name'); // ej: "Lima Central", "SJL", "Cono Norte"
            $table->json('districts'); // Array de distritos: ["Miraflores", "San Isidro", "Surco"]
            $table->decimal('cost', 8, 2)->default(0.00);
            $table->decimal('free_shipping_min_amount', 8, 2)->nullable(); // Monto para envío gratis
            $table->string('estimated_time')->default('24 a 48 horas');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_zones');
    }
};