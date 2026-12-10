<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** UPI evidence for Roxmint/PayXL recharges. A GPay success can arrive before its UTR is known (UTR_PENDING). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recharge_orders', function (Blueprint $table) {
            $table->string('provider_utr', 64)->nullable()->index();
            $table->string('provider_evidence_status', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('recharge_orders', function (Blueprint $table) {
            $table->dropIndex(['provider_utr']);
            $table->dropColumn(['provider_utr', 'provider_evidence_status']);
        });
    }
};
