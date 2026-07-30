<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up()
    {
        Schema::table('automations', function (Blueprint $table) {
            $table->enum('last_message_direction', ['incoming', 'outgoing', 'both'])->default('both');
            $table->string('attachment_path')->nullable();
        });
    }

    public function down()
    {
        Schema::table('automations', function (Blueprint $table) {
            $table->dropColumn('last_message_direction');
            $table->dropColumn('attachment_path');
        });
    }
};
