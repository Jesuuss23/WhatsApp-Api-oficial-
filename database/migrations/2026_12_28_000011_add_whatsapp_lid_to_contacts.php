<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp identifica a muchos clientes con un id anónimo («…@lid») en vez de
 * su número. Se guarda la pareja id ↔ número para reconocer sus mensajes
 * aunque un aviso llegue solo con el «@lid».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('whatsapp_lid', 40)->nullable()->index()->after('whatsapp_id');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['whatsapp_lid']);
            $table->dropColumn('whatsapp_lid');
        });
    }
};
