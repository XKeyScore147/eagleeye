<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('check_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name');
            $table->string('icon', 64)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('provider_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('provider', 100);
            $table->string('environment', 16); // mock | test | production
            $table->text('secrets_encrypted'); // encrypted JSON map key => value
            $table->json('allowed_hosts');     // exact HTTPS hostnames
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('verification_checks', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name');
            $table->foreignId('category_id')->nullable()->constrained('check_categories')->nullOnDelete();
            $table->string('icon', 64)->nullable();
            $table->string('description', 500)->nullable();
            $table->unsignedBigInteger('default_price_paise');
            $table->string('access_policy', 16)->default('all'); // all | grant
            $table->unsignedInteger('daily_limit_per_user')->nullable();
            $table->unsignedInteger('monthly_limit_per_user')->nullable();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->timestamps();
        });

        Schema::create('verification_check_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verification_check_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('status', 16)->default('draft'); // draft | published | archived
            $table->foreignId('test_credential_id')->nullable()->constrained('provider_credentials')->nullOnDelete();
            $table->foreignId('production_credential_id')->nullable()->constrained('provider_credentials')->nullOnDelete();
            $table->json('request_config');   // method,url,query,headers,body_type,body,timeout_seconds,allow_redirects
            $table->json('form_schema');      // fields[]
            $table->json('response_schema');  // fields[], repeatables[]
            $table->json('outcome_rules');    // rules[]
            $table->json('consent')->nullable(); // {required,text,version,purpose_required}
            $table->json('sample_responses')->nullable();
            $table->text('import_source_redacted')->nullable();
            $table->json('import_warnings')->nullable();
            $table->unsignedBigInteger('price_paise_at_publish')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admins');
            $table->foreignId('published_by')->nullable()->constrained('admins');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['verification_check_id', 'version']);
        });

        Schema::create('user_check_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('verification_check_id')->constrained()->cascadeOnDelete();
            $table->boolean('granted')->default(true); // explicit grant (or deny when false)
            $table->unsignedBigInteger('price_override_paise')->nullable();
            $table->unsignedInteger('daily_limit')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'verification_check_id']);
        });
    }

    public function down(): void
    {
        foreach (['user_check_rules', 'verification_check_versions', 'verification_checks', 'provider_credentials', 'check_categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
