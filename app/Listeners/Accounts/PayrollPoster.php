<?php

namespace App\Listeners\Accounts;

use App\Events\PayrollPaid;
use App\Events\PayrollReversed;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Voucher;
use App\Models\Payroll\SalaryComponent;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Services\Payroll\PayrollRunService;
use App\Support\Accounts\CompanyLedgerMap;
use App\Support\Context\AccountsContext;
use App\Support\Payroll\Rupees;
use Throwable;

/**
 * Turns a paid salary sheet into payment vouchers (payroll design §7,
 * M16-07; multi-company plan §5.5).
 *
 *   paid     -> PV on the day it was paid
 *                 Dr salary_teaching / salary_non_teaching  the earned gross,
 *                    split by teaching or not; an earning with a ledger of
 *                    its own goes to that ledger
 *                 Dr employer_pf, employer_esi             the school's share
 *                 Cr the cash or bank ledger it was paid from (total net
 *                    less what is held)
 *                 Cr salary_payable  the held net, until it is released
 *                 Cr pf_payable   employee + employer PF
 *                 Cr esi_payable  employee + employer ESI
 *                 Cr pt_payable, tds_payable, staff_advance by system code
 *                 Cr any other deduction to its own ledger, else salary_payable
 *   reversed -> PostingService::cancel() of every voucher the payment
 *               posted (each in its own company), and of each held salary's
 *               later payment (PayrollRunService::release)
 *
 * Companies: a sheet booked in one company posts one voucher there, keyed
 * `payroll_run:<id>:paid` (as every sheet before multi-company). A sheet
 * split between companies (PayrollPaid::$companies, cut by
 * PayrollCompanySplit) posts one voucher per company, keyed
 * `payroll_run:<id>:co<company>:paid`, each from that company's own cash or
 * bank ledger. A ledger picked on a salary component in another company is
 * found in the posting company by CompanyLedgerMap.
 *
 * Debits = gross + employer shares; credits = net + deductions + employer
 * shares; net = gross - deductions per company, so each voucher balances by
 * construction (and PostingService refuses it if it ever does not).
 *
 * Reads only the event (ADR-008). Every voucher carries its source key, so a
 * replay writes nothing twice; a reversal is idempotent through cancel().
 */
class PayrollPoster
{
    /** Deductions whose payable is fixed by what they are, not by a ledger the school picked. */
    private const BY_CODE = [
        SalaryComponent::PF => 'pf_payable',
        SalaryComponent::ESI => 'esi_payable',
        SalaryComponent::PT => 'pt_payable',
        SalaryComponent::TDS => 'tds_payable',
        SalaryComponent::ADVANCE => 'staff_advance',
    ];

    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly AccountsContext $companies,
        private readonly CompanyLedgerMap $map,
    ) {}

    public static function paidKey(int $runId): string
    {
        return "payroll_run:{$runId}:paid";
    }

    /** The key of one company's voucher of a sheet split between companies. */
    public static function companyPaidKey(int $runId, int $companyId): string
    {
        return "payroll_run:{$runId}:co{$companyId}:paid";
    }

    /**
     * Post the sheet: one voucher in its company, or one per company when it
     * is split. Returns the first voucher. When one company's voucher is
     * refused (a locked month there), the others are still posted and the
     * refusal is thrown at the end - payroll:post-accounts posts the rest.
     */
    public function paid(PayrollPaid $event): Voucher
    {
        if ($event->companies === []) {
            $company = $event->companyId ?? $this->companies->defaultCompanyId();

            return $this->companies->forCompany($company, fn () => $this->postPart($event, [
                'company_id' => $company,
                'through_ledger_id' => $event->throughLedgerId,
                'total_net' => $event->totalNet,
                'held_net' => $event->heldNet,
                'employer_pf' => $event->employerPf,
                'employer_esi' => $event->employerEsi,
                'earnings' => $event->earnings,
                'deductions' => $event->deductions,
            ], self::paidKey($event->runId)));
        }

        $first = null;
        $failure = null;

        foreach ($event->companies as $part) {
            try {
                $voucher = $this->companies->forCompany($part['company_id'], fn () => $this->postPart($event, $part, self::companyPaidKey($event->runId, $part['company_id'])));
                $first ??= $voucher;
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        /** @var Voucher $first */
        return $first;
    }

    /**
     * The voucher(s) already posted for this payment: the first one when
     * every company's is there, else null.
     */
    public function alreadyPosted(PayrollPaid $event): ?Voucher
    {
        if ($event->companies === []) {
            return $this->posting->bySourceKeyInAnyCompany(self::paidKey($event->runId));
        }

        $first = null;
        foreach ($event->companies as $part) {
            $voucher = $this->posting->bySourceKeyInAnyCompany(self::companyPaidKey($event->runId, $part['company_id']));
            if ($voucher === null) {
                return null;
            }
            $first ??= $voucher;
        }

        return $first;
    }

    /**
     * @param  array{company_id: int, through_ledger_id: int, total_net: string, held_net: string, employer_pf: string, employer_esi: string, earnings: list<array{ledger_id: int|null, is_teaching: bool, amount: string}>, deductions: list<array{component_id: int, name: string, system_code: string|null, ledger_id: int|null, amount: string}>}  $part
     */
    private function postPart(PayrollPaid $event, array $part, string $sourceKey): Voucher
    {
        $school = $event->schoolId;
        $company = $part['company_id'];
        /** @var array<string, array{ledger_id: int, side: string, amount: string, narration: string}> $rows */
        $rows = [];

        $add = function (int $ledgerId, string $side, string $amount, string $narration) use (&$rows): void {
            if (Rupees::cmp($amount, '0') <= 0) {
                return;
            }
            $key = $side.':'.$ledgerId;
            $rows[$key] = [
                'ledger_id' => $ledgerId,
                'side' => $side,
                'amount' => Rupees::money(Rupees::add($rows[$key]['amount'] ?? '0', $amount)),
                'narration' => $rows[$key]['narration'] ?? $narration,
            ];
        };

        $own = fn (?int $ledgerId): ?int => $ledgerId !== null ? $this->map->inCompany($ledgerId, $company) : null;

        foreach ($part['earnings'] as $e) {
            $ledgerId = $own($e['ledger_id'] ?? null) ?? $this->chart->ledgerId($e['is_teaching'] ? 'salary_teaching' : 'salary_non_teaching', $school);
            $add($ledgerId, 'debit', $e['amount'], $e['is_teaching'] ? 'Salary - teaching staff' : 'Salary - non-teaching staff');
        }

        $add($this->chart->ledgerId('employer_pf', $school), 'debit', $part['employer_pf'], 'Employer PF');
        $add($this->chart->ledgerId('employer_esi', $school), 'debit', $part['employer_esi'], 'Employer ESI');

        $add($part['through_ledger_id'], 'credit', Rupees::sub($part['total_net'], $part['held_net']), __('Net salary paid'));
        $add($this->chart->ledgerId('salary_payable', $school), 'credit', $part['held_net'], __('Salary held'));

        foreach ($part['deductions'] as $d) {
            $key = self::BY_CODE[$d['system_code'] ?? ''] ?? null;
            $ledgerId = $key !== null
                ? $this->chart->ledgerId($key, $school)
                : ($own($d['ledger_id'] ?? null) ?? $this->chart->ledgerId('salary_payable', $school));
            $add($ledgerId, 'credit', $d['amount'], $d['name']);
        }

        $add($this->chart->ledgerId('pf_payable', $school), 'credit', $part['employer_pf'], 'Employer PF');
        $add($this->chart->ledgerId('esi_payable', $school), 'credit', $part['employer_esi'], 'Employer ESI');

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = ['ledger_id' => $row['ledger_id'], $row['side'] => $row['amount'], 'narration' => mb_substr($row['narration'], 0, 200)];
        }

        // Debits first, as a voucher reads.
        usort($lines, fn (array $a, array $b) => isset($b['debit']) <=> isset($a['debit']));

        return $this->posting->post([
            'type' => Voucher::PAYMENT,
            'voucher_date' => $event->paidOn,
            'narration' => mb_substr("Salary for {$event->label}", 0, 500),
            'source_key' => $sourceKey,
            'source_type' => 'payroll_run',
            'source_id' => $event->runId,
        ], $lines);
    }

    /**
     * The first reversal, or null when the payment never reached accounts
     * (nothing to undo). Each voucher is cancelled in the company it was
     * posted in: the sheet's (one company or one per company) and every held
     * salary paid later.
     */
    public function reversal(PayrollReversed $event): ?Voucher
    {
        $reason = mb_substr("Salary sheet {$event->label} reversed: {$event->reason}", 0, 200);
        $companyIds = $this->schoolCompanyIds();

        foreach ($event->releasedLineIds as $lineId) {
            $keys = [PayrollRunService::releasedKey($lineId)];
            foreach ($companyIds as $company) {
                $keys[] = PayrollRunService::companyReleasedKey($lineId, $company);
            }

            foreach ($keys as $key) {
                $released = $this->posting->bySourceKeyInAnyCompany($key);
                if ($released !== null) {
                    $this->posting->cancel($released, $reason);
                }
            }
        }

        $keys = [self::paidKey($event->runId)];
        foreach ($companyIds as $company) {
            $keys[] = self::companyPaidKey($event->runId, $company);
        }

        $first = null;
        foreach ($keys as $key) {
            $voucher = $this->posting->bySourceKeyInAnyCompany($key);
            if ($voucher !== null) {
                $reversal = $this->posting->cancel($voucher, $reason);
                $first ??= $reversal;
            }
        }

        return $first;
    }

    /** @return list<int> every company of the school, removed ones too - a voucher may be in any */
    private function schoolCompanyIds(): array
    {
        return AccountCompany::withTrashed()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
