<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One child's homework, marked done by their parent. The row is the fact:
 * undo deletes it. Written only through HomeworkService::markDone / undoDone.
 */
class HomeworkCompletion extends Model
{
    use BelongsToSchool;

    /**
     * The school's clock. marked_at is stored in IST like every time here
     * (no UTC anywhere); a teacher reads it against the school day.
     */
    public const TIMEZONE = 'Asia/Kolkata';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'marked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Homework, $this> */
    public function homework(): BelongsTo
    {
        return $this->belongsTo(Homework::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<User, $this> */
    public function markedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    /** "26 Sep 2026, 14:32" on the school's clock - the screen and the teacher's notice. */
    public function markedAtLabel(): string
    {
        return $this->marked_at->copy()->timezone(self::TIMEZONE)->format('j M Y, H:i');
    }
}
