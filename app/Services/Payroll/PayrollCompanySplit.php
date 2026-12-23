<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineCompanyShare;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Support\Context\AccountsContext;
use App\Support\Payroll\Rupees;

/**
 * A salary sheet cut by accounts company (multi-company plan §5.5).
 *
 * Each line is cut by its person's split (StaffCompanyService::split - two
 * decimals per company, the last company takes the rest):
 *
 *   every earning and deduction component, employer PF and employer ESI
 *   - except the ADVANCE deduction, which goes whole to the person's primary
 *     company: the advance was given there (StaffAdvanceService), so it is
 *     recovered there.
 *
 * A company's net for the line is its earnings less its deductions, so each
 * company's voucher balances by construction and the companies' nets add
 * up to the line's. What is held is cut the same way, never more than a
 * company's net for the line (the overflow moves to the next company).
 *
 * pay() freezes the split per line (payroll_line_company_shares); a sheet
 * paid before multi-company has no rows and is wholly the default company's.
 */
class PayrollCompanySplit
{
    public function __construct(
        private readonly StaffCompanyService $staffCompanies,
        private readonly AccountsContext $companies,
    ) {}

    /**
     * The split frozen on a paid sheet, line id => (company id => percent);
     * a sheet with no snapshot: every line 100% in the default company.
     *
     * @return array<int, array<int, string>>
     */
    public function frozenShares(PayrollRun $run): array
    {
        $order = $this->staffCompanies->companyOrder();
        $rows = PayrollLineCompanyShare::query()->where('run_id', $run->id)->get()->groupBy('line_id');
        $default = $this->companies->defaultCompanyId();
        $out = [];

        foreach (PayrollLine::query()->where('run_id', $run->id)->pluck('id') as $lineId) {
            $shares = [];
            foreach ($rows[$lineId] ?? [] as $row) {
                $shares[(int) $row->company_id] = Rupees::money($row->percent);
            }
            if ($shares === []) {
                $shares = [$default => '100.00'];
            }
            uksort($shares, fn (int $a, int $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: $a <=> $b);
            $out[(int) $lineId] = $shares;
        }

        return $out;
    }

    /**
     * Today's split of each line, from the people's settings - for a sheet
     * not paid yet.
     *
     * @return array<int, array<int, string>>
     */
    public function liveShares(PayrollRun $run): array
    {
        $lines = PayrollLine::query()->where('run_id', $run->id)->pluck('staff_id', 'id');
        $byStaff = $this->staffCompanies->sharesFor(array_values(array_unique(array_map('intval', $lines->all()))));
        $out = [];

        foreach ($lines as $lineId => $staffId) {
            $out[(int) $lineId] = $byStaff[(int) $staffId];
        }

        return $out;
    }

    /** Whether the sheet has a frozen split (it was paid with multi-company). */
    public function isFrozen(PayrollRun $run): bool
    {
        return PayrollLineCompanyShare::query()->where('run_id', $run->id)->exists();
    }

    /** Freeze today's split on the sheet - once; pay() calls it inside its transaction. */
    public function freeze(PayrollRun $run): void
    {
        if ($this->isFrozen($run)) {
            return;
        }

        foreach ($this->liveShares($run) as $lineId => $shares) {
            foreach ($shares as $company => $percent) {
                PayrollLineCompanyShare::query()->create([
                    'run_id' => $run->id,
                    'line_id' => $lineId,
                    'company_id' => $company,
                    'percent' => $percent,
                ]);
            }
        }
    }

    /**
     * The sheet cut by company: frozen when paid, else today's split.
     *
     * @param  array<int, array<int, string>>|null  $shares  line id => (company => percent)
     * @return array<int, array{
     *     company_id: int,
     *     earnings: list<array{ledger_id: int|null, is_teaching: bool, amount: string}>,
     *     deductions: list<array{component_id: int, name: string, system_code: string|null, ledger_id: int|null, amount: string}>,
     *     employer_pf: string, employer_esi: string, total_net: string, held_net: string,
     *     lines: array<int, array{net: string, held: string}>,
     *     statutory: array<string, string>
     * }> company id => its part, in company order
     */
    public function parts(PayrollRun $run, ?array $shares = null): array
    {
        $shares ??= $this->isFrozen($run) ? $this->frozenShares($run) : $this->liveShares($run);
        $order = $this->staffCompanies->companyOrder();

        $lines = PayrollLine::query()->where('run_id', $run->id)->orderBy('id')->get();
        $components = PayrollLineComponent::query()->whereIn('line_id', $lines->pluck('id')->all())->orderBy('id')->get()->groupBy('line_id');
        $ledgers = SalaryComponent::query()
            ->whereIn('id', $components->flatten()->pluck('component_id')->unique()->all())
            ->pluck('ledger_id', 'id');

        $parts = [];
        $part = function (int $company) use (&$parts): void {
            $parts[$company] ??= [
                'company_id' => $company,
                'earnings' => [],
                'deductions' => [],
                'employer_pf' => '0.00',
                'employer_esi' => '0.00',
                'total_net' => '0.00',
                'held_net' => '0.00',
                'lines' => [],
                'statutory' => [],
            ];
        };

        $problems = [];

        foreach ($lines as $line) {
            $s = $shares[(int) $line->id] ?? [$this->companies->defaultCompanyId() => '100.00'];
            $primary = StaffCompanyService::primaryOf($s);
            $earned = array_fill_keys(array_keys($s), '0.00');
            $deducted = $earned;

            foreach (array_keys($s) as $company) {
                $part($company);
            }

            foreach ($components[$line->id] ?? [] as $c) {
                $amount = Rupees::money($c->amount);
                if (Rupees::isZero($amount)) {
                    continue;
                }

                $cid = (int) $c->component_id;
                $ledgerId = $ledgers[$cid] ?? null;
                $ledgerId = $ledgerId !== null ? (int) $ledgerId : null;
                $isEarning = $c->kind === SalaryComponent::KIND_EARNING;

                $cut = ! $isEarning && $c->system_code === SalaryComponent::ADVANCE
                    ? [$primary => $amount]
                    : StaffCompanyService::split($amount, $s);

                foreach ($cut as $company => $piece) {
                    if (Rupees::isZero($piece)) {
                        continue;
                    }

                    if ($isEarning) {
                        $key = ($ledgerId ?? 0).':'.(int) $line->is_teaching;
                        $parts[$company]['earnings'][$key] = [
                            'ledger_id' => $ledgerId,
                            'is_teaching' => (bool) $line->is_teaching,
                            'amount' => Rupees::money(Rupees::add($parts[$company]['earnings'][$key]['amount'] ?? '0', $piece)),
                        ];
                        $earned[$company] = Rupees::money(Rupees::add($earned[$company], $piece));
                    } else {
                        $parts[$company]['deductions'][$cid] = [
                            'component_id' => $cid,
                            'name' => (string) $c->name,
                            'system_code' => $c->system_code !== null ? (string) $c->system_code : null,
                            'ledger_id' => $ledgerId,
                            'amount' => Rupees::money(Rupees::add($parts[$company]['deductions'][$cid]['amount'] ?? '0', $piece)),
                        ];
                        $deducted[$company] = Rupees::money(Rupees::add($deducted[$company], $piece));

                        if ($c->system_code !== null) {
                            $code = (string) $c->system_code;
                            $parts[$company]['statutory'][$code] = Rupees::money(Rupees::add($parts[$company]['statutory'][$code] ?? '0', $piece));
                        }
                    }
                }
            }

            foreach (['employer_pf' => 'PF', 'employer_esi' => 'ESI'] as $column => $code) {
                foreach (StaffCompanyService::split(Rupees::money($line->{$column} ?? '0'), $s) as $company => $piece) {
                    $parts[$company][$column] = Rupees::money(Rupees::add($parts[$company][$column], $piece));
                    if (! Rupees::isZero($piece)) {
                        $parts[$company]['statutory'][$code.'_employer'] = Rupees::money(Rupees::add($parts[$company]['statutory'][$code.'_employer'] ?? '0', $piece));
                    }
                }
            }

            $net = [];
            foreach (array_keys($s) as $company) {
                $net[$company] = Rupees::money(Rupees::sub($earned[$company], $deducted[$company]));
                if (Rupees::cmp($net[$company], '0') < 0) {
                    $problems[] = __(':name: the salary booked in :company (:net) is less than what is cut there. Lower the advance instalment or change the split.', [
                        'name' => $line->staff_name,
                        'company' => $this->staffCompanies->companyName($company),
                        'net' => $net[$company],
                    ]);
                }
            }

            $held = $this->held($line, $s, $net);

            foreach (array_keys($s) as $company) {
                $parts[$company]['total_net'] = Rupees::money(Rupees::add($parts[$company]['total_net'], $net[$company]));
                $parts[$company]['held_net'] = Rupees::money(Rupees::add($parts[$company]['held_net'], $held[$company]));
                $parts[$company]['lines'][(int) $line->id] = ['net' => $net[$company], 'held' => $held[$company]];
            }
        }

        if ($problems !== []) {
            throw new DomainRefusal(implode(' ', array_slice($problems, 0, 3)));
        }

        foreach ($parts as $company => $p) {
            $parts[$company]['earnings'] = array_values($p['earnings']);
            $parts[$company]['deductions'] = array_values($p['deductions']);
        }

        uksort($parts, fn (int $a, int $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: $a <=> $b);

        return $parts;
    }

    /**
     * The companies the sheet's money is in, in company order.
     *
     * @param  array<int, array<string, mixed>>  $parts
     * @return list<int>
     */
    public static function companiesOf(array $parts): array
    {
        return array_map('intval', array_keys($parts));
    }

    /**
     * What is held of one line, per company: cut like everything else, never
     * more than that company's net for the line.
     *
     * @param  array<int, string>  $shares
     * @param  array<int, string>  $net
     * @return array<int, string>
     */
    private function held(PayrollLine $line, array $shares, array $net): array
    {
        $none = array_fill_keys(array_keys($shares), '0.00');

        if (! $line->held) {
            return $none;
        }

        $total = Rupees::money($line->held_amount ?? Rupees::sub($line->net, $line->pay_now ?? '0'));
        if (Rupees::cmp($total, '0') <= 0) {
            return $none;
        }

        $target = StaffCompanyService::split($total, $shares);
        $over = '0.00';

        foreach ($target as $company => $amount) {
            $cap = Rupees::max($net[$company], '0');
            if (Rupees::cmp($amount, $cap) > 0) {
                $over = Rupees::money(Rupees::add($over, Rupees::sub($amount, $cap)));
                $target[$company] = Rupees::money($cap);
            }
        }

        // What did not fit goes to the companies with room, in order.
        foreach ($target as $company => $amount) {
            if (Rupees::cmp($over, '0') <= 0) {
                break;
            }
            $room = Rupees::sub(Rupees::max($net[$company], '0'), $amount);
            if (Rupees::cmp($room, '0') > 0) {
                $take = Rupees::min($room, $over);
                $target[$company] = Rupees::money(Rupees::add($amount, $take));
                $over = Rupees::money(Rupees::sub($over, $take));
            }
        }

        return $target;
    }
}
