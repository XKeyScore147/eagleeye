<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_checks', function (Blueprint $table) {
            // What the provider charges EagleEye's owner for one call, and for which calls.
            $table->unsignedBigInteger('provider_cost_paise')->nullable()->after('default_price_paise');
            $table->string('provider_cost_basis', 16)->default('every_call')->after('provider_cost_paise'); // every_call | completed | found
        });
        Schema::table('verification_requests', function (Blueprint $table) {
            // Cost of this run, fixed when it finished. Null: no cost was set for the check at the time.
            $table->unsignedBigInteger('provider_cost_paise')->nullable()->after('charged_paise');
        });
    }

    public function down(): void
    {
        Schema::table('verification_requests', fn (Blueprint $t) => $t->dropColumn('provider_cost_paise'));
        Schema::table('verification_checks', fn (Blueprint $t) => $t->dropColumn(['provider_cost_paise', 'provider_cost_basis']));
    }
};
