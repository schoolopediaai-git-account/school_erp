<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentSlab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One band of a slab component.
 *
 *     SalaryComponentSlab::factory()->for($pt, 'component')->create(['from_amount' => 15001, 'to_amount' => null, 'amount' => 200]);
 *
 * @extends Factory<SalaryComponentSlab>
 */
class SalaryComponentSlabFactory extends Factory
{
    protected $model = SalaryComponentSlab::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'component_id' => SalaryComponent::factory()->deduction()->slab(),
            'effective_from' => '2026-04-01',
            'from_amount' => '0',
            'to_amount' => null,
            'amount' => '0',
        ];
    }
}
