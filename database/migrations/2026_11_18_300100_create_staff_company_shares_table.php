<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A salary split between accounts companies by percent (multi-company plan
 * §5.5): 60% CBSE school, 40% RBSE school. No rows: the whole salary is
 * booked in staff.account_company_id (or the default company). With rows
 * they add up to exactly 100.00 (StaffCompanyService refuses anything else).
 *
 * Resumable: the table only if missing, the CHECK only if absent.
 */
return new class extends Migration
{
    private const CHECK = 'chk_staff_company_shares_percent';

    public function up(): void
    {
        if (! Schema::hasTable('staff_company_shares')) {
            Schema::create('staff_company_shares', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained('account_companies')->cascadeOnDelete();
                $table->decimal('percent', 5, 2);
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->unique(['staff_id', 'company_id'], 'uq_staff_company_shares');
                $table->index('school_id', 'idx_staff_company_shares_school');
            });
        }

        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'staff_company_shares')
            ->where('CONSTRAINT_NAME', self::CHECK)
            ->exists();

        if (! $exists) {
            DB::statement('ALTER TABLE staff_company_shares ADD CONSTRAINT '.self::CHECK.' CHECK (percent > 0 AND percent <= 100)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_company_shares');
    }
};
