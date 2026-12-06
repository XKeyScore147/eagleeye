<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('actor_type', 16); // admin | user | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 64)->index(); // e.g. document.viewed, application.approved
            $table->nullableMorphs('subject');
            $table->foreignId('user_id')->nullable()->index(); // the customer affected
            $table->json('context')->nullable(); // redacted
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64);     // application_approved, otp_signup ...
            $table->string('channel', 8);  // email | sms
            $table->string('subject')->nullable();
            $table->text('body');          // {{placeholders}}
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['key', 'channel']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('template_key', 64);
            $table->string('channel', 8);
            $table->string('destination_masked');
            $table->string('driver', 32);
            $table->string('status', 16); // sent | failed | skipped
            $table->string('provider_message_id')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['app_settings', 'notification_deliveries', 'notification_templates', 'audit_events'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
