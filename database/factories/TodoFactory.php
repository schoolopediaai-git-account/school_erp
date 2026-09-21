<?php

namespace Database\Factories;

use App\Models\Todo;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Todo>
 */
class TodoFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'title' => fake()->sentence(4),
            'note' => null,
            'due_on' => today(),
            'due_at' => null,
            'status' => Todo::PENDING,
            'completed_at' => null,
        ];
    }

    public function done(): static
    {
        return $this->state(fn () => ['completed_at' => now(), 'status' => Todo::DONE]);
    }

    /** Handed to the owner by somebody else. */
    public function assignedBy(User $assigner): static
    {
        return $this->state(fn () => ['assigned_by' => $assigner->id]);
    }
}
