<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\SalaryComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A salary component. Defaults to a fixed, prorated earning that counts for
 * nothing statutory. school_id comes from the school context (BelongsToSchool).
 *
 *     SalaryComponent::factory()->create(['name' => 'Basic', 'system_code' => 'BASIC', 'counts_for_pf' => true]);
 *     SalaryComponent::factory()->percentOf($basic, $da)->create(['name' => 'HRA', 'percent' => '10']);
 *     SalaryComponent::factory()->deduction()->manual()->create(['name' => 'TDS', 'system_code' => 'TDS']);
 *
 * @extends Factory<SalaryComponent>
 */
class SalaryComponentFactory extends Factory
{
    protected $model = SalaryComponent::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = ucfirst(fake()->unique()->words(2, true)).' allowance';

        return [
            'name' => $name,
            'short_name' => mb_substr($name, 0, 20),
            'kind' => SalaryComponent::KIND_EARNING,
            'calc' => SalaryComponent::CALC_FIXED,
            'percent' => null,
            'max_amount' => null,
            'prorate' => true,
            'counts_for_pf' => false,
            'counts_for_esi' => false,
            'taxable' => true,
            'system_code' => null,
            'sort_order' => fake()->numberBetween(1, 99),
            'is_active' => true,
        ];
    }

    public function earning(): static
    {
        return $this->state(['kind' => SalaryComponent::KIND_EARNING]);
    }

    /** A deduction, never prorated. */
    public function deduction(): static
    {
        return $this->state(['kind' => SalaryComponent::KIND_DEDUCTION, 'prorate' => false, 'taxable' => false]);
    }

    public function fixed(): static
    {
        return $this->state(['calc' => SalaryComponent::CALC_FIXED]);
    }

    /** A percent of the given components (salary_component_bases rows are written after create). */
    public function percentOf(SalaryComponent ...$bases): static
    {
        return $this->state(['calc' => SalaryComponent::CALC_PERCENT_OF])
            ->afterCreating(function (SalaryComponent $component) use ($bases) {
                foreach ($bases as $base) {
                    $component->bases()->attach($base->id, ['school_id' => $component->school_id]);
                }
            });
    }

    public function percentOfGross(?string $percent = null): static
    {
        return $this->state(['calc' => SalaryComponent::CALC_PERCENT_OF_GROSS, 'percent' => $percent]);
    }

    public function slab(): static
    {
        return $this->state(['calc' => SalaryComponent::CALC_SLAB]);
    }

    public function manual(): static
    {
        return $this->state(['calc' => SalaryComponent::CALC_MANUAL]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
