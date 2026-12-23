<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A safe query refused or failed - the reason only, never the SQL or any
 * data. Append-only; read by the usage report.
 *
 * @property ?int $chat_log_id
 * @property string $reason
 */
class ChatbotQueryReject extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
