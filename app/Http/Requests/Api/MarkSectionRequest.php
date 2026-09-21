<?php

namespace App\Http\Requests\Api;

use App\Support\Attendance\AttendanceStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a section's attendance, not its rules.
 *
 * That split is deliberate and is what keeps the two surfaces honest: this
 * class checks the message is well formed - a class code, a date, a status
 * that exists - and **every rule about whether the marking is allowed stays in
 * AttendanceService**, where the screen meets it too. A rule copied into a
 * FormRequest is a rule that will be enforced on one surface and not the
 * other the first time either changes.
 */
class MarkSectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'class' => ['required', 'string', 'exists:school_classes,code'],
            'section' => ['nullable', 'string', 'exists:sections,name'],
            'date' => ['required', 'date'],
            'marks' => ['present', 'array'],
            'marks.*.student_id' => ['required', 'integer', 'exists:students,id'],
            'marks.*.status' => ['required', 'string', Rule::in(AttendanceStatus::forStudents())],
            'marks.*.remark' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * The service takes student id => mark, which is how the screen sends it
     * too; a list of objects is only friendlier over the wire.
     *
     * @return array<int, array{status: string, remark: ?string}>
     */
    public function marks(): array
    {
        return collect($this->input('marks', []))
            ->mapWithKeys(fn (array $mark) => [(int) $mark['student_id'] => [
                'status' => $mark['status'],
                'remark' => $mark['remark'] ?? null,
            ]])
            ->all();
    }
}
