<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_settings', function (Blueprint $table) {
            // Nombre del asistente de auditoría: se usa en la palabra clave «Oye <nombre>».
            $table->string('assistant_name', 30)->default('Jesy')->after('assistant_model');
        });
    }

    public function down(): void
    {
        Schema::table('audit_settings', function (Blueprint $table) {
            $table->dropColumn('assistant_name');
        });
    }
};
