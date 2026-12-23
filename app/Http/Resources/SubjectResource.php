<?php

namespace App\Http\Resources;

use App\Models\Subject;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Subject */
class SubjectResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'short_name' => $this->short_name,
            'type' => $this->type,
            'category' => $this->category,
            // The school's own word for it; category is the report-card part.
            'kind' => $this->kind_code,
            'report_card_part' => ['code' => $this->category, 'label' => $this->partLabel()],
            // The school's own values for the other choices; type and
            // result_as are how they behave.
            'exam_type' => $this->exam_type_code,
            'result' => ['code' => $this->result_code, 'label' => $this->resultLabel()],
            'is_elective' => (bool) $this->is_elective,
            // MARKS, GRADE or MARKS_TO_GRADE - what a marks register or a
            // report card does with this subject.
            'result_as' => $this->result_as,
            // Whether the exam's pass marks apply to it. The pass marks
            // themselves are a number set with each exam's marks
            // distribution - on each paper of the date sheet, as `marks.pass`.
            'decides_pass' => $this->decidesPass(),
        ];
    }
}
