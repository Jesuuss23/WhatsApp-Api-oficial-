<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->unsignedTinyInteger('weekday'); // ISO-8601: lunes=1 ... domingo=7
            $table->time('departure_time');
            $table->time('cutoff_time');
            $table->unsignedTinyInteger('cutoff_days_before')->default(0);
            $table->unsignedSmallInteger('max_stops')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['weekday', 'is_active']);
        });

        Schema::create('delivery_schedule_exceptions', function (Blueprint $table) {
            $table->id();
            $table->date('exception_date');
            $table->string('kind', 16); // closed | cancel | override | extra
            $table->foreignId('schedule_id')->nullable()->constrained('delivery_schedules')->cascadeOnDelete();
            $table->string('name', 80)->nullable();
            $table->time('departure_time')->nullable();
            $table->time('cutoff_time')->nullable();
            $table->unsignedTinyInteger('cutoff_days_before')->nullable();
            $table->unsignedSmallInteger('max_stops')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->index(['exception_date', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_schedule_exceptions');
        Schema::dropIfExists('delivery_schedules');
    }
};
