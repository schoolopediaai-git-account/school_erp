<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A reply Claude gave, kept for one role (App\Services\Chatbot\AiAnswers).
 *
 * `pending` until the person who asked marks it 👍, then `approved`: from
 * then on the same question from the same role is answered without Claude,
 * and the question is offered while typing. A reply built from the school's
 * data keeps only `tool_calls` (each {name, input}) - the tools run again,
 * for the person asking - never the data. `answer_text` is kept only for a
 * reply that read no data.
 *
 * @property string $question
 * @property string $normalized
 * @property ?string $answer_text
 * @property ?list<array{name: string, input: array<string, mixed>}> $tool_calls
 * @property ?list<array{label: string, url: string}> $links
 * @property string $status
 */
class ChatbotAiAnswer extends Model
{
    use BelongsToSchool;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'tool_calls' => 'array',
            'links' => 'array',
            'uses_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }
}
