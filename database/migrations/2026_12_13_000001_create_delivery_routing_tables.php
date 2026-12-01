<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 13: reparto más eficiente.
 *  - Ubicación de cada entrega y orden de ruta.
 *  - Efectivo cobrado en cada entrega y cierre de caja por repartidor y día.
 *  - Entregas hechas sin señal (llegan después, con su hora real y sin duplicarse).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_settings', function (Blueprint $table) {
            $table->id();
            $table->string('depot_address')->nullable();
            $table->decimal('depot_lat', 10, 7)->nullable();
            $table->decimal('depot_lng', 10, 7)->nullable();
            $table->timestamps();
        });

        Schema::create('cash_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repartidor_id')->constrained('users')->cascadeOnDelete();
            $table->date('date');
            $table->unsignedSmallInteger('orders_count')->default(0);
            $table->decimal('expected', 10, 2)->default(0);      // efectivo de los pedidos entregados
            $table->decimal('collected', 10, 2)->default(0);     // lo que el repartidor marcó al entregar
            $table->decimal('handed_over', 10, 2)->default(0);   // lo que entregó al cerrar caja
            $table->decimal('difference', 10, 2)->default(0);    // entregado - esperado
            $table->json('order_ids');
            $table->string('note', 500)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['repartidor_id', 'date']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('delivery_lat', 10, 7)->nullable()->after('reference');
            $table->decimal('delivery_lng', 10, 7)->nullable()->after('delivery_lat');
            $table->string('location_source', 15)->nullable()->after('delivery_lng'); // whatsapp | enlace | distrito | manual
            $table->unsignedSmallInteger('route_position')->nullable()->after('repartidor_id');
            $table->decimal('cash_collected', 10, 2)->nullable()->after('delivered_at');
            $table->string('delivery_note', 255)->nullable()->after('cash_collected');
            $table->string('offline_ref', 64)->nullable()->unique()->after('delivery_note');
            $table->timestamp('delivery_synced_at')->nullable()->after('offline_ref');
            $table->foreignId('cash_settlement_id')->nullable()->after('delivery_synced_at')->constrained('cash_settlements')->nullOnDelete();
            $table->index(['repartidor_id', 'status']);
            $table->index(['repartidor_id', 'delivered_at']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // MySQL usa estos índices para la llave foránea de repartidor_id: se deja uno simple.
            $table->index('repartidor_id');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['repartidor_id', 'status']);
            $table->dropIndex(['repartidor_id', 'delivered_at']);
            $table->dropConstrainedForeignId('cash_settlement_id');
            $table->dropUnique(['offline_ref']);
            $table->dropColumn(['delivery_lat', 'delivery_lng', 'location_source', 'route_position', 'cash_collected', 'delivery_note', 'offline_ref', 'delivery_synced_at']);
        });
        Schema::dropIfExists('cash_settlements');
        Schema::dropIfExists('delivery_settings');
    }
};
