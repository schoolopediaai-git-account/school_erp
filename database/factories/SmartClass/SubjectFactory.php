<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A Smart class subject - a class subject in a new E-library class by
 * default.
 *
 *     Subject::factory()->inClass($classV)->create(['name' => 'Mathematics']);
 *     Subject::factory()->general()->create(['name' => 'Novel']);
 *
 * @extends Factory<Subject>
 */
class SubjectFactory extends Factory
{
    protected $model = Subject::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'sc_class_id' => ElibraryClass::factory(),
            'name' => 'Subject '.$this->faker->unique()->numberBetween(1, 999999),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }

    /** A class subject of this E-library class. */
    public function inClass(ElibraryClass $class): static
    {
        return $this->state(['sc_class_id' => $class->id]);
    }

    /** A general subject: no class. */
    public function general(): static
    {
        return $this->state(['sc_class_id' => null]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
