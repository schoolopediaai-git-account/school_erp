<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The lists a parent appointment is made from (appointments-plan.md §9):
 * whom a parent may meet, the time slots, and why the desk declines one.
 * Built-in rows (school_id 0), so every school - those already running
 * included - has them at once; Settings -> Lists -> Front desk renames, adds
 * and switches off as it likes (ADR-017).
 *
 * A decline reason that works as OTHER asks the desk for a note
 * (lookups.maps_to, LookupBehaviours), as the enquiry reject reasons do.
 *
 * Idempotent (insertOrIgnore). The live server gets the same rows from
 * docs/design/appointments-update.sql.
 */
return new class extends Migration
{
    /** @var array<string, list<array{0: string, 1: string, 2?: string}>> */
    public const LISTS = [
        'appointment_with' => [
            ['FRONT_OFFICE', 'Front office'],
            ['ACCOUNTS', 'Accounts'],
            ['PRINCIPAL', 'Principal'],
        ],
        'appointment_slot' => [
            ['S09_10', '9–10'],
            ['S10_11', '10–11'],
            ['S11_12', '11–12'],
            ['S12_13', '12–1'],
            ['S14_15', '2–3'],
        ],
        'appointment_decline_reason' => [
            ['NOT_AVAILABLE', 'Not available that day', 'REASON'],
            ['ANOTHER_DAY', 'Please come another day', 'REASON'],
            ['OTHER', 'Other', 'OTHER'],
        ],
    ];

    public function up(): void
    {
        foreach (self::LISTS as $type => $rows) {
            LookupBackfill::seed($type, $rows);
        }
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->whereIn('type', array_keys(self::LISTS))->delete();
    }
};
