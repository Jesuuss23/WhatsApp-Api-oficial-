<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audits', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            $table->string('status', 20)->default('open'); // open | closing | closed
            $table->text('notes')->nullable(); // apuntes del supervisor durante la reunión
            $table->string('recording_path')->nullable(); // audio temporal: se borra al transcribir
            $table->unsignedInteger('recording_seconds')->nullable();
            $table->longText('transcript')->nullable();
            $table->text('summary')->nullable(); // resumen general del acta
            $table->json('operators_review')->nullable(); // diagnóstico por operador
            $table->string('ai_status', 20)->nullable(); // ok | off | error | budget
            $table->decimal('cost', 12, 6)->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unique(['audit_id', 'user_id']);
        });

        Schema::create('audit_commitments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audit_id')->constrained('audits')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // responsable
            $table->string('description', 500);
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('pending'); // pending | done | dropped
            $table->string('source', 10)->default('manual'); // ai | manual
            $table->text('review_note')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->foreignId('reviewed_in_audit_id')->nullable()->constrained('audits')->nullOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::table('audit_questions', function (Blueprint $table) {
            $table->foreignId('audit_id')->nullable()->after('user_id')->constrained('audits')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('audit_id');
        });
        Schema::dropIfExists('audit_commitments');
        Schema::dropIfExists('audit_participants');
        Schema::dropIfExists('audits');
    }
};
