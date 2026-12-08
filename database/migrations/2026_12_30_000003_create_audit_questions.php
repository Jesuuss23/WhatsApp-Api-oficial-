<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('thread', 40)->index();
            $table->text('question');
            $table->text('answer')->nullable();
            $table->json('context')->nullable(); // rango y operador elegidos en pantalla
            $table->json('tool_calls')->nullable(); // herramientas usadas, sin los resultados completos
            $table->string('status', 20)->default('ok'); // ok | error | budget
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 12, 6)->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::table('audit_settings', function (Blueprint $table) {
            $table->string('assistant_model', 100)->nullable()->after('summary_model');
        });
    }

    public function down(): void
    {
        Schema::table('audit_settings', function (Blueprint $table) {
            $table->dropColumn('assistant_model');
        });
        Schema::dropIfExists('audit_questions');
    }
};
