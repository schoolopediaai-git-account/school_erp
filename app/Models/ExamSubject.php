<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * One paper: an exam, a class, a subject - and when it is sat. Written only
 * through ExamService.
 *
 * What it is marked out of is its class's marks distribution (ExamComponent),
 * except where this subject has its own number for a part - `marks`,
 * {component id: marks}. 0 there is "this part is not in this subject".
 */
class ExamSubject extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'exam_on' => 'date',
            'marks' => 'array',
        ];
    }

    /** @return BelongsTo<Exam, $this> */
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /**
     * Component id => what this subject is out of in that part: its own number
     * where it has one, the class's otherwise. Empty for a graded subject.
     *
     * @param  Collection<int, ExamComponent>  $parts  the class's distribution
     * @return array<int, int>
     */
    public function marksFor(Collection $parts): array
    {
        if ($this->subject?->isGraded()) {
            return [];
        }

        $own = $this->marks ?? [];

        return $parts->mapWithKeys(fn (ExamComponent $part) => [
            $part->id => array_key_exists($part->id, $own) ? (int) $own[$part->id] : $part->marks,
        ])->all();
    }

    /** @param  Collection<int, ExamComponent>  $parts */
    public function totalFor(Collection $parts): int
    {
        return array_sum($this->marksFor($parts));
    }

    /**
     * The marks it takes to pass: the subject's percentage of this paper's
     * total, rounded up - 33% of 80 is 26.4, and 26 would not be 33%. Null when
     * the subject sets no pass mark, is graded, or the paper totals nothing.
     *
     * @param  Collection<int, ExamComponent>  $parts
     */
    public function passMarksFor(Collection $parts): ?int
    {
        $percent = $this->subject?->passMark();
        $total = $this->totalFor($parts);

        return ($percent === null || $total === 0) ? null : (int) ceil($total * $percent / 100);
    }

    /** Whether this subject has any number of its own. */
    public function hasOwnMarks(): bool
    {
        return ! empty($this->marks);
    }

    /** "09:00", or null. The column comes back as "09:00:00". */
    public function startsAt(): ?string
    {
        return $this->starts_at ? substr((string) $this->starts_at, 0, 5) : null;
    }

    public function endsAt(): ?string
    {
        return $this->ends_at ? substr((string) $this->ends_at, 0, 5) : null;
    }

    public function isDated(): bool
    {
        return $this->exam_on !== null;
    }

    /** "Wed 16 Sep · 09:00–12:00", or null for a paper with no date yet. */
    public function whenLabel(): ?string
    {
        if (! $this->exam_on) {
            return null;
        }

        return $this->exam_on->translatedFormat('D j M')
            .($this->startsAt() ? ' · '.$this->startsAt().'–'.$this->endsAt() : '');
    }
}
