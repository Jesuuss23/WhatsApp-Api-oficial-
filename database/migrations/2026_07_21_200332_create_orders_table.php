<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->onDelete('cascade');
            $table->foreignId('contact_id')->constrained()->onDelete('cascade');
            
            // Atribución de Venta (¿Quién cerró la orden?)
            $table->enum('seller_type', ['ia', 'humano'])->default('ia');
            $table->foreignId('user_id')->nullable()->comment('Asesor humano que cerró/revisó la venta')->constrained('users');
            $table->foreignId('repartidor_id')->nullable()->comment('Repartidor asignado')->constrained('users');

            // Datos del Cliente y Entrega
            $table->string('client_name');
            $table->string('phone');
            $table->text('address');
            $table->string('district');
            $table->string('reference')->nullable();
            
            // Detalle de Pedido y Totales
            $table->text('order_details'); // Resumen de productos comprados
            $table->decimal('subtotal', 8, 2);
            $table->decimal('delivery_cost', 8, 2)->default(0.00);
            $table->decimal('total', 8, 2);

            // Pago
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods');
            $table->string('payment_proof_photo')->nullable(); // Foto del comprobante de Yape/Plin
            $table->string('operation_number')->nullable(); // Extraído por la IA de la imagen

            // Logística y Entrega
            $table->enum('status', [
                'pendiente_pago', 
                'pago_revision', 
                'aprobado_delivery', 
                'en_ruta', 
                'entregado', 
                'rechazado'
            ])->default('pago_revision');
            
            $table->string('delivery_evidence_photo')->nullable(); // Foto evidencia del repartidor
            $table->timestamp('delivered_at')->nullable();
            $table->json('referral_data')->nullable(); // Contexto del Anuncio de Meta

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};