<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Copia local de las plantillas de Meta (se actualiza con un botón o cada noche).
        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 255);
            $table->string('language', 20);
            $table->string('category', 30)->nullable();
            $table->string('status', 30)->index();
            $table->string('header_format', 20)->nullable(); // TEXT | IMAGE | VIDEO | DOCUMENT
            $table->string('header_text', 255)->nullable();
            $table->text('body')->nullable();
            $table->string('footer', 255)->nullable();
            $table->json('buttons')->nullable();
            $table->unsignedTinyInteger('body_params')->default(0);
            $table->unsignedTinyInteger('header_params')->default(0);
            $table->boolean('supported')->default(true);
            $table->string('unsupported_reason', 255)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['name', 'language']);
        });

        // Configuración de los avisos automáticos (una fila).
        Schema::create('customer_message_settings', function (Blueprint $table) {
            $table->id();
            $table->json('events')->nullable();
            $table->timestamps();
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('marketing_opt_out_at')->nullable();
            $table->string('opt_out_source', 20)->nullable(); // whatsapp | panel
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('cart_reminded_at')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->json('notified')->nullable();          // aviso => fecha, para no repetir
            $table->timestamp('survey_due_at')->nullable()->index();
            $table->timestamp('survey_sent_at')->nullable();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->timestamp('rated_at')->nullable();
        });

        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('status', 20)->default('draft')->index(); // draft | scheduled | sending | paused | completed | cancelled
            $table->string('template_name', 255);
            $table->string('template_language', 20);
            $table->json('params')->nullable();
            $table->string('header_url', 1000)->nullable();
            $table->json('filters')->nullable();
            $table->unsignedSmallInteger('per_minute')->default(20);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('recipients_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('pending'); // pending | queued | skipped
            $table->string('skip_reason', 120)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['campaign_id', 'status']);
            $table->index(['contact_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_recipients');
        Schema::dropIfExists('campaigns');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['survey_due_at']);
            $table->dropColumn(['notified', 'survey_due_at', 'survey_sent_at', 'rating', 'rated_at']);
        });
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('cart_reminded_at'));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn(['marketing_opt_out_at', 'opt_out_source']));
        Schema::dropIfExists('customer_message_settings');
        Schema::dropIfExists('whatsapp_templates');
    }
};
