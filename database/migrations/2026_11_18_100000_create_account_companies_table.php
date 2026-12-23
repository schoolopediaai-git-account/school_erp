<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts companies (docs/design/accounts-multi-company-plan.md §3.1): each
 * school merged into this ERP keeps its own books - ledgers, vouchers,
 * financial years - as one company, Tally-style. Not a second `schools` row:
 * the ERP still has one school; the company is an Accounts idea only.
 *
 * Resumable (MySQL cannot roll DDL back): every step checks first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('account_companies')) {
            Schema::create('account_companies', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 150);
                $table->string('short_name', 30);
                // School, Trust, Society, Other - lookups type account_company_kind.
                $table->foreignId('kind_id')->nullable()->constrained('lookups');
                // Exactly one per school (AccountCompanyService): old data and
                // every posting that names no company lands here.
                $table->boolean('is_default')->default(false);
                $table->string('address', 500)->nullable();
                $table->string('phone', 30)->nullable();
                $table->string('email', 150)->nullable();
                $table->string('logo_path')->nullable();
                $table->string('pan', 10)->nullable();
                $table->string('registration_no', 60)->nullable();
                $table->string('reg_12a', 60)->nullable();
                $table->string('reg_80g', 60)->nullable();
                $table->date('books_from')->nullable();
                $table->boolean('own_letterhead')->default(false);
                // shared: one receipt counter for every company; own: this
                // company's prefix and counter (wave 2, plan §5.1).
                $table->string('receipt_series', 10)->default('shared');
                $table->string('receipt_prefix', 10)->nullable();
                // Which ready chart was laid down: 'school' (the full school
                // chart) or 'tally' (Tally's primary groups only; the rest is
                // added piece by piece on first use) - ChartOfAccountsService.
                $table->string('chart', 10)->default('school');
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->unsignedTinyInteger('alive')->nullable()->default(1);
                $table->dateTime('deleted_at', 3)->nullable();
                $table->dateTime('created_at', 3)->nullable();
                $table->dateTime('updated_at', 3)->nullable();

                $table->unique(['school_id', 'name', 'alive'], 'uq_account_companies_name');
            });
        }

        foreach ([
            'chk_account_companies_series' => "receipt_series IN ('shared', 'own')",
            'chk_account_companies_chart' => "chart IN ('school', 'tally')",
        ] as $name => $check) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'account_companies')
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if (! $exists) {
                DB::statement("ALTER TABLE account_companies ADD CONSTRAINT {$name} CHECK ({$check})");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_companies');
    }
};
