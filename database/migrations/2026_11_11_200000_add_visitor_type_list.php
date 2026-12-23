<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Who is the visitor" (gate visitor, owner 2026-11-11): a list the school
 * manages on Settings -> Lists -> Front desk (ADR-017).
 *
 * One behaviour matters (lookups.maps_to, LookupBehaviours): a value that
 * works as PARENT asks the visitor book - the page and the gate app - for
 * the class, the section and the child. Every other value works as OTHER and
 * asks for none of them.
 *
 * Idempotent (insertOrIgnore). The live server gets the same in
 * database/updates/gate-visitor-2026-11-11.sql.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string, 2: string}> */
    public const ROWS = [
        ['PARENT', 'Parent', 'PARENT'],
        ['VENDOR', 'Vendor / Delivery', 'OTHER'],
        ['GUEST', 'Guest', 'OTHER'],
        ['JOB', 'Job applicant', 'OTHER'],
        ['OFFICIAL', 'Government official', 'OTHER'],
        ['OTHER', 'Other', 'OTHER'],
    ];

    public function up(): void
    {
        LookupBackfill::seed('visitor_type', self::ROWS);
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->where('type', 'visitor_type')->delete();
    }
};
