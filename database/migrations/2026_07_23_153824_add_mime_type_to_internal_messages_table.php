<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
public function up()
{
    Schema::table('internal_messages', function (Blueprint $table) {
        if (!Schema::hasColumn('internal_messages', 'mime_type')) {
            $table->string('mime_type')->nullable()->after('attachment_path');
        }
    });
}

public function down()
{
    Schema::table('internal_messages', function (Blueprint $table) {
        $table->dropColumn('mime_type');
    });
}
};
