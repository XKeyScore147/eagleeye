<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->char('currency', 3)->default('INR');
            // Integer paise. posted = sum(ledger); reserved = sum(active reservations).
            $table->bigInteger('posted_balance_paise')->default(0);
            $table->bigInteger('reserved_paise')->default(0);
            $table->timestamps();
        });

        // Append-only. Never updated or deleted; corrections are new, linked entries.
        Schema::create('wallet_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('direction', 6); // credit | debit
            // recharge | manual_credit | verification_charge | manual_credit_reversal | payment_refund | payment_dispute | dispute_reversal
            $table->string('category', 32);
            $table->unsignedBigInteger('amount_paise');
            $table->bigInteger('balance_after_paise');
            $table->string('posting_reference', 120)->unique(); // guarantees each economic event posts once
            $table->string('label');
            $table->string('method', 32)->nullable(); // bank_transfer | promotional_credit | billing_correction | razorpay
            $table->string('external_reference', 120)->nullable();
            $table->string('reason', 500)->nullable();
            $table->nullableMorphs('source');
            $table->foreignId('reverses_entry_id')->nullable()->constrained('wallet_ledger_entries');
            $table->foreignId('admin_id')->nullable()->constrained('admins');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('recharge_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('receipt', 40)->unique();
            $table->unsignedBigInteger('amount_paise');
            $table->char('currency', 3)->default('INR');
            $table->string('razorpay_order_id', 64)->nullable()->unique();
            $table->string('razorpay_payment_id', 64)->nullable()->unique();
            // created | paid | failed | expired
            $table->string('status', 16)->default('created')->index();
            $table->string('failure_reason')->nullable();
            $table->foreignId('ledger_entry_id')->nullable()->constrained('wallet_ledger_entries');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->string('source', 16); // webhook | checkout | reconcile
            $table->string('event_id', 120)->unique(); // provider event id or synthetic
            $table->string('event_type', 64);
            $table->string('razorpay_order_id', 64)->nullable()->index();
            $table->string('razorpay_payment_id', 64)->nullable()->index();
            $table->json('payload_summary');
            // received | processed | ignored | failed
            $table->string('status', 16)->default('received');
            $table->string('result')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recharge_order_id')->constrained();
            $table->string('kind', 16); // refund | dispute
            $table->string('external_id', 64)->unique(); // rfnd_... / disp_...
            $table->unsignedBigInteger('amount_paise');
            $table->string('status', 24);
            $table->foreignId('ledger_entry_id')->nullable()->constrained('wallet_ledger_entries');
            $table->unsignedBigInteger('shortfall_paise')->default(0);
            $table->foreignId('initiated_by')->nullable()->constrained('admins');
            $table->timestamps();
        });

        Schema::create('billing_review_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('kind', 32); // reversal_shortfall | refund_shortfall | dispute_shortfall | amount_mismatch | stale_reservation
            $table->bigInteger('amount_paise')->default(0);
            $table->string('description', 500);
            $table->nullableMorphs('subject');
            $table->string('status', 16)->default('open'); // open | resolved
            $table->foreignId('resolved_by')->nullable()->constrained('admins');
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['billing_review_items', 'payment_refunds', 'payment_events', 'recharge_orders', 'wallet_ledger_entries', 'wallets'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
