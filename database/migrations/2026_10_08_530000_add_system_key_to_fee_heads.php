<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A fee head the system itself charges to (L-20): `system_key` names it -
 * "library_fine" for the head a library fine is billed on. The school may
 * rename the head (its name is what the parent reads on the bill); the key
 * never changes, so the library always finds the same head.
 *
 * A system head is kept off the screens that price and assign heads (Fee
 * setup, Assign to students, Concessions): nobody prices a fine in advance.
 *
 * The head is made here for every school that exists now, and on first use
 * (LibraryFineService::feeHead) for a school added later. A school that
 * already has a head with the code LIBRARY_FINE keeps it - it becomes the
 * system head.
 *
 * Resumable: DDL is not transactional, so every step checks before it acts.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const KEY = 'library_fine';

    private const CODE = 'LIBRARY_FINE';

    public function up(): void
    {
        if (! Schema::hasColumn('fee_heads', 'system_key')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->string('system_key', 30)->nullable()->after('code');
                $table->index(['school_id', 'system_key'], 'idx_fee_heads_system_key');
            });
        }

        $kind = DB::table('lookups')->where('school_id', 0)->where('type', 'fee_head_kind')->where('code', 'OTHER')->value('id');
        $everyone = DB::table('lookups')->where('school_id', 0)->where('type', 'fee_applies_to')->where('code', 'ALL')->value('id');

        if ($kind === null) {
            return;
        }

        $now = now();

        foreach (DB::table('schools')->pluck('id') as $schoolId) {
            $has = DB::table('fee_heads')->where('school_id', $schoolId)->where('system_key', self::KEY)->whereNull('deleted_at')->exists();

            if ($has) {
                continue;
            }

            $own = DB::table('fee_heads')->where('school_id', $schoolId)->where('code', self::CODE)->whereNull('deleted_at')->value('id');

            if ($own !== null) {
                DB::table('fee_heads')->where('id', $own)->update(['system_key' => self::KEY, 'updated_at' => $now]);

                continue;
            }

            DB::table('fee_heads')->insert([
                'school_id' => $schoolId,
                'code' => self::CODE,
                'system_key' => self::KEY,
                'name' => 'Library fine',
                'kind_id' => $kind,
                'applies_to_id' => $everyone,
                'applies_to' => 'ALL',
                'is_refundable' => false,
                'charge_once' => false,
                'sort_order' => 900,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // The heads stay: fees may already be billed on them.
        if (Schema::hasColumn('fee_heads', 'system_key')) {
            Schema::table('fee_heads', function (Blueprint $table) {
                $table->dropIndex('idx_fee_heads_system_key');
                $table->dropColumn('system_key');
            });
        }
    }
};
