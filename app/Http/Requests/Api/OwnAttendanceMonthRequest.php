<?php

namespace App\Http\Requests\Api;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /attendance/own?month=2026-12: the staff member's own month. Whose it
 * is comes from the token (StaffSelfScope); this only shapes the month.
 */
class OwnAttendanceMonthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m'],
        ];
    }

    /** The first of the month asked for; this month when none is sent. */
    public function month(): CarbonImmutable
    {
        $month = $this->query('month');

        return is_string($month) && $month !== ''
            ? (CarbonImmutable::createFromFormat('!Y-m', $month) ?: CarbonImmutable::today())->startOfMonth()
            : CarbonImmutable::today()->startOfMonth();
    }
}
