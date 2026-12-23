<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The RTE quota is the school's to set (owner, 2026-10-05): 25% of entry-class
 * seats under the RTE Act unless the state says otherwise. One decimal place,
 * for a state that sets 12.5%. Existing schools get 25 from the default.
 *
 * Resumable: the column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('schools', 'rte_quota_percent')) {
            return;
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->decimal('rte_quota_percent', 4, 1)->unsigned()->default(25)->after('admission_prefix');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('schools', 'rte_quota_percent')) {
            return;
        }

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn('rte_quota_percent');
        });
    }
};
