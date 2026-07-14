<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
        public function up(): void
        {
            Schema::table('conversations', function (Blueprint $table) {
                $table->foreignId('ultimo_lector_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        public function down(): void
        {
            Schema::table('conversations', function (Blueprint $table) {
                $table->dropConstrainedForeignId('ultimo_lector_id');
            });
        }
};
