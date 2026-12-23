<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two system roles for the accounts module (M10-36): the store keeper, who
 * will run inventory, and the auditor, who reads every report and voucher
 * and writes nothing. Their default abilities live in Abilities::DEFAULTS.
 *
 * insertOrIgnore on the unique code, so it can run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('roles')->insertOrIgnore([
            [
                'code' => 'store_keeper', 'name' => 'Store keeper', 'scope' => 'staff',
                'description' => 'Stock in, stock out and stock counts',
                'is_system' => true, 'sort_order' => 195, 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'code' => 'auditor', 'name' => 'Auditor', 'scope' => 'staff',
                'description' => 'Reads every account report and voucher; enters nothing',
                'is_system' => true, 'sort_order' => 196, 'created_at' => $now, 'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('roles')->whereIn('code', ['store_keeper', 'auditor'])->delete();
    }
};
