<?php

namespace App\Http\Requests\Api;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /students/{student}/attendance?month=2026-09 on the app. Who may read
 * the child is ReadsOneStudent's answer; this only shapes the month.
 */
class StudentMonthRequest extends FormRequest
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
