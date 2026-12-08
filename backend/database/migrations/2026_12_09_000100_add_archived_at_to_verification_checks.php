<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Checks that customers already ran are archived instead of deleted, so their history stays intact. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_checks', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('enabled');
            $table->string('archived_slug', 64)->nullable()->after('archived_at');
        });
    }

    public function down(): void
    {
        Schema::table('verification_checks', fn (Blueprint $t) => $t->dropColumn(['archived_at', 'archived_slug']));
    }
};
