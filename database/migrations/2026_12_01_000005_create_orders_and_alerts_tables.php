<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $table->enum('seller_type', ['ia', 'humano'])->default('ia');
            $table->foreignId('user_id')->nullable()->comment('Asesor que cerró o revisó la venta')->constrained('users')->nullOnDelete();
            $table->foreignId('repartidor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('internal_conversation_id')->nullable()->constrained('internal_conversations')->nullOnDelete();
            $table->string('client_name');
            $table->string('phone');
            $table->text('address');
            $table->string('district');
            $table->string('reference')->nullable();
            $table->text('order_details');
            $table->text('context')->nullable();
            $table->decimal('subtotal', 10, 2);
            $table->decimal('delivery_cost', 10, 2)->default(0);
            $table->decimal('total', 10, 2);
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $table->string('payment_proof_photo')->nullable();
            $table->string('operation_number')->nullable();
            // pendiente_pago | pago_revision | aprobado_delivery | en_ruta | entregado | rechazado
            $table->string('status', 30)->default('pago_revision')->index();
            $table->string('delivery_evidence_photo')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->json('referral_data')->nullable();
            $table->timestamps();
        });

        Schema::create('order_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->text('message');
            $table->string('attachment_path')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->cascadeOnDelete();
            // pago_revision | riesgo_reclamo | oportunidad_venta | derivacion_humana | limite_intercambios
            $table->string('type', 40)->index();
            $table->enum('severity', ['baja', 'media', 'alta', 'critica'])->default('media');
            $table->text('key_message');
            $table->text('ai_context');
            $table->boolean('is_resolved')->default(false)->index();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_alerts');
        Schema::dropIfExists('order_messages');
        Schema::dropIfExists('orders');
    }
};
