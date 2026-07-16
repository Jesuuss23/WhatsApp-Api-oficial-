<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quick_replies', function (Blueprint $table) {
            // Solo si no existe la columna
            if (!Schema::hasColumn('quick_replies', 'category_id')) {
                $table->foreignId('category_id')->nullable()->after('activo')->constrained('quick_reply_categories')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('quick_replies', function (Blueprint $table) {
            if (Schema::hasColumn('quick_replies', 'category_id')) {
                $table->dropForeign(['category_id']);
                $table->dropColumn('category_id');
            }
        });
    }
};