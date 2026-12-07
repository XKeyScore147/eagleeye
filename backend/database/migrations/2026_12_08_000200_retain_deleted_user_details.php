<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A deleted account keeps its details; email and mobile move here so they can sign up again.
            $table->string('deleted_email', 190)->nullable()->index();
            $table->string('deleted_mobile', 20)->nullable()->index();
            $table->string('deleted_by', 60)->nullable();
            $table->string('deletion_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['deleted_email']);
            $table->dropIndex(['deleted_mobile']);
            $table->dropColumn(['deleted_email', 'deleted_mobile', 'deleted_by', 'deletion_reason']);
        });
    }
};
