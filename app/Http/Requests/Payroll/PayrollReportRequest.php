<?php

namespace App\Http\Requests\Payroll;

use App\Models\Staff;
use App\Support\Context\SchoolContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The filters of a payroll report (payroll design §10) - one rule set for
 * the reports screen and its Excel download, so the two cannot drift.
 *
 *   month  "2026-10"   the salary register and the bank transfer list
 *   fy     2026        the staff-wise annual (April 2026 to March 2027)
 *   staff  an id       the annual for one member of staff; blank is everyone
 *
 * `staff` must be a member of staff of this school: the query runs through
 * Staff's own school scope (BelongsToSchool).
 */
class PayrollReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('payroll.reports') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor((string) $this->route('report'));
    }

    /** @return array<string, mixed> */
    public static function rulesFor(string $report): array
    {
        if ($report === 'annual') {
            return [
                'fy' => ['required', 'integer', 'between:2000,2100'],
                'staff' => ['nullable', 'integer', Rule::exists(Staff::class, 'id')->where(fn ($q) => $q->where('school_id', app(SchoolContext::class)->schoolId()))],
            ];
        }

        return [
            'month' => ['required', 'date_format:Y-m'],
        ];
    }
}
