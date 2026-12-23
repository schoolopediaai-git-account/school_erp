<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * "Delivered up to message X at 10:41" - one row each time somebody's web
 * page or app receives new messages of a chat. Message info's "Delivered
 * to ... at" comes from here; the twin of ReadMark.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id the main database's users.id
 * @property int $up_to_message_id
 * @property Carbon $delivered_at
 */
class DeliveryMark extends Model
{
    public $timestamps = false;

    protected $connection = 'chat';

    protected $table = 'chat_delivery_marks';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'conversation_id' => 'integer',
            'user_id' => 'integer',
            'up_to_message_id' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }
}
