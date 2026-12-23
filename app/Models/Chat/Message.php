<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message (docs/design/staff-chat-plan.md 5.3). "Delete for everyone"
 * fills deleted_at and keeps the row and its text for the log - so this is
 * deliberately not SoftDeletes: the chat shows "This message was deleted"
 * in its place, which needs the row.
 *
 * @property int $id
 * @property int $conversation_id
 * @property ?int $sender_id the main database's users.id; null for a system line nobody did
 * @property string $type text | file | image | system
 * @property ?string $body
 * @property ?int $file_id
 * @property ?int $reply_to_id
 * @property ?string $client_uuid
 * @property ?Carbon $edited_at
 * @property ?Carbon $deleted_at
 * @property ?int $deleted_by
 * @property ?Carbon $created_at
 */
class Message extends Model
{
    public const TEXT = 'text';

    public const FILE = 'file';

    public const IMAGE = 'image';

    public const SYSTEM = 'system';

    /** The longest message, in characters (plan 5.3). */
    public const MAX_LENGTH = 4000;

    public const UPDATED_AT = null;

    protected $connection = 'chat';

    protected $table = 'chat_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'sender_id' => 'integer',
            'file_id' => 'integer',
            'reply_to_id' => 'integer',
            'deleted_by' => 'integer',
            'edited_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /** @return BelongsTo<Message, $this> */
    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }
}
