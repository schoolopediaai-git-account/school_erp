<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Somebody in a chat (docs/design/staff-chat-plan.md 5.2). The row stays
 * when they leave or are removed (left_at), as the log of who was there
 * and how far they may still read.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id the main database's users.id
 * @property string $role admin | member
 * @property Carbon $joined_at
 * @property ?Carbon $left_at
 * @property int $last_delivered_message_id
 * @property int $last_read_message_id
 * @property int $cleared_up_to_message_id
 * @property ?Carbon $muted_until
 * @property bool $marked_unread
 * @property ?Carbon $pinned_at
 * @property ?Carbon $archived_at
 */
class Member extends Model
{
    public const ADMIN = 'admin';

    public const MEMBER = 'member';

    protected $connection = 'chat';

    protected $table = 'chat_members';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'user_id' => 'integer',
            'joined_at' => 'datetime',
            'left_at' => 'datetime',
            'last_delivered_message_id' => 'integer',
            'last_read_message_id' => 'integer',
            'cleared_up_to_message_id' => 'integer',
            'muted_until' => 'datetime',
            'marked_unread' => 'boolean',
            'pinned_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Still in the chat - not left, not removed.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('left_at');
    }

    public function isCurrent(): bool
    {
        return $this->left_at === null;
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ADMIN;
    }
}
