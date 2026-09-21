<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One student on a rollover list: where they were, where they go, and why. */
class SessionRolloverStudent extends Model
{
    use BelongsToSchool;

    /** Up to the next class. */
    public const PROMOTE = 'PROMOTE';

    /** The same class again. */
    public const DETAIN = 'DETAIN';

    /** The last class of the school: they leave. */
    public const PASSED_OUT = 'PASSED_OUT';

    /** Left out of this rollover altogether. */
    public const SKIP = 'SKIP';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['overridden' => 'boolean', 'percent' => 'decimal:2', 'done_at' => 'datetime'];
    }

    /** @return BelongsTo<SessionRollover, $this> */
    public function sessionRollover(): BelongsTo
    {
        return $this->belongsTo(SessionRollover::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function fromClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'from_class_id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function toClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'to_class_id');
    }

    /** @return BelongsTo<Section, $this> */
    public function fromSection(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'from_section_id');
    }

    /** @return BelongsTo<Section, $this> */
    public function toSection(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'to_section_id');
    }

    /** @return array<string, string> */
    public static function decisionLabels(): array
    {
        return [
            self::PROMOTE => __('Promoted'),
            self::DETAIN => __('Stays in the same class'),
            self::PASSED_OUT => __('Passed out'),
            self::SKIP => __('Left out'),
        ];
    }

    public function decisionLabel(): string
    {
        return self::decisionLabels()[$this->decision] ?? $this->decision;
    }

    public function isDone(): bool
    {
        return $this->done_at !== null;
    }
}
