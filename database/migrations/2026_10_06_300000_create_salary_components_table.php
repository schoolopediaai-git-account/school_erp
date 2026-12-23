<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll (M16, docs/design/payroll-module.md §4.1, §16.1): the parts a
 * school's salaries are made of - Basic, DA, HRA, PF, a "Smart class
 * allowance" of its own. The school owns the list; code owns only the ways of
 * working an amount out (`calc`) and the statutory `system_code`s it has to
 * recognise (PF, ESI, PT, TDS, ADVANCE).
 *
 * A component is never deleted - it is switched off (`is_active`), so old
 * payslips, which carry their own snapshot, keep reading the same.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('salary_components')) {
            return;
        }

        Schema::create('salary_components', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('short_name', 20);
            // earning, deduction - SalaryComponent::KIND_*.
            $table->string('kind', 10);
            // fixed, percent_of, percent_of_gross, slab, manual - SalaryComponent::CALC_*.
            $table->string('calc', 20);
            // The default percent for new structures (percent_of, percent_of_gross).
            $table->decimal('percent', 7, 3)->nullable();
            // A ceiling on the month's amount; null = none.
            $table->decimal('max_amount', 12, 2)->nullable();
            // Cut day for day for absent and LWP days (earnings only).
            $table->boolean('prorate')->default(true);
            $table->boolean('counts_for_pf')->default(false);
            $table->boolean('counts_for_esi')->default(false);
            $table->boolean('taxable')->default(true);
            // The accounts ledger; null = the default salary ledger.
            $table->foreignId('ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            // BASIC, DA, HRA, PF, ESI, PT, TDS, ADVANCE - SalaryComponent::SYSTEM_CODES.
            $table->string('system_code', 20)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // NULLs never collide, so only the coded ones are unique.
            $table->unique(['school_id', 'system_code'], 'uq_salary_components_code');
            $table->index(['school_id', 'is_active', 'sort_order'], 'idx_salary_components_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_components');
    }
};
