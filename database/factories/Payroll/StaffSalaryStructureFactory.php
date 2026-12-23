<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A staff member's salary version. Lines are added with withLines().
 *
 *     StaffSalaryStructure::factory()
 *         ->for($staff)
 *         ->withLines([$basic->id => '18000', $da->id => '17'])
 *         ->create(['effective_from' => '2026-04-01', 'gross' => '30000', 'pf_applicable' => true]);
 *
 * @extends Factory<StaffSalaryStructure>
 */
class StaffSalaryStructureFactory extends Factory
{
    protected $model = StaffSalaryStructure::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'template_id' => null,
            'effective_from' => '2026-04-01',
            'gross' => '0',
            'attendance_deduction' => true,
            'pf_applicable' => false,
            'esi_applicable' => false,
            'pt_applicable' => false,
            'note' => null,
        ];
    }

    /**
     * @param  array<int, string|int|null>  $values  component_id => value; a value may be [value, is_override]
     */
    public function withLines(array $values): static
    {
        return $this->afterCreating(function (StaffSalaryStructure $structure) use ($values) {
            foreach ($values as $componentId => $value) {
                [$value, $override] = is_array($value) ? [$value[0], (bool) ($value[1] ?? false)] : [$value, false];

                $structure->lines()->create([
                    'school_id' => $structure->school_id,
                    'component_id' => $componentId,
                    'value' => $value,
                    'is_override' => $override,
                ]);
            }
        });
    }

    public function statutory(bool $pf = true, bool $esi = true, bool $pt = true): static
    {
        return $this->state(['pf_applicable' => $pf, 'esi_applicable' => $esi, 'pt_applicable' => $pt]);
    }
}
