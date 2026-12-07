<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** EagleEye is an OSINT checking platform: rename the seeded demo checks, unless an admin already renamed them. */
return new class extends Migration
{
    private const NAMES = ['PAN Verification' => 'PAN Lookup', 'DIN Verification' => 'DIN Lookup', 'RC Verification' => 'RC Lookup'];

    public function up(): void
    {
        foreach (self::NAMES as $old => $new) {
            DB::table('verification_checks')->where('name', $old)->update(['name' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::NAMES as $old => $new) {
            DB::table('verification_checks')->where('name', $new)->update(['name' => $old]);
        }
    }
};
