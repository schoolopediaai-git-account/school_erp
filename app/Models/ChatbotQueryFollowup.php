<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A learnt follow-up (docs/design/chatbot-rag-plan.md §9.4): after the saved
 * query `from` answered, a follow-up of this pattern in this language means
 * the saved query `to`. Kept on 👍 of a Claude-written follow-up; off when an
 * admin removed it on Bot training, or when the same step was learnt towards
 * two different queries (a clash).
 *
 * @property int $id
 * @property int $from_saved_query_id
 * @property int $to_saved_query_id
 * @property string $pattern
 * @property string $normalized
 * @property string $language
 * @property string $status
 * @property int $uses_count
 */
class ChatbotQueryFollowup extends Model
{
    use BelongsToSchool;

    public const ON = 'on';

    public const OFF = 'off';

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => self::ON,
        'uses_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'uses_count' => 'integer',
        ];
    }

    /** @return BelongsTo<ChatbotSavedQuery, $this> */
    public function fromQuery(): BelongsTo
    {
        return $this->belongsTo(ChatbotSavedQuery::class, 'from_saved_query_id');
    }

    /** @return BelongsTo<ChatbotSavedQuery, $this> */
    public function toQuery(): BelongsTo
    {
        return $this->belongsTo(ChatbotSavedQuery::class, 'to_saved_query_id');
    }
}
