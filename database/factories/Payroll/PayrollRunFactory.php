<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * A month's salary sheet, a draft for October 2026 by default.
 *
 *     PayrollRun::factory()->month(2026, 9)->create();
 *
 * @extends Factory<PayrollRun>
 */
class PayrollRunFactory extends Factory
{
    protected $model = PayrollRun::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'year' => 2026,
            'month' => 10,
            'period_start' => '2026-10-01',
            'period_end' => '2026-10-31',
            'status' => PayrollRun::STATUS_DRAFT,
        ];
    }

    public function month(int $year, int $month): static
    {
        $start = Carbon::create($year, $month, 1);

        return $this->state([
            'year' => $year,
            'month' => $month,
            'period_start' => $start->toDateString(),
            'period_end' => $start->copy()->endOfMonth()->toDateString(),
        ]);
    }
}
