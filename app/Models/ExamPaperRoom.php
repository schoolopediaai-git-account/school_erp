<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The room one section sits one paper in, as printed on its admit cards,
 * and - since admit cards are saved class and section wise (owner,
 * 2026-12-21) - the section's own date, start and end time (own_slot on).
 * A stream row (XI / XII) is that stream's own; a null stream is the whole
 * section. Null section: a class that runs no sections. Written only
 * through AdmitCardService.
 */
class ExamPaperRoom extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['own_slot' => 'boolean', 'exam_on' => 'date'];
    }

    /** "HH:MM", or null. */
    public function startsAt(): ?string
    {
        return $this->starts_at ? substr((string) $this->starts_at, 0, 5) : null;
    }

    /** "HH:MM", or null. */
    public function endsAt(): ?string
    {
        return $this->ends_at ? substr((string) $this->ends_at, 0, 5) : null;
    }

    /** @return BelongsTo<ExamSubject, $this> */
    public function paper(): BelongsTo
    {
        return $this->belongsTo(ExamSubject::class, 'exam_subject_id');
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }
}
