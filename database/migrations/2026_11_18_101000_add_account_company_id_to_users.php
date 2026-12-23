<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The company this user last opened in Accounts (AccountsContext::switchTo).
 * Only Accounts screens follow it; null is the default company.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'account_company_id')) {
            return;
        }

        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('account_company_id')->nullable()->constrained('account_companies')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'account_company_id')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropConstrainedForeignId('account_company_id');
            });
        }
    }
};
