<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entregas fallidas («No entregado»), reprogramación y confirmación de carga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedTinyInteger('delivery_attempts')->default(0);
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason', 20)->nullable();
            $table->string('failure_note', 255)->nullable();
            $table->string('failure_ref', 64)->nullable()->unique();
            $table->timestamp('loaded_at')->nullable();
            $table->foreignId('loaded_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['loaded_by']);
            $table->dropUnique(['failure_ref']);
            $table->dropColumn(['delivery_attempts', 'failed_at', 'failure_reason', 'failure_note', 'failure_ref', 'loaded_at', 'loaded_by']);
        });
    }
};
