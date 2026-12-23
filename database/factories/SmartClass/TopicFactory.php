<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Topic;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A topic under a chapter.
 *
 * @extends Factory<Topic>
 */
class TopicFactory extends Factory
{
    protected $model = Topic::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'chapter_id' => Chapter::factory(),
            'name' => 'Topic '.$this->faker->unique()->numberBetween(1, 999999),
            'sort_order' => 0,
            'is_active' => true,
        ];
    }
}
