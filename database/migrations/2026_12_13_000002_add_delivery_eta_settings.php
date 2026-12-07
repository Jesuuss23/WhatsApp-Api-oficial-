<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_settings', function (Blueprint $table) {
            $table->decimal('average_speed_kmh', 5, 2)->default(20)->after('depot_lng');
            $table->unsignedTinyInteger('distance_margin_percent')->default(35)->after('average_speed_kmh');
            $table->unsignedSmallInteger('stop_service_minutes')->default(8)->after('distance_margin_percent');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_settings', function (Blueprint $table) {
            $table->dropColumn(['average_speed_kmh', 'distance_margin_percent', 'stop_service_minutes']);
        });
    }
};
