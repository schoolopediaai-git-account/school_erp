<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A way of asking that the chatbot has learned means a given answer
 * (`answer_key`). Pending until three different people confirm it
 * (App\Services\Chatbot\TrainingService); approved at once when an AI
 * classified it (AiTrainer - source 'claude' or 'openrouter', the provider's
 * behaviour code) or it came in a knowledge pack (KnowledgePack).
 */
class KbQuestion extends Model
{
    use BelongsToSchool;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const SOURCE_PEOPLE = 'people';

    public const SOURCE_CLAUDE = 'claude';

    public const SOURCE_OPENROUTER = 'openrouter';

    public const SOURCE_PACK = 'pack';

    /** A question the bot itself answered for sure, or a person marked 👍. */
    public const SOURCE_ANSWERED = 'answered';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'confirmed_by' => 'array',
            'confirm_count' => 'integer',
        ];
    }
}
