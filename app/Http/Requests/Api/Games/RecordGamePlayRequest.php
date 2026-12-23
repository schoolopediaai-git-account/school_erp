<?php

namespace App\Http\Requests\Api\Games;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/games/{game}/plays (docs/design/smart-class-games-plan.md
 * 7 Q6, 9.2a, 9.4): what the game gave SchoolGame.finish({score, max,
 * stars}), plus the chosen child (parents) and when play began. Every field
 * may be left out. GamePlays::record() clamps the numbers (0..999999.99,
 * stars 0..5, score never above max); only these keys are ever read.
 * started_at is local IST with no zone ("2026-11-20T10:05:09").
 */
class RecordGamePlayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'student_id' => ['nullable', 'integer', 'min:1'],
            'score' => ['nullable', 'numeric'],
            'max' => ['nullable', 'numeric'],
            'stars' => ['nullable', 'integer'],
            'started_at' => ['nullable', 'date'],
        ];
    }

    public function studentId(): ?int
    {
        return $this->filled('student_id') ? $this->integer('student_id') : null;
    }

    /** @return array{score?: mixed, max?: mixed, stars?: mixed, started_at?: mixed} */
    public function result(): array
    {
        /** @var array{score?: mixed, max?: mixed, stars?: mixed, started_at?: mixed} $result */
        $result = array_filter(
            $this->safe()->only(['score', 'max', 'stars', 'started_at']),
            fn ($value) => $value !== null,
        );

        return $result;
    }
}
