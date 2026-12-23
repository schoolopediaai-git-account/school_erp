<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The accounts company a member of staff's salary is booked in
 * (multi-company plan §5.5). Null: the default company. When the salary is
 * split between companies (staff_company_shares) this holds the primary one
 * - the largest share - where salary advances post.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('staff', 'account_company_id')) {
            return;
        }

        Schema::table('staff', function (Blueprint $t) {
            $t->foreignId('account_company_id')->nullable()->constrained('account_companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('staff', 'account_company_id')) {
            Schema::table('staff', function (Blueprint $t) {
                $t->dropConstrainedForeignId('account_company_id');
            });
        }
    }
};
