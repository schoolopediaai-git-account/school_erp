<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the marks change log (M11-07): a mark or grade changed or
 * cleared after it had a value, or a list submitted or reopened. Only ever
 * added, by MarkEntryService.
 */
class ExamMarkChange extends Model
{
    use BelongsToSchool;

    public const CHANGED = 'CHANGED';

    public const CLEARED = 'CLEARED';

    public const SUBMITTED = 'SUBMITTED';

    public const REOPENED = 'REOPENED';

    /** The whole exam's marks entry closed, or opened again. */
    public const CLOSED = 'CLOSED';

    public const OPENED = 'OPENED';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<ExamComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(ExamComponent::class, 'exam_component_id');
    }

    /** What happened, in words. */
    public function description(): string
    {
        $part = $this->component?->title ?? __('Grade');

        return match ($this->action) {
            self::SUBMITTED => __('Submitted the list'),
            self::REOPENED => __('Reopened the list'),
            self::CLOSED => __('Closed marks entry for the exam'),
            self::OPENED => __('Opened marks entry for the exam again'),
            self::CLEARED => __(':part: :old cleared', ['part' => $part, 'old' => $this->old_value]),
            default => __(':part: :old → :new', ['part' => $part, 'old' => $this->old_value, 'new' => $this->new_value]),
        };
    }
}
