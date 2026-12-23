<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A safe query Claude wrote, kept for one role so the same question is
 * answered again without Claude (App\Services\Chatbot\Saved\SavedQueries,
 * docs/design/chatbot-rag-plan.md §6).
 *
 * Never the data: the SQL over the ds_ datasets, the named params it needs
 * (param => slot), the datasets it reads (checked against the asker's menu
 * before every run) and the summary template per language.
 *
 * @property int $id
 * @property string $role_key
 * @property string $pattern
 * @property string $english_question
 * @property string $sql
 * @property string $sql_hash
 * @property ?array<string, ?string> $params
 * @property ?list<string> $datasets
 * @property ?array<string, string> $summary_templates
 * @property string $status
 * @property int $uses_count
 * @property ?Carbon $last_used_at
 * @property ?int $created_by_log_id
 */
class ChatbotSavedQuery extends Model
{
    use BelongsToSchool;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const OFF = 'off';

    protected $guarded = ['id'];

    protected $attributes = [
        'status' => self::PENDING,
        'uses_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'datasets' => 'array',
            'summary_templates' => 'array',
            'uses_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return HasMany<ChatbotQueryPhrasing, $this> */
    public function phrasings(): HasMany
    {
        return $this->hasMany(ChatbotQueryPhrasing::class, 'saved_query_id');
    }
}
