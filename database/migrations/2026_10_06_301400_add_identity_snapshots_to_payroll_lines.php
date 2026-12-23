<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Department, PF/ESI numbers and bank on the sheet's row, copied when the
 * line is built. A month's payslip (and later its NEFT file) must show the
 * account that month's salary went to, not whatever the staff record says
 * today. Older lines keep nulls and the payslip falls back to the record.
 *
 * Resumable: each column is added only if missing.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'department' => 80,
        'pf_uan' => 20,
        'esi_number' => 20,
        'bank_name' => 80,
        'bank_account_no' => 30,
        'bank_ifsc' => 15,
    ];

    public function up(): void
    {
        $after = 'designation';

        foreach (self::COLUMNS as $column => $length) {
            if (! Schema::hasColumn('payroll_lines', $column)) {
                Schema::table('payroll_lines', fn (Blueprint $table) => $table->string($column, $length)->nullable()->after($after));
            }
            $after = $column;
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasColumn('payroll_lines', $column)) {
                Schema::table('payroll_lines', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
