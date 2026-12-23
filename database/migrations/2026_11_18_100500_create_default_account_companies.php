<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One default company per school (plan §3.4): every voucher, ledger and year
 * the school has today belongs to it. Named after the school, with the
 * school's address, phone and email - the school renames it on Accounts ->
 * Setup -> Companies.
 *
 * Resumable: a school that already has a company is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $kindId = DB::table('lookups')->where('school_id', 0)->where('type', 'account_company_kind')->where('code', 'SCHOOL')->value('id');

        foreach (DB::table('schools')->orderBy('id')->get() as $school) {
            if (DB::table('account_companies')->where('school_id', $school->id)->exists()) {
                continue;
            }

            $name = mb_substr(trim((string) $school->name) !== '' ? (string) $school->name : 'School', 0, 150);

            DB::table('account_companies')->insert([
                'school_id' => $school->id,
                'name' => $name,
                'short_name' => mb_substr(trim((string) ($school->code ?? '')) !== '' ? (string) $school->code : $name, 0, 30),
                'kind_id' => $kindId,
                'is_default' => true,
                'address' => $school->address !== null ? mb_substr((string) $school->address, 0, 500) : null,
                'phone' => $school->phone !== null ? mb_substr((string) $school->phone, 0, 30) : null,
                'email' => $school->email !== null ? mb_substr((string) $school->email, 0, 150) : null,
                'receipt_series' => 'shared',
                'chart' => 'school',
                'is_active' => true,
                'sort_order' => 10,
                'alive' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // The companies go with the table (create_account_companies_table).
    }
};
