<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_runs', function (Blueprint $table) {
            $table->id();
            $table->date('delivery_date');
            $table->foreignId('schedule_id')->nullable()->constrained('delivery_schedules')->nullOnDelete();
            $table->foreignId('schedule_exception_id')->nullable()->constrained('delivery_schedule_exceptions')->nullOnDelete();
            $table->string('name', 80);
            $table->time('departure_time');
            $table->time('cutoff_time');
            $table->unsignedTinyInteger('cutoff_days_before')->default(0);
            $table->unsignedSmallInteger('max_stops')->nullable();
            $table->foreignId('repartidor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('planned'); // planned | in_route | completed | cancelled
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['delivery_date', 'schedule_id'], 'delivery_runs_date_schedule_unique');
            $table->unique(['delivery_date', 'schedule_exception_id'], 'delivery_runs_date_exception_unique');
            $table->index(['delivery_date', 'status'], 'delivery_runs_date_status_index');
            $table->index(['repartidor_id', 'status'], 'delivery_runs_courier_status_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('delivery_run_id')->nullable()->constrained('delivery_runs')->nullOnDelete();
            $table->time('delivery_window_start')->nullable();
            $table->time('delivery_window_end')->nullable();
            $table->index(['delivery_run_id', 'status'], 'orders_delivery_run_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // En MySQL la llave foránea usa el índice: se quita primero.
            $table->dropForeign(['delivery_run_id']);
            $table->dropIndex('orders_delivery_run_status_index');
            $table->dropColumn(['delivery_run_id', 'delivery_window_start', 'delivery_window_end']);
        });

        Schema::dropIfExists('delivery_runs');
    }
};
