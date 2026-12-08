<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * No leídos por chat (antes por contacto): un mismo cliente puede tener un chat
 * por la línea oficial y otro por cada número personal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedInteger('unread_count')->default(0)->after('estado');
        });

        // Lo que ya estaba sin leer pasa al chat abierto más reciente de cada contacto.
        DB::table('contacts')->where('contador_sin_leer', '>', 0)->orderBy('id')
            ->chunkById(500, function ($contacts) {
                foreach ($contacts as $contact) {
                    $id = DB::table('conversations')->where('contact_id', $contact->id)->where('estado', '!=', 'cerrada')->max('id');
                    if ($id) {
                        DB::table('conversations')->where('id', $id)->update(['unread_count' => (int) $contact->contador_sin_leer]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('unread_count');
        });
    }
};
