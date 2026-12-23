<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A student's accounts company picked by hand - read only when the school
 * finds companies "manually" (schools.accounts_company_by = manual,
 * StudentCompanyResolver). Null: the default company.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('students', 'account_company_id')) {
            return;
        }

        Schema::table('students', function (Blueprint $t) {
            $t->foreignId('account_company_id')->nullable()->constrained('account_companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'account_company_id')) {
            Schema::table('students', function (Blueprint $t) {
                $t->dropConstrainedForeignId('account_company_id');
            });
        }
    }
};
