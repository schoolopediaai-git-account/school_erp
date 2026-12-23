<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a school's payroll counts days and statutory deductions, as
 * effective-dated rows (payroll design §5.1, §6, §15, §16.1). No row means
 * the defaults of §15 (PayrollSettingsService::DEFAULTS). Rates are percents.
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_settings')) {
            return;
        }

        Schema::create('payroll_settings', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            // calendar, fixed_30, working - PayrollSetting::DAY_BASIS_*.
            $table->string('day_basis', 10)->default('calendar');
            $table->boolean('attendance_deduction')->default(true);
            // Null = lates never cut anything.
            $table->unsignedTinyInteger('lates_per_half_day')->nullable();
            $table->decimal('pf_employee_rate', 6, 3)->default(12);
            $table->decimal('pf_employer_rate', 6, 3)->default(12);
            // Null = no ceiling.
            $table->decimal('pf_wage_ceiling', 12, 2)->nullable()->default(15000);
            $table->decimal('esi_employee_rate', 6, 3)->default(0.75);
            $table->decimal('esi_employer_rate', 6, 3)->default(3.25);
            $table->decimal('esi_gross_limit', 12, 2)->default(21000);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'effective_from'], 'uq_payroll_settings_from');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_settings');
    }
};
