<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * The log of what changed in a chat (docs/design/staff-chat-plan.md 5.6):
 * group made, renamed, members added / removed / left, admins, messages
 * edited (old text in details) or deleted. Written once, never changed:
 * updating or deleting a row throws.
 *
 * @property int $id
 * @property int $conversation_id
 * @property ?int $actor_id the main database's users.id
 * @property string $event
 * @property ?int $target_user_id
 * @property ?int $message_id
 * @property ?array<string, mixed> $details
 * @property ?Carbon $created_at
 */
class Event extends Model
{
    public const GROUP_CREATED = 'group_created';

    public const RENAMED = 'renamed';

    public const PHOTO_CHANGED = 'photo_changed';

    public const MEMBER_ADDED = 'member_added';

    public const MEMBER_REMOVED = 'member_removed';

    public const MEMBER_LEFT = 'member_left';

    public const MADE_ADMIN = 'made_admin';

    public const REMOVED_AS_ADMIN = 'removed_as_admin';

    /** "Only admins can send" switched on or off (details: {on: bool}). */
    public const SEND_RULE_CHANGED = 'send_rule_changed';

    /** The group events that are also a grey line in the chat (message_id = that line). */
    public const GROUP_EVENTS = [
        self::GROUP_CREATED, self::RENAMED, self::PHOTO_CHANGED, self::MEMBER_ADDED, self::MEMBER_REMOVED,
        self::MEMBER_LEFT, self::MADE_ADMIN, self::REMOVED_AS_ADMIN, self::SEND_RULE_CHANGED,
    ];

    public const MESSAGE_EDITED = 'message_edited';

    public const MESSAGE_DELETED = 'message_deleted';

    public const UPDATED_AT = null;

    protected $connection = 'chat';

    protected $table = 'chat_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'actor_id' => 'integer',
            'target_user_id' => 'integer',
            'message_id' => 'integer',
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The chat log is written once and never changed.'));
        static::deleting(fn () => throw new LogicException('The chat log is written once and never removed.'));
    }
}
