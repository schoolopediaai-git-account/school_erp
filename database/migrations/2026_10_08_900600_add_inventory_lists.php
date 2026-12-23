<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Why stock was written off (inventory-module.md §4, §5.5): a list the school
 * manages on Settings -> Lists -> Inventory. Starting values only (ADR-017).
 * The department an issue goes to is the staff `department` list, reused.
 *
 * insertOrIgnore on the list's unique key, so running it again adds nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('inventory_writeoff_reason', [
            ['BROKEN', 'Broken'],
            ['LOST', 'Lost'],
            ['EXPIRED', 'Expired'],
            ['DAMAGED', 'Damaged (water, pests)'],
            ['STOLEN', 'Stolen'],
            ['USED_UP', 'Used up'],
            ['OTHER', 'Other'],
        ]);
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->where('type', 'inventory_writeoff_reason')->delete();
    }
};
