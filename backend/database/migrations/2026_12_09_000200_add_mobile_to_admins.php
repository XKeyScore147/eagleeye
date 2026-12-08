<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff mobile numbers, for sign-in codes over WhatsApp. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admins', fn (Blueprint $t) => $t->string('mobile', 20)->nullable()->after('email'));
    }

    public function down(): void
    {
        Schema::table('admins', fn (Blueprint $t) => $t->dropColumn('mobile'));
    }
};
