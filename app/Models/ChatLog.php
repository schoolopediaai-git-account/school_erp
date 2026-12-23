<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One question asked of the chatbot. Never the answer - see the migration.
 * Written only by App\Services\Chatbot\ChatbotService. A question removed
 * on Reports -> Chatbot usage is soft-deleted, so it leaves every count and
 * the Bot training queue but the row is kept.
 */
class ChatLog extends Model
{
    use BelongsToSchool, SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:3',
            'helpful' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
