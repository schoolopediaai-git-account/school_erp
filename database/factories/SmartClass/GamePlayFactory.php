<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\Game;
use App\Models\SmartClass\GamePlay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One finished play of a game by a student.
 *
 * @extends Factory<GamePlay>
 */
class GamePlayFactory extends Factory
{
    protected $model = GamePlay::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'game_id' => Game::factory(),
            'student_id' => 1,
            'user_id' => 1,
            'score' => 8,
            'max_score' => 10,
            'stars' => 3,
            'started_at' => now()->subMinutes(5),
            'finished_at' => now(),
        ];
    }
}
