<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique(); // EE-... shown to user
            $table->foreignId('user_id')->constrained();
            $table->foreignId('verification_check_id')->constrained();
            $table->foreignId('verification_check_version_id')->constrained();
            $table->string('idempotency_key', 100);
            $table->string('payload_hash', 64);
            $table->unsignedBigInteger('price_paise');
            $table->unsignedBigInteger('charged_paise')->default(0);
            // pending | processing | completed | failed
            $table->string('status', 16)->default('pending')->index();
            // verified | no_match | failed (null while running)
            $table->string('outcome', 16)->nullable();
            $table->string('failure_code', 48)->nullable();
            $table->text('inputs_encrypted');
            $table->json('inputs_masked');
            $table->string('consent_version', 32)->nullable();
            $table->timestamp('consent_accepted_at')->nullable();
            $table->text('purpose')->nullable();
            $table->string('provider_reference', 120)->nullable();
            $table->string('client', 16)->default('app');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('verification_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verification_request_id')->constrained()->cascadeOnDelete();
            $table->string('environment', 16);
            $table->string('method', 8);
            $table->string('host');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('transport_error', 48)->nullable(); // timeout | connection | blocked_destination | response_too_large
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('mapped_outcome', 16)->nullable();
            $table->json('diagnostic')->nullable(); // redacted
            $table->timestamps();
        });

        Schema::create('verification_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verification_request_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('fields');      // mapped and masked result fields
            $table->json('rows')->nullable(); // repeatable sections
            $table->string('summary')->nullable();
            $table->timestamp('expires_at')->nullable()->index(); // retention
            $table->timestamps();
        });

        Schema::create('wallet_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('verification_request_id')->unique()->constrained();
            $table->unsignedBigInteger('amount_paise');
            $table->string('status', 16)->default('active')->index(); // active | settled | released
            $table->string('settlement_reference', 120)->unique();
            $table->string('release_reason', 48)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['wallet_reservations', 'verification_results', 'verification_attempts', 'verification_requests'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
