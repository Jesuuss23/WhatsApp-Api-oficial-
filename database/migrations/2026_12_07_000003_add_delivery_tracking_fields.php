<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_runs', function (Blueprint $table) {
            $table->decimal('last_lat', 10, 7)->nullable();
            $table->decimal('last_lng', 10, 7)->nullable();
            $table->decimal('last_accuracy', 8, 2)->nullable();
            $table->timestamp('last_location_at')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('arrived_at')->nullable();
            $table->decimal('arrival_lat', 10, 7)->nullable();
            $table->decimal('arrival_lng', 10, 7)->nullable();
            $table->decimal('arrival_accuracy', 8, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['arrived_at', 'arrival_lat', 'arrival_lng', 'arrival_accuracy']);
        });

        Schema::table('delivery_runs', function (Blueprint $table) {
            $table->dropColumn(['last_lat', 'last_lng', 'last_accuracy', 'last_location_at']);
        });
    }
};
