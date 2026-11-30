<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 4: pagos con Culqi, links de pago y registro de pagos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('culqi_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->string('mode', 10)->default('test'); // test | live
            $table->string('public_key_test')->nullable();
            $table->text('secret_key_test')->nullable();   // cifrada
            $table->string('public_key_live')->nullable();
            $table->text('secret_key_live')->nullable();   // cifrada
            $table->string('rsa_id')->nullable();
            $table->text('rsa_public_key')->nullable();
            $table->string('webhook_token', 80);
            $table->json('enabled_methods')->nullable();
            $table->unsignedInteger('link_expiration_hours')->default(24);
            $table->timestamp('last_verified_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('PEN');
            $table->string('status', 20)->default('active')->index(); // active | paid | expired | cancelled
            $table->string('email')->nullable();
            $table->string('culqi_order_id')->nullable()->unique();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('payment_link_id')->nullable()->constrained('payment_links')->nullOnDelete();
            $table->foreignId('payment_method_id')->nullable()->constrained('payment_methods')->nullOnDelete();
            $table->string('provider', 20);            // culqi | manual
            $table->string('method', 30)->nullable();  // tarjeta | yape | pagoefectivo | transferencia | efectivo ...
            $table->string('status', 20)->index();     // review | paid | rejected | failed | refunded | partially_refunded
            $table->decimal('amount', 10, 2);
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->string('currency', 3)->default('PEN');
            $table->string('external_id')->nullable()->unique(); // chr_... / ord_...
            $table->string('proof_path')->nullable();
            $table->string('failure_message')->nullable();
            $table->string('mode', 10)->nullable();
            $table->json('raw')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('culqi_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->nullable()->index();
            $table->string('type')->nullable();
            $table->json('payload');
            $table->string('status', 20)->default('pending')->index(); // pending | processed | ignored | failed
            $table->text('error')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('paid_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('paid_at');
        });
        Schema::dropIfExists('culqi_events');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_links');
        Schema::dropIfExists('culqi_settings');
    }
};
