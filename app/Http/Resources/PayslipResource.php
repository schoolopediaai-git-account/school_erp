<?php

namespace App\Http\Resources;

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Support\Payroll\Rupees;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the signed-in staff member's own payslips, as a row of the list
 * (M16-15). PayslipDetailResource adds what the slip itself says.
 *
 * Every figure is the sheet's own snapshot - the line as the month's salary
 * sheet froze it - never worked out again from today's salary structure, so
 * the phone and the printed payslip always agree.
 *
 * Money is a two-decimal string ("24045.16"), never a number.
 *
 * @mixin PayrollLine
 */
class PayslipResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PayrollRun $run */
        $run = $this->run;

        return [
            'id' => $this->id,
            'payslip_no' => $this->payslip_no,
            'year' => $run->year,
            'month' => $run->month,
            'label' => $run->label(),
            'period' => [
                'start' => $run->period_start->toDateString(),
                'end' => $run->period_end->toDateString(),
            ],
            'status' => $run->status,
            'paid_on' => $run->paid_on?->toDateString(),
            'gross_earned' => Rupees::money($this->gross_earned),
            'total_deductions' => Rupees::money($this->total_deductions),
            'net' => Rupees::money($this->net),
            'pdf_url' => route('api.payslips.pdf', $this->id),
        ];
    }
}
