<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ai_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->onDelete('cascade');
            $table->foreignId('order_id')->nullable()->constrained()->onDelete('cascade');
            $table->enum('type', ['pago_revision', 'riesgo_reclamo', 'oportunidad_venta', 'derivacion_humana']);
            $table->enum('severity', ['baja', 'media', 'alta', 'critica'])->default('media');
            $table->text('key_message')->comment('Cita o mensaje clave del cliente');
            $table->text('ai_context')->comment('Análisis o resumen que hace la IA');
            $table->boolean('is_resolved')->default(false);
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_alerts');
    }
};