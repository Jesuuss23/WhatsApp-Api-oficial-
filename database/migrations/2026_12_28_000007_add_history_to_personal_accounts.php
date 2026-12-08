<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_accounts', function (Blueprint $table) {
            $table->timestamp('history_imported_at')->nullable()->after('last_webhook_at');
            $table->timestamp('webhook_synced_at')->nullable()->after('history_imported_at');
        });
    }

    public function down(): void
    {
        Schema::table('personal_accounts', function (Blueprint $table) {
            $table->dropColumn(['history_imported_at', 'webhook_synced_at']);
        });
    }
};
