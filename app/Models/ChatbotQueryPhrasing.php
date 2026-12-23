<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One way of asking a saved query, in one language
 * (docs/design/chatbot-rag-plan.md §7, §8.4). `phrasing` keeps the
 * placeholders ({class} {section} {date} ...); `normalized` is the form a
 * question is compared in. Off: removed on Bot training, or a clash with
 * another saved query.
 *
 * @property int $id
 * @property int $saved_query_id
 * @property string $phrasing
 * @property string $normalized
 * @property string $language
 * @property string $source
 * @property string $status
 * @property int $uses_count
 * @property ?int $chat_log_id
 */
class ChatbotQueryPhrasing extends Model
{
    use BelongsToSchool;

    public const ON = 'on';

    public const OFF = 'off';

    public const SOURCE_CLAUDE = 'claude';

    public const SOURCE_ASKED = 'asked';

    public const SOURCE_ADMIN = 'admin';

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => self::ON,
        'source' => self::SOURCE_CLAUDE,
        'uses_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'uses_count' => 'integer',
        ];
    }

    /** @return BelongsTo<ChatbotSavedQuery, $this> */
    public function savedQuery(): BelongsTo
    {
        return $this->belongsTo(ChatbotSavedQuery::class, 'saved_query_id');
    }
}
