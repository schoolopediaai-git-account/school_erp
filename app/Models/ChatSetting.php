<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * A school's staff chat settings, one row in the main database
 * (docs/design/staff-chat-plan.md 4.3, 9). Read with current(), which makes
 * the row with the defaults the first time. Read and saved through
 * App\Services\Chat\ChatSettingsService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $max_file_mb the most one file may be, in MB
 * @property list<string>|null $allowed_file_types codes of the `chat_file_type` list; null for all of them
 * @property int $max_group_members
 * @property int $edit_minutes how long after sending a message may be edited; 0 for never
 * @property int $delete_minutes how long after sending a message may be deleted for everyone; 0 for never
 * @property int|null $updated_by
 */
class ChatSetting extends Model
{
    use BelongsToSchool, RecordsActivity;

    public const DEFAULT_MAX_FILE_MB = 5;

    public const DEFAULT_MAX_GROUP_MEMBERS = 100;

    public const DEFAULT_EDIT_MINUTES = 15;

    public const DEFAULT_DELETE_MINUTES = 60;

    protected $guarded = ['id', 'school_id'];

    protected $attributes = [
        'max_file_mb' => self::DEFAULT_MAX_FILE_MB,
        'max_group_members' => self::DEFAULT_MAX_GROUP_MEMBERS,
        'edit_minutes' => self::DEFAULT_EDIT_MINUTES,
        'delete_minutes' => self::DEFAULT_DELETE_MINUTES,
    ];

    protected function casts(): array
    {
        return [
            'max_file_mb' => 'integer',
            'allowed_file_types' => 'array',
            'max_group_members' => 'integer',
            'edit_minutes' => 'integer',
            'delete_minutes' => 'integer',
        ];
    }

    /** This school's row, made with the defaults the first time it is read. */
    public static function current(): self
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        $existing = static::query()->where('school_id', $schoolId)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            $row = new self;
            $row->forceFill(['school_id' => $schoolId])->save();

            return $row->refresh();
        } catch (QueryException) {
            // Two first reads at once: the other one made it.
            return static::query()->where('school_id', $schoolId)->firstOrFail();
        }
    }

    public function activityLabel(): string
    {
        return __('Chat settings');
    }
}
