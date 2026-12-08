<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_contacts_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->string('account_email')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->timestamp('access_token_expires_at')->nullable();
            $table->string('group_resource_name')->nullable();
            $table->text('sync_token')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_push_at')->nullable();
            $table->timestamp('last_pull_at')->nullable();
            $table->timestamp('initial_sync_started_at')->nullable();
            $table->timestamp('initial_sync_finished_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->string('google_resource_name', 64)->nullable()->index();
            $table->string('google_etag', 128)->nullable();
            $table->timestamp('google_synced_at')->nullable();
            $table->string('google_error', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['google_resource_name']);
            $table->dropColumn(['google_resource_name', 'google_etag', 'google_synced_at', 'google_error']);
        });
        Schema::dropIfExists('google_contacts_settings');
    }
};
