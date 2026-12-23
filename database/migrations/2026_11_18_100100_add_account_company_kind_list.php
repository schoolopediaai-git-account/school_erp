<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What an accounts company is (accounts-multi-company-contract.md §1): a
 * list the school manages on Settings -> Lists -> Accounts. Starting values
 * only (ADR-017). insertOrIgnore on the list's unique key: safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('account_company_kind', [
            ['SCHOOL', 'School'],
            ['TRUST', 'Trust'],
            ['SOCIETY', 'Society'],
            ['OTHER', 'Other'],
        ]);
    }

    public function down(): void
    {
        $kinds = DB::table('lookups')->where('school_id', 0)->where('type', 'account_company_kind')->pluck('id');

        // Companies still point at these kinds until 2026_11_18_100000 rolls back.
        if (Schema::hasTable('account_companies')) {
            DB::table('account_companies')->whereIn('kind_id', $kinds)->update(['kind_id' => null]);
        }

        DB::table('lookups')->whereIn('id', $kinds)->delete();
    }
};
