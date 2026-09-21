<?php

namespace App\Http\Requests\Api;

use App\Support\Attendance\AttendanceStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The shape of a staff register. The rules live in AttendanceService. */
class MarkStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date'],
            'marks' => ['present', 'array'],
            'marks.*.staff_id' => ['required', 'integer', 'exists:staff,id'],
            'marks.*.status' => ['required', 'string', Rule::in(AttendanceStatus::forStaff())],
            'marks.*.check_in' => ['nullable', 'date_format:H:i'],
            'marks.*.check_out' => ['nullable', 'date_format:H:i'],
            'marks.*.remark' => ['nullable', 'string', 'max:120'],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function marks(): array
    {
        return collect($this->input('marks', []))
            ->mapWithKeys(fn (array $mark) => [(int) $mark['staff_id'] => [
                'status' => $mark['status'],
                'check_in' => $mark['check_in'] ?? null,
                'check_out' => $mark['check_out'] ?? null,
                'remark' => $mark['remark'] ?? null,
            ]])
            ->all();
    }
}
