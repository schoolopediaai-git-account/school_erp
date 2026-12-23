<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * "Read up to message X at 10:42" - one row each time somebody opens a chat
 * and reads new messages (docs/design/staff-chat-plan.md 5.5). Message
 * info's "Read at" comes from here.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id the main database's users.id
 * @property int $up_to_message_id
 * @property Carbon $read_at
 */
class ReadMark extends Model
{
    public $timestamps = false;

    protected $connection = 'chat';

    protected $table = 'chat_read_marks';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'user_id' => 'integer',
            'up_to_message_id' => 'integer',
            'read_at' => 'datetime',
        ];
    }
}
