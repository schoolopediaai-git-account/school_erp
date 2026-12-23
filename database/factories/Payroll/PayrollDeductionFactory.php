<?php

namespace Database\Factories\Payroll;

use App\Models\Payroll\PayrollDeduction;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A proposed salary cut, pending by default.
 *
 *     PayrollDeduction::factory()->for($staff)->decided('deduct')->create(['date' => '2026-10-07']);
 *
 * @extends Factory<PayrollDeduction>
 */
class PayrollDeductionFactory extends Factory
{
    protected $model = PayrollDeduction::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'date' => '2026-10-07',
            'reason' => PayrollDeduction::REASON_ABSENT,
            'days' => '1.0',
            'status' => PayrollDeduction::STATUS_PENDING,
        ];
    }

    public function halfDay(): static
    {
        return $this->state(['reason' => PayrollDeduction::REASON_HALF_DAY, 'days' => '0.5']);
    }

    public function decided(string $status, ?string $note = null): static
    {
        return $this->state(['status' => $status, 'decision_note' => $note, 'decided_at' => now()]);
    }
}
