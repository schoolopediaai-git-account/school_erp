<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A fourth answer to "Who pays" on a fee head: **Assign to students** (code CHOSEN, "chosen students only")
 * (owner, 2026-10-13: "yha pe hi ek option do assign to student ka").
 *
 * Transport, hostel and bus fees are paid by some students of a class, not
 * by the class. Such a head is never given by class - not by "Give class fees
 * to all students", not on admission, not by the fee sheet - only to the
 * students picked on its row in Fee setup, step 1. Once picked, they are
 * billed like any other head.
 *
 * One national row in the school's own list (ADR-017); `maps_to` CHOSEN is
 * the behaviour the code branches on, so a school may rename the label.
 *
 * Resumable: insertOrIgnore on the (school_id, type, code) unique key.
 */
return new class extends Migration
{
    public function up(): void
    {
        $after = (int) DB::table('lookups')
            ->where('school_id', 0)
            ->where('type', 'fee_applies_to')
            ->max('sort_order');

        DB::table('lookups')->insertOrIgnore([
            'school_id' => 0,
            'type' => 'fee_applies_to',
            'code' => 'CHOSEN',
            'name' => 'Assign to students',
            'maps_to' => 'CHOSEN',
            'sort_order' => max($after, 30) + 10,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('lookups')->where('school_id', 0)->where('type', 'fee_applies_to')->where('code', 'CHOSEN')->value('id');

        if ($id === null || DB::table('fee_heads')->where('applies_to_id', $id)->exists()) {
            // A head still uses it: kept, or its foreign key would break.
            return;
        }

        DB::table('lookups')->where('id', $id)->delete();
    }
};
