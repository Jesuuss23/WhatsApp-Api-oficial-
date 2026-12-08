<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El webhook de Evolution ahora trae los archivos (base64): los números se
 * vuelven a configurar solos en los próximos 10 minutos.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('personal_accounts')->update(['webhook_synced_at' => null]);
    }

    public function down(): void {}
};
