<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 11: pedidos hacia el otro sistema (webhook firmado con reintentos),
 * reserva de stock mientras se espera el pago y estado de vuelta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_sync_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_active')->default(false);
            $table->string('url', 2048)->nullable();
            $table->string('auth_type', 20)->default('none'); // none | bearer | header
            $table->string('auth_header', 100)->nullable();
            $table->text('auth_secret')->nullable(); // cifrado
            $table->text('signing_secret')->nullable(); // cifrado; firma de ida y de vuelta
            $table->json('events')->nullable();
            $table->unsignedInteger('reserve_minutes')->default(120); // 0 = sin reserva
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamps();
        });

        Schema::create('order_sync_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('event', 40);
            $table->json('payload');
            $table->string('status', 20)->default('pending'); // pending | sent | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_status')->nullable();
            $table->text('last_error')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['order_id', 'event']);
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->timestamp('expires_at')->nullable(); // null = hasta que el pedido se confirme o cancele
            $table->timestamps();
            $table->unique(['order_id', 'product_id']);
            $table->index(['product_id', 'expires_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('external_ref', 100)->nullable()->index();
            $table->string('fulfillment_status', 20)->nullable();
            $table->string('fulfillment_note', 255)->nullable();
            $table->timestamp('fulfillment_at')->nullable();
            $table->timestamp('stock_committed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['external_ref']);
            $table->dropColumn(['external_ref', 'fulfillment_status', 'fulfillment_note', 'fulfillment_at', 'stock_committed_at']);
        });
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('order_sync_deliveries');
        Schema::dropIfExists('order_sync_settings');
    }
};
