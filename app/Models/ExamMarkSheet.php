<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One subject list - a section's students in one subject of one exam - and
 * whether it has been handed in. Written only through MarkEntryService.
 */
class ExamMarkSheet extends Model
{
    use BelongsToSchool;

    public const DRAFT = 'DRAFT';

    public const SUBMITTED = 'SUBMITTED';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function isSubmitted(): bool
    {
        return $this->status === self::SUBMITTED;
    }
}
