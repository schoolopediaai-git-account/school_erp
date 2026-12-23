<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A chapter of a subject - of a class subject (in a new E-library class)
 * unless a subject is given.
 *
 *     Chapter::factory()->create(['subject_id' => $maths->id]);
 *
 * @extends Factory<Chapter>
 */
class ChapterFactory extends Factory
{
    protected $model = Chapter::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'subject_id' => Subject::factory(),
            'number' => (string) $this->faker->numberBetween(1, 20),
            'name' => 'Chapter '.$this->faker->unique()->numberBetween(1, 999999),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }
}
