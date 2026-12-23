<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\ElibraryClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An E-library class - the hand-typed list, not the ERP's classes.
 *
 *     ElibraryClass::factory()->create(['name' => 'Class V']);
 *
 * @extends Factory<ElibraryClass>
 */
class ElibraryClassFactory extends Factory
{
    protected $model = ElibraryClass::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => 'Class '.$this->faker->unique()->numberBetween(1, 999999),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
