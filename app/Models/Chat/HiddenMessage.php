<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A message somebody took off their own screen ("Delete for me"). Everybody
 * else still sees it; the message row is not touched.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id the main database's users.id
 * @property int $message_id
 * @property ?Carbon $created_at
 */
class HiddenMessage extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'chat';

    protected $table = 'chat_hidden_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'user_id' => 'integer',
            'message_id' => 'integer',
        ];
    }
}
