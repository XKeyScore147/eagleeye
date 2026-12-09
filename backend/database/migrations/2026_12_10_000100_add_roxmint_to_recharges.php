<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Roxmint hosted UPI recharges live in recharge_orders next to Razorpay ones (provider column). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recharge_orders', function (Blueprint $table) {
            $table->string('provider', 16)->default('razorpay')->after('currency')->index();
            $table->string('merchant_reference', 64)->nullable()->unique();
            $table->string('idempotency_key', 80)->nullable()->unique();
            $table->text('provider_request')->nullable(); // the exact JSON body sent on create; retries resend it byte for byte
            $table->string('provider_attempt_id', 80)->nullable()->unique();
            $table->string('provider_payment_id', 80)->nullable()->unique();
            $table->string('provider_status', 16)->nullable(); // PENDING | SUCCESS | FAILED | EXPIRED as last reported
            $table->string('checkout_url', 1000)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedSmallInteger('create_attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->unique('ledger_entry_id'); // one wallet credit per recharge
        });

        Schema::table('payment_events', function (Blueprint $table) {
            $table->string('provider', 16)->default('razorpay')->after('source')->index();
            $table->string('merchant_reference', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropIndex(['merchant_reference']);
            $table->dropIndex(['provider']);
            $table->dropColumn(['provider', 'merchant_reference']);
        });
        Schema::table('recharge_orders', function (Blueprint $table) {
            $table->dropUnique(['ledger_entry_id']);
            $table->dropUnique(['merchant_reference']);
            $table->dropUnique(['idempotency_key']);
            $table->dropUnique(['provider_attempt_id']);
            $table->dropUnique(['provider_payment_id']);
            $table->dropIndex(['provider']);
            $table->dropColumn(['provider', 'merchant_reference', 'idempotency_key', 'provider_request', 'provider_attempt_id', 'provider_payment_id',
                'provider_status', 'checkout_url', 'expires_at', 'create_attempts', 'last_error']);
        });
    }
};
