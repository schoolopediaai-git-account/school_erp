<?php

namespace App\Http\Resources;

use App\Models\Payroll\PayrollLine;
use App\Services\Payroll\PayslipService;
use App\Support\Payroll\Rupees;
use Illuminate\Http\Request;

/**
 * One of the signed-in staff member's own payslips, in full (M16-15): what
 * the printed payslip says, from PayslipService::slip() - the same names,
 * days and amounts, the same masked bank account (last four digits only).
 *
 * The slip groups its amounts for print ("24,045.16"); here they go back to
 * the API's plain two-decimal strings ("24045.16"), the same figure.
 *
 * @mixin PayrollLine
 */
class PayslipDetailResource extends PayslipResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $slip = app(PayslipService::class)->slip($this->resource, $this->run);

        return [
            ...parent::toArray($request),
            'staff' => $slip['staff'],
            'days' => $slip['days'],
            'earnings' => array_map(fn (array $row) => [
                'name' => $row['name'],
                'full' => self::plain($row['full']),
                'amount' => self::plain($row['amount']),
            ], $slip['earnings']),
            'deductions' => array_map(fn (array $row) => [
                'name' => $row['name'],
                'amount' => self::plain($row['amount']),
            ], $slip['deductions']),
            'gross_full' => Rupees::money($this->gross_full),
            'net_in_words' => $slip['net_words'],
            'employer_pf' => Rupees::money($this->employer_pf),
            'employer_esi' => Rupees::money($this->employer_esi),
        ];
    }

    /** "24,045.16" -> "24045.16". */
    private static function plain(string $grouped): string
    {
        return Rupees::money(str_replace(',', '', $grouped));
    }
}
