<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffSalaryStructure;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One row of a sheet. Pass the run and the structure; the staff follows the
 * structure.
 *
 *     PayrollLine::factory()->for($run, 'run')->for($structure, 'structure')->create();
 *
 * @extends Factory<PayrollLine>
 */
class PayrollLineFactory extends Factory
{
    protected $model = PayrollLine::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'run_id' => PayrollRun::factory(),
            'structure_id' => StaffSalaryStructure::factory(),
            'staff_id' => fn (array $attributes) => StaffSalaryStructure::query()->whereKey($attributes['structure_id'])->value('staff_id'),
            'is_teaching' => true,
            'staff_name' => fake()->name(),
            'employee_code' => 'EMP/'.fake()->unique()->numerify('####'),
            'designation' => 'TGT',
            'days_in_month' => '31.0',
            'eligible_days' => '31.0',
            'lop_days' => '0.0',
            'pending_days' => '0.0',
            'payable_days' => '31.0',
            'gross_full' => '0',
            'gross_earned' => '0',
            'total_deductions' => '0',
            'net' => '0',
            'employer_pf' => '0',
            'employer_esi' => '0',
        ];
    }
}
