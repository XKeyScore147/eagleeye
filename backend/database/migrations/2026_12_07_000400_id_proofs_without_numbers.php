<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** ID proof is now Aadhaar, PAN, Driving License, Press ID or Police ID, by photo only (no ID number). */
return new class extends Migration
{
    public function up(): void
    {
        $proofs = [['aadhaar', 'Aadhaar card'], ['pan', 'PAN card'], ['driving_licence', 'Driving License'], ['press_id', 'Press ID'], ['police_id', 'Police ID']];
        foreach ($proofs as $i => [$code, $name]) {
            $values = ['name' => $name, 'number_required' => false, 'number_pattern' => null, 'number_hint' => null, 'document_requirement' => 'required', 'sort_order' => $i + 1, 'active' => true, 'updated_at' => now()];
            if (DB::table('id_types')->where('code', $code)->exists()) {
                DB::table('id_types')->where('code', $code)->update($values);
            } else {
                DB::table('id_types')->insert($values + ['code' => $code, 'created_at' => now()]);
            }
        }
        // Older types stay for existing applications but are no longer offered.
        DB::table('id_types')->whereNotIn('code', array_column($proofs, 0))->update(['active' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('id_types')->update(['active' => true]);
    }
};
