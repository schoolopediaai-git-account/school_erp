<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A salary template, optionally with its lines.
 *
 *     SalaryTemplate::factory()->withLines([$basic->id => '18000', $da->id => '17'])->create(['name' => 'TGT Teacher']);
 *
 * @extends Factory<SalaryTemplate>
 */
class SalaryTemplateFactory extends Factory
{
    protected $model = SalaryTemplate::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->jobTitle(),
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    /**
     * @param  array<int, string|int|null>  $values  component_id => value (rupees or percent)
     */
    public function withLines(array $values): static
    {
        return $this->afterCreating(function (SalaryTemplate $template) use ($values) {
            foreach ($values as $componentId => $value) {
                $template->lines()->create([
                    'school_id' => $template->school_id,
                    'component_id' => $componentId instanceof SalaryComponent ? $componentId->id : $componentId,
                    'value' => $value,
                ]);
            }
        });
    }
}
