<?php

namespace App\Events;

use App\Models\Payroll\PayrollCompanyPayment;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Services\Payroll\PayrollCompanySplit;
use App\Support\Payroll\Rupees;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A month's salary sheet was paid (payroll design §7, M16-07).
 *
 * Plain data, dispatched after the paying transaction commits. The accounts
 * listener posts the salary voucher from it alone - it never reads a payroll
 * table to do so (ADR-008).
 *
 * `earnings` are the sheet's earned amounts summed by (the component's own
 * ledger, teaching or not); `deductions` the deducted amounts summed by
 * component, with the component's system code and own ledger. Every amount
 * is a two-decimal string.
 *
 * `heldNet` (§17 Phase 2A) is the part of `totalNet` not paid with the sheet:
 * held lines, and the rest of part payments. It stays in salary payable
 * until each line is released; the cash or bank pays `totalNet - heldNet`.
 */
class PayrollPaid implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<array{ledger_id: int|null, is_teaching: bool, amount: string}>  $earnings
     * @param  list<array{component_id: int, name: string, system_code: string|null, ledger_id: int|null, amount: string}>  $deductions
     */
    public function __construct(
        public readonly int $schoolId,
        public readonly int $runId,
        public readonly string $label,
        public readonly string $paidOn,
        public readonly int $throughLedgerId,
        public readonly string $totalNet,
        public readonly string $employerPf,
        public readonly string $employerEsi,
        public readonly array $earnings,
        public readonly array $deductions,
        public readonly string $heldNet = '0.00',
        /** the one accounts company the sheet is booked in; null = the default company */
        public readonly ?int $companyId = null,
        /**
         * Set when the sheet is split between companies (multi-company plan
         * §5.5, PayrollCompanySplit): one voucher per company, each paid from
         * that company's own cash or bank ledger.
         *
         * @var list<array{company_id: int, through_ledger_id: int, total_net: string, held_net: string, employer_pf: string, employer_esi: string, earnings: list<array{ledger_id: int|null, is_teaching: bool, amount: string}>, deductions: list<array{component_id: int, name: string, system_code: string|null, ledger_id: int|null, amount: string}>}>
         */
        public readonly array $companies = [],
    ) {}

    public static function fromRun(PayrollRun $run): self
    {
        [$companyId, $companies] = self::byCompany($run);

        $rows = PayrollLineComponent::query()
            ->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_line_components.line_id')
            ->where('payroll_lines.run_id', $run->id)
            ->groupBy('payroll_line_components.component_id', 'payroll_line_components.kind', 'payroll_lines.is_teaching')
            ->selectRaw('payroll_line_components.component_id as component_id, payroll_line_components.kind as kind, payroll_lines.is_teaching as is_teaching, MAX(payroll_line_components.name) as name, MAX(payroll_line_components.system_code) as system_code, SUM(payroll_line_components.amount) as total')
            ->get();

        $components = SalaryComponent::query()->whereIn('id', $rows->pluck('component_id')->unique()->all())->pluck('ledger_id', 'id');

        $earnings = [];
        $deductions = [];

        foreach ($rows as $row) {
            $amount = Rupees::money((string) $row->getAttribute('total'));
            if (Rupees::isZero($amount)) {
                continue;
            }

            $id = (int) $row->getAttribute('component_id');
            $ledgerId = $components[$id] ?? null;
            $ledgerId = $ledgerId !== null ? (int) $ledgerId : null;

            if ($row->getAttribute('kind') === SalaryComponent::KIND_EARNING) {
                $teaching = (bool) $row->getAttribute('is_teaching');
                $key = ($ledgerId ?? 0).':'.(int) $teaching;
                $earnings[$key] = [
                    'ledger_id' => $ledgerId,
                    'is_teaching' => $teaching,
                    'amount' => Rupees::money(Rupees::add($earnings[$key]['amount'] ?? '0', $amount)),
                ];
            } else {
                $deductions[$id] = [
                    'component_id' => $id,
                    'name' => (string) $row->getAttribute('name'),
                    'system_code' => $row->getAttribute('system_code') !== null ? (string) $row->getAttribute('system_code') : null,
                    'ledger_id' => $ledgerId,
                    'amount' => Rupees::money(Rupees::add($deductions[$id]['amount'] ?? '0', $amount)),
                ];
            }
        }

        return new self(
            schoolId: (int) $run->school_id,
            runId: (int) $run->id,
            label: $run->label(),
            paidOn: ($run->paid_on ?? now())->toDateString(),
            throughLedgerId: (int) $run->paid_through_ledger_id,
            totalNet: Rupees::money($run->total_net),
            employerPf: Rupees::money($run->total_employer_pf),
            employerEsi: Rupees::money($run->total_employer_esi),
            earnings: array_values($earnings),
            deductions: array_values($deductions),
            heldNet: Rupees::money((string) PayrollLine::query()->where('run_id', $run->id)->where('held', true)->sum('held_amount')),
            companyId: $companyId,
            companies: $companies,
        );
    }

    /**
     * The sheet's frozen company split (PayrollRunService::pay): one company
     * -> [its id, []]; several -> [null, a part per company with the ledger
     * it was paid from]. Not frozen (paid before multi-company): [null, []],
     * the default company.
     *
     * @return array{0: int|null, 1: list<array{company_id: int, through_ledger_id: int, total_net: string, held_net: string, employer_pf: string, employer_esi: string, earnings: list<array{ledger_id: int|null, is_teaching: bool, amount: string}>, deductions: list<array{component_id: int, name: string, system_code: string|null, ledger_id: int|null, amount: string}>}>}
     */
    private static function byCompany(PayrollRun $run): array
    {
        $split = app(PayrollCompanySplit::class);

        if (! $split->isFrozen($run)) {
            return [null, []];
        }

        $parts = $split->parts($run);

        if (count($parts) <= 1) {
            return [(int) array_key_first($parts), []];
        }

        $ledgers = PayrollCompanyPayment::ledgersFor(PayrollCompanyPayment::RUN, (int) $run->id);
        $out = [];

        foreach ($parts as $company => $part) {
            $out[] = [
                'company_id' => (int) $company,
                'through_ledger_id' => $ledgers[$company] ?? (int) $run->paid_through_ledger_id,
                'total_net' => $part['total_net'],
                'held_net' => $part['held_net'],
                'employer_pf' => $part['employer_pf'],
                'employer_esi' => $part['employer_esi'],
                'earnings' => $part['earnings'],
                'deductions' => $part['deductions'],
            ];
        }

        return [null, $out];
    }
}
