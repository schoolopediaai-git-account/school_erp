<?php

namespace App\Http\Resources;

use App\Models\ExamComponent;
use App\Models\ExamSubject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a date sheet: the subject, when it is sat, and - for a marked
 * subject - what its result is made of and what it takes to pass.
 *
 * `marks` is null for a graded subject rather than a block of zeros, so a
 * client never prints "0 / 0" for Art. A part this subject does not have is
 * left out, not listed at 0.
 *
 * The class's parts arrive as the `parts` relation, set by
 * ExamService::dateSheet().
 *
 * @mixin ExamSubject
 */
class ExamPaperResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $subject = $this->subject;
        $parts = $this->relationLoaded('parts') ? $this->getRelation('parts') : collect();
        $values = $this->marksFor($parts);

        return [
            'subject' => [
                'id' => $this->subject_id,
                'code' => $subject?->code,
                'name' => $subject?->name,
                // MARKS, GRADE, MARKS_TO_GRADE or MARKS_OR_GRADE.
                'result_as' => $subject?->result_as,
                // Each student gets marks, or a grade picked instead.
                'either' => (bool) $subject?->takesEitherMarksOrGrade(),
            ],
            'on' => $this->exam_on?->toDateString(),
            'starts_at' => $this->startsAt(),
            'ends_at' => $this->endsAt(),
            'marks' => $subject?->entersMarks() ? [
                'parts' => $parts
                    ->filter(fn (ExamComponent $part) => ($values[$part->id] ?? 0) > 0)
                    ->map(fn (ExamComponent $part) => [
                        'title' => $part->title,
                        // WRITTEN, PRACTICAL, INTERNAL or CARRIED.
                        'source' => $part->source,
                        'max' => $values[$part->id],
                    ])
                    ->values(),
                'total' => array_sum($values),
                // Worked out from the subject's percentage; null for no pass mark.
                'pass' => $this->passMarksFor($parts),
            ] : null,
        ];
    }
}
