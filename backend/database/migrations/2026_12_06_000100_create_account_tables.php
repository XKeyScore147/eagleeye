<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            // super_admin | account_reviewer | api_manager | billing_admin
            $table->string('role', 32)->index();
            $table->text('mfa_secret')->nullable(); // encrypted
            $table->timestamp('mfa_confirmed_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('id_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name');
            $table->boolean('number_required')->default(true);
            $table->string('number_pattern')->nullable(); // regex without delimiters
            $table->string('number_hint')->nullable();
            // required | optional | none
            $table->string('document_requirement', 16)->default('required');
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('user_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('id_type_id')->nullable()->constrained('id_types');
            $table->text('id_number_encrypted')->nullable();
            $table->string('id_number_masked', 64)->nullable();
            $table->text('intended_use')->nullable();
            // draft | submitted | more_info_required | approved | rejected
            $table->string('status', 32)->default('draft');
            $table->text('reviewer_message')->nullable(); // customer-facing
            $table->json('requested_fields')->nullable(); // fields the reviewer asked to update
            $table->unsignedInteger('submission_count')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('admins');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        // Every reviewer action, with internal notes kept separate from customer messages.
        Schema::create('application_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admin_id')->constrained('admins');
            // approve | request_info | reject | suspend | reinstate
            $table->string('action', 32);
            $table->text('reason')->nullable();          // customer-facing
            $table->text('internal_note')->nullable();   // staff only
            $table->json('requested_fields')->nullable();
            $table->string('from_status', 32);
            $table->string('to_status', 32);
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('user_id_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_application_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 100);
            $table->unsignedInteger('size_bytes');
            $table->string('sha256', 64);
            $table->string('side', 16)->default('front'); // front | back | other
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('purge_after')->nullable();
            $table->timestamps();
        });

        Schema::create('otp_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 8); // email | sms
            $table->string('purpose', 32)->default('signup'); // signup | contact_change | password_reset
            $table->string('destination');
            $table->string('code_hash', 128);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts');
            $table->unsignedSmallInteger('send_count')->default(1);
            $table->timestamp('last_sent_at');
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'channel', 'purpose']);
        });

        Schema::create('user_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('token_id')->nullable()->unique();
            $table->string('client', 16); // app | web
            $table->string('device_name')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('policy_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('policy', 32); // terms | privacy | check_consent
            $table->string('version', 32);
            $table->string('context')->nullable(); // e.g. check slug for consent
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('accepted_at');
            $table->index(['user_id', 'policy']);
        });
    }

    public function down(): void
    {
        foreach (['policy_acceptances', 'user_sessions', 'otp_challenges', 'user_id_documents', 'application_decisions', 'user_applications', 'id_types', 'admins'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
