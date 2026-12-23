<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One call the chatbot made to an AI provider (App\Services\Chatbot\AiTrainer);
 * `provider` is the chatbot_settings.provider code it went to.
 * Holds the question's shape, never its text. Append-only.
 */
class ChatbotAiCall extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('chatbot_ai_calls rows are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'ok' => 'boolean',
            'confidence' => 'decimal:3',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
