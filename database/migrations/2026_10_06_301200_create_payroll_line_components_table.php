<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each component's amount on one sheet row - what the payslip is printed
 * from (payroll design §16.1). Name, kind and code are snapshots, so renaming
 * or switching off a component never changes an old payslip.
 *
 * `full_amount` is the month's amount before any cut, `amount` what was
 * actually paid or deducted. `is_manual` marks an amount typed on the sheet
 * (TDS, a bonus).
 *
 * Resumable: created only if missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_line_components')) {
            return;
        }

        Schema::create('payroll_line_components', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_id')->constrained('payroll_lines')->cascadeOnDelete();
            $table->foreignId('component_id')->constrained('salary_components')->restrictOnDelete();
            $table->string('name', 80);
            $table->string('short_name', 20);
            $table->string('kind', 10);
            $table->string('system_code', 20)->nullable();
            $table->decimal('full_amount', 12, 2)->default(0);
            $table->decimal('amount', 12, 2)->default(0);
            $table->boolean('is_manual')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['line_id', 'component_id'], 'uq_payroll_line_components');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_line_components');
    }
};
