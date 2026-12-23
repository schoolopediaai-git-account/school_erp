<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guest and part-time staff paid by the hour (payroll design §8, §17 Phase
 * 2A). `pay_basis` is monthly (the structure's components, cut by days) or
 * hourly (Basic = hourly_rate x the hours typed on the sheet, never cut by
 * days). Existing structures are monthly.
 *
 * Resumable: each column is added only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('staff_salary_structures', 'pay_basis')) {
            Schema::table('staff_salary_structures', fn (Blueprint $t) => $t->string('pay_basis', 10)->default('monthly')->after('gross'));
        }

        if (! Schema::hasColumn('staff_salary_structures', 'hourly_rate')) {
            Schema::table('staff_salary_structures', fn (Blueprint $t) => $t->decimal('hourly_rate', 12, 2)->nullable()->after('pay_basis'));
        }
    }

    public function down(): void
    {
        foreach (['hourly_rate', 'pay_basis'] as $column) {
            if (Schema::hasColumn('staff_salary_structures', $column)) {
                Schema::table('staff_salary_structures', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
