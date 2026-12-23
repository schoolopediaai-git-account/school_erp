<?php

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A file sent in a chat (docs/design/staff-chat-plan.md 5.4, 9). The file
 * is on the private disk at disk_path, never in public/; it is downloaded
 * only through the ERP, which checks the person is (or was) in the chat.
 *
 * @property int $id
 * @property int $uploaded_by the main database's users.id
 * @property string $disk_path
 * @property string $original_name
 * @property string $mime
 * @property int $size_bytes
 * @property ?int $width
 * @property ?int $height
 * @property ?string $thumb_path
 * @property string $sha256
 * @property ?Carbon $created_at
 */
class File extends Model
{
    public const UPDATED_AT = null;

    protected $connection = 'chat';

    protected $table = 'chat_files';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'uploaded_by' => 'integer',
            'size_bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }
}
