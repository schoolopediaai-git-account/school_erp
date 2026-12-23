<?php

namespace App\Services\Payroll;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Payroll\PayrollCompanyPayment;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\StatutoryPayment;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\PostingService;
use App\Support\Context\AccountsContext;
use App\Support\Fees\Money;
use App\Support\Payroll\Rupees;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Paying PF, ESI, PT and TDS to the government (M16-12, payroll design §7,
 * §17 Phase 2B).
 *
 * What is due for a salary month is what that month's **paid** sheet put
 * into the payable ledgers when PayrollPoster posted it:
 *
 *   PF   employee PF (the PF component on every line) + employer PF (line)
 *   ESI  employee ESI (the ESI component)             + employer ESI (line)
 *   PT   the PT component
 *   TDS  the TDS component
 *
 * read from the sheet's snapshots by system code - never recomputed. A sheet
 * that is only approved owes nothing yet; a reversed one drops out (its
 * voucher was cancelled, so the payable went back down). Remitted is the
 * posted (not reversed) deposits for that kind and month; balance = due -
 * remitted, and may go below zero when a sheet was reversed after its PF was
 * deposited - shown, never hidden.
 *
 * pay() posts Dr <kind>_payable / Cr the cash or bank ledger through
 * PostingService inside the same transaction, so a deposit that cannot reach
 * the books (closed year, locked month) is not recorded either. reverse()
 * cancels that voucher (PostingService::cancel, as fee receipts are) and
 * marks the row reversed; nothing is ever edited or deleted (ADR-009).
 */
class StatutoryService
{
    public function __construct(
        private readonly PostingService $posting,
        private readonly ChartOfAccountsService $chart,
        private readonly PayrollCompanySplit $split,
        private readonly StaffCompanyService $staffCompanies,
        private readonly AccountsContext $companies,
    ) {}

    public static function sourceKey(int $paymentId): string
    {
        return "statutory:{$paymentId}:paid";
    }

    /** The key of one company's voucher of a deposit split between companies. */
    public static function companySourceKey(int $paymentId, int $companyId): string
    {
        return "statutory:{$paymentId}:co{$companyId}:paid";
    }

    /**
     * Multi-company (plan §5.5): what each company of a split month owes of
     * one kind - its cut of the sheet (PayrollCompanySplit), less what was
     * deposited from that company. Empty when the month's sheet is in one
     * company.
     *
     * @return array<int, array{company_id: int, name: string, due: string, paid: string, balance: string}>
     */
    public function companyDues(string $kind, int $year, int $month): array
    {
        $run = $this->paidRun($year, $month);
        if ($run === null || ! $this->split->isFrozen($run)) {
            return [];
        }

        $parts = $this->split->parts($run);
        if (count($parts) <= 1) {
            return [];
        }

        $paid = [];
        $posted = StatutoryPayment::query()->posted()->where('kind', $kind)->where('year', $year)->where('month', $month)->get();
        foreach ($posted as $payment) {
            $rows = PayrollCompanyPayment::query()->where('source_type', PayrollCompanyPayment::STATUTORY)->where('source_id', $payment->id)->get();

            if ($rows->isEmpty()) {
                // A deposit in one company: the company of the ledger it came from.
                // scope-exempt: the ledger may be in any company of the school.
                $company = (int) (Ledger::withTrashed()->withoutGlobalScope('company')->whereKey($payment->through_ledger_id)->value('company_id') ?? $this->companies->defaultCompanyId());
                $paid[$company] = Rupees::add($paid[$company] ?? '0', $payment->amount);

                continue;
            }

            foreach ($rows as $row) {
                $paid[(int) $row->company_id] = Rupees::add($paid[(int) $row->company_id] ?? '0', $row->amount);
            }
        }

        $out = [];
        foreach ($parts as $company => $part) {
            $due = Rupees::add($part['statutory'][$kind] ?? '0', $part['statutory'][$kind.'_employer'] ?? '0');
            $out[$company] = [
                'company_id' => (int) $company,
                'name' => $this->staffCompanies->companyName((int) $company),
                'due' => Rupees::money($due),
                'paid' => Rupees::money($paid[$company] ?? '0'),
                'balance' => Rupees::money(Rupees::sub($due, $paid[$company] ?? '0')),
            ];
        }

        return $out;
    }

    /**
     * The companies a deposit of this kind and month is paid from, for the
     * deposit drawer: one row (the sheet's only company, else the default)
     * or one per company of a split month with what it still owes.
     *
     * @return list<array{company_id: int, name: string, balance: string|null}>
     */
    public function depositCompanies(string $kind, int $year, int $month): array
    {
        $dues = $this->companyDues($kind, $year, $month);
        $weights = $this->weights($dues);

        if (count($weights) > 1) {
            return array_values(array_map(fn (int $c) => ['company_id' => $c, 'name' => $dues[$c]['name'], 'balance' => $dues[$c]['balance']], array_keys($weights)));
        }

        $company = (int) array_key_first($this->depositSplit($kind, $year, $month, '0'));

        return [['company_id' => $company, 'name' => $this->staffCompanies->companyName($company), 'balance' => null]];
    }

    /**
     * How a deposit is cut between companies: in proportion to what each
     * still owes (or, when nothing is owed anywhere, to what each was due);
     * the last company takes the rounding. A company with nothing to take is
     * left out, so it is not asked for a bank. One company - the only one
     * owing, else the sheet's only company, else the default - when the
     * month is not split.
     *
     * @return array<int, string> company id => amount
     */
    public function depositSplit(string $kind, int $year, int $month, string $amount): array
    {
        $weights = $this->weights($this->companyDues($kind, $year, $month));

        if (count($weights) > 1) {
            return StaffCompanyService::splitByWeights($amount, $weights);
        }

        if (count($weights) === 1) {
            return [(int) array_key_first($weights) => Rupees::money($amount)];
        }

        $run = $this->paidRun($year, $month);
        $company = $run !== null && $this->split->isFrozen($run)
            ? (int) array_key_first($this->split->parts($run))
            : $this->companies->defaultCompanyId();

        return [$company => Rupees::money($amount)];
    }

    /**
     * The companies that take a share of a deposit, and their weight: what
     * each still owes, or - nothing owed anywhere - what each was due.
     *
     * @param  array<int, array{balance: string, due: string}>  $dues
     * @return array<int, string>
     */
    private function weights(array $dues): array
    {
        $balances = array_filter(array_map(fn (array $d) => $d['balance'], $dues), fn (string $b) => Rupees::cmp($b, '0') > 0);

        return $balances !== []
            ? $balances
            : array_filter(array_map(fn (array $d) => $d['due'], $dues), fn (string $d) => Rupees::cmp($d, '0') > 0);
    }

    /**
     * Per kind, for one salary month.
     *
     * @return array<string, array{kind: string, employee: string, employer: string, due: string, paid: string, balance: string}>
     */
    public function dues(int $year, int $month): array
    {
        $run = $this->paidRun($year, $month);
        $sheet = $run !== null ? $this->sheetAmounts($run) : null;

        $paid = StatutoryPayment::query()->posted()
            ->where('year', $year)->where('month', $month)
            ->groupBy('kind')
            ->selectRaw('kind, SUM(amount) as total')
            ->pluck('total', 'kind');

        $out = [];

        foreach (StatutoryPayment::KINDS as $kind) {
            $employee = $sheet['employee'][$kind] ?? '0';
            $employer = $sheet['employer'][$kind] ?? '0';
            $due = Rupees::add($employee, $employer);
            $remitted = Rupees::of((string) ($paid[$kind] ?? '0'));

            $out[$kind] = [
                'kind' => $kind,
                'employee' => Rupees::money($employee),
                'employer' => Rupees::money($employer),
                'due' => Rupees::money($due),
                'paid' => Rupees::money($remitted),
                'balance' => Rupees::money(Rupees::sub($due, $remitted)),
            ];
        }

        return $out;
    }

    /** One kind of dues() for a month. */
    public function balance(string $kind, int $year, int $month): string
    {
        return $this->dues($year, $month)[$kind]['balance'];
    }

    /**
     * Every month with a paid sheet or a deposit whose balance is not zero,
     * newest first - what is still to deposit (or was deposited twice).
     *
     * @return list<array{year: int, month: int, label: string, balances: array<string, string>}>
     */
    public function outstanding(int $limit = 24): array
    {
        $months = PayrollRun::query()
            ->where('status', PayrollRun::STATUS_PAID)
            ->select('year', 'month')
            ->union(StatutoryPayment::query()->posted()->select('year', 'month'))
            ->get()
            ->map(fn ($r) => [(int) $r->getAttribute('year'), (int) $r->getAttribute('month')])
            ->unique(fn (array $ym) => $ym[0] * 100 + $ym[1])
            ->sortByDesc(fn (array $ym) => $ym[0] * 100 + $ym[1])
            ->take($limit);

        $out = [];

        foreach ($months as [$year, $month]) {
            $balances = array_filter(
                array_map(fn (array $d) => $d['balance'], $this->dues($year, $month)),
                fn (string $b) => ! Rupees::isZero($b),
            );

            if ($balances !== []) {
                $out[] = [
                    'year' => $year,
                    'month' => $month,
                    'label' => CarbonImmutable::create($year, $month, 1)->translatedFormat('F Y'),
                    'balances' => $balances,
                ];
            }
        }

        return $out;
    }

    /**
     * The month's deposits, newest first, with their ledger.
     *
     * @return Collection<int, StatutoryPayment>
     */
    public function payments(int $year, int $month): Collection
    {
        return StatutoryPayment::query()
            ->where('year', $year)->where('month', $month)
            ->with(['throughLedger', 'creator', 'reverser'])
            ->orderByDesc('paid_on')->orderByDesc('id')
            ->get();
    }

    /** The month's sheet that counts for dues: paid, not reversed. */
    public function paidRun(int $year, int $month): ?PayrollRun
    {
        return PayrollRun::query()
            ->where('year', $year)->where('month', $month)
            ->where('status', PayrollRun::STATUS_PAID)
            ->first();
    }

    // --------------------------------------------------------------- pay --

    /**
     * Record a deposit and post it: Dr <kind>_payable, Cr $throughLedgerId.
     *
     * More than the balance due is refused unless $allowExcess and a $note
     * saying why (a deposit for a month whose sheet is not paid yet is all
     * excess).
     *
     * Multi-company: a month split between companies is deposited by each
     * company in proportion (depositSplit), each from $ledgersByCompany[id]
     * (else $throughLedgerId), one voucher per company.
     *
     * @param  array<int, int|string>  $ledgersByCompany
     *
     * @throws DomainRefusal
     */
    public function pay(
        string $kind,
        int $year,
        int $month,
        string $amount,
        int $throughLedgerId,
        CarbonInterface|string $paidOn,
        ?string $challanNo = null,
        ?string $note = null,
        bool $allowExcess = false,
        array $ledgersByCompany = [],
    ): StatutoryPayment {
        Gate::authorize('payroll.pay');

        if (! in_array($kind, StatutoryPayment::KINDS, true)) {
            throw DomainRefusal::forField('kind', __('Choose PF, ESI, PT or TDS.'));
        }

        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw DomainRefusal::forField('month', __('Choose the salary month this deposit is for.'));
        }

        $amount = trim(str_replace([',', '₹', ' '], '', $amount));
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $amount) || Rupees::cmp($amount, '0') <= 0) {
            throw DomainRefusal::forField('amount', __('Type the amount deposited, in rupees, more than zero.'));
        }
        $amount = Rupees::money($amount);

        $paidOn = CarbonImmutable::parse($paidOn)->startOfDay();
        $monthStart = CarbonImmutable::create($year, $month, 1)->startOfDay();

        if ($paidOn->gt(now()->startOfDay())) {
            throw DomainRefusal::forField('paid_on', __('Record the deposit on the day it is made, not ahead of it.'));
        }

        if ($paidOn->lt($monthStart)) {
            throw DomainRefusal::forField('paid_on', __('A deposit for :month cannot be dated before :date.', [
                'month' => $monthStart->translatedFormat('F Y'), 'date' => $monthStart->format('d/m/Y'),
            ]));
        }

        $challanNo = $challanNo !== null && trim($challanNo) !== '' ? mb_substr(trim($challanNo), 0, 60) : null;
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;

        return DB::transaction(function () use ($kind, $year, $month, $amount, $throughLedgerId, $paidOn, $challanNo, $note, $allowExcess, $ledgersByCompany) {
            // Two people depositing for the same month at once: the second
            // waits on the month's sheet row, then sees the first one's
            // deposit in the balance. (No sheet row means nothing is due, so
            // either deposit needs the explicit "more than due" anyway.) Not a
            // locking read on statutory_payments: two gap locks there followed
            // by two inserts is a deadlock.
            PayrollRun::query()->where('year', $year)->where('month', $month)->lockForUpdate()->get();

            // Multi-company (plan §5.5): a month split between companies is
            // deposited in the same proportion, each company from its own bank.
            $byCompany = $this->depositSplit($kind, $year, $month, $amount);
            $split = count($byCompany) > 1;

            /** @var array<int, Ledger> $paidFrom */
            $paidFrom = [];
            foreach (array_keys($byCompany) as $company) {
                $paidFrom[$company] = $this->staffCompanies->cashBankLedger($company, $split ? ($ledgersByCompany[$company] ?? $throughLedgerId) : $throughLedgerId)
                    ?? throw ($split
                        ? DomainRefusal::forField("ledgers.{$company}", __('Choose the cash or bank account :company paid its part from.', ['company' => $this->staffCompanies->companyName($company)]))
                        : DomainRefusal::forField('ledger_id', __('Choose the cash or bank account the deposit was paid from.')));
            }
            $ledger = reset($paidFrom);

            $balance = $this->balance($kind, $year, $month);
            $exceeds = Rupees::cmp($amount, Rupees::max($balance, '0')) > 0;

            if ($exceeds && ! $allowExcess) {
                throw DomainRefusal::forField('amount', Rupees::cmp($balance, '0') > 0
                    ? __(':kind due for :month is :balance; :amount is more. Tick “More than due” and say why, or correct the amount.', [
                        'kind' => $kind, 'month' => CarbonImmutable::create($year, $month, 1)->translatedFormat('F Y'),
                        'balance' => self::rupees($balance), 'amount' => self::rupees($amount),
                    ])
                    : __('Nothing of :kind is due for :month. Tick “More than due” and say why to record it anyway.', [
                        'kind' => $kind, 'month' => CarbonImmutable::create($year, $month, 1)->translatedFormat('F Y'),
                    ]));
            }

            if ($exceeds && $note === null) {
                throw DomainRefusal::forField('note', __('Say why more than the balance due is being deposited.'));
            }

            $payment = StatutoryPayment::query()->create([
                'kind' => $kind,
                'year' => $year,
                'month' => $month,
                'amount' => $amount,
                'paid_on' => $paidOn->toDateString(),
                'through_ledger_id' => $ledger->id,
                'challan_no' => $challanNo,
                'note' => $note,
                'exceeds_due' => $exceeds,
                'status' => StatutoryPayment::STATUS_POSTED,
                'created_by' => auth()->id(),
            ]);

            $label = $payment->monthLabel();
            $first = null;

            foreach ($byCompany as $company => $part) {
                if (Rupees::cmp($part, '0') <= 0) {
                    continue;
                }
                $from = $paidFrom[$company];
                $voucher = $this->companies->forCompany($company, fn () => $this->posting->post([
                    'type' => Voucher::PAYMENT,
                    'voucher_date' => $paidOn->toDateString(),
                    'narration' => mb_substr(trim($challanNo !== null
                        ? __(':kind for :month deposited, challan :challan', ['kind' => $kind, 'month' => $label, 'challan' => $challanNo])
                        : __(':kind for :month deposited', ['kind' => $kind, 'month' => $label])), 0, 500),
                    'source_key' => $split ? self::companySourceKey($payment->id, $company) : self::sourceKey($payment->id),
                    'source_type' => 'statutory_payment',
                    'source_id' => $payment->id,
                ], [
                    ['ledger_id' => $this->chart->ledgerId(StatutoryPayment::PAYABLE_LEDGER[$kind]), 'debit' => $part, 'narration' => __(':kind payable - :month', ['kind' => $kind, 'month' => $label])],
                    ['ledger_id' => $from->id, 'credit' => $part, 'narration' => __(':kind deposited - :month', ['kind' => $kind, 'month' => $label])],
                ]));
                $first ??= $voucher;

                if ($split) {
                    PayrollCompanyPayment::query()->create([
                        'source_type' => PayrollCompanyPayment::STATUTORY,
                        'source_id' => $payment->id,
                        'company_id' => $company,
                        'through_ledger_id' => $from->id,
                        'amount' => $part,
                        'voucher_id' => $voucher->id,
                    ]);
                }
            }

            /** @var Voucher $voucher */
            $voucher = $first;
            $payment->voucher_id = $voucher->id;
            $payment->save();

            return $payment;
        });
    }

    // ----------------------------------------------------------- reverse --

    /**
     * Undo a deposit recorded wrongly: its voucher is cancelled (dated as the
     * original while that month is open) and the row marked reversed. The
     * balance due comes back.
     *
     * @throws DomainRefusal
     */
    public function reverse(StatutoryPayment $payment, string $reason): StatutoryPayment
    {
        Gate::authorize('payroll.pay');

        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Say why the deposit is being reversed.'));
        }

        return DB::transaction(function () use ($payment, $reason) {
            $payment = StatutoryPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $payment->isPosted()) {
                throw new DomainRefusal(__('This deposit is already reversed.'));
            }

            // Every voucher the deposit posted, in whichever company it is.
            $vouchers = [];
            foreach (PayrollCompanyPayment::query()->where('source_type', PayrollCompanyPayment::STATUTORY)->where('source_id', $payment->id)->orderBy('id')->get() as $row) {
                $found = $row->voucher_id !== null
                    // scope-exempt: the company part's voucher, in its own company.
                    ? Voucher::query()->withoutGlobalScope('company')->find($row->voucher_id)
                    : $this->posting->bySourceKeyInAnyCompany(self::companySourceKey($payment->id, (int) $row->company_id));
                if ($found !== null) {
                    $vouchers[$found->id] = $found;
                }
            }

            if ($vouchers === []) {
                $found = $payment->voucher_id !== null
                    // scope-exempt: the deposit's voucher may be in any company of the school.
                    ? Voucher::query()->withoutGlobalScope('company')->find($payment->voucher_id)
                    : $this->posting->bySourceKeyInAnyCompany(self::sourceKey($payment->id));
                if ($found !== null) {
                    $vouchers[$found->id] = $found;
                }
            }

            $reversal = null;
            foreach ($vouchers as $voucher) {
                $r = $this->posting->cancel($voucher, mb_substr(__(':kind deposit for :month reversed: :reason', ['kind' => $payment->kind, 'month' => $payment->monthLabel(), 'reason' => $reason]), 0, 200));
                $reversal ??= $r;
            }

            $payment->fill([
                'status' => StatutoryPayment::STATUS_REVERSED,
                'reversal_voucher_id' => $reversal?->id,
                'reversed_by' => auth()->id(),
                'reversed_at' => now(),
                'reversal_reason' => mb_substr($reason, 0, 255),
            ])->save();

            return $payment;
        });
    }

    // ------------------------------------------------------------- reads --

    /**
     * What the paid sheet put into each payable: employee shares by system
     * code from the line components, employer shares from the lines.
     *
     * @return array{employee: array<string, string>, employer: array<string, string>}
     */
    private function sheetAmounts(PayrollRun $run): array
    {
        $employee = PayrollLineComponent::query()
            ->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_line_components.line_id')
            ->where('payroll_lines.run_id', $run->id)
            ->where('payroll_line_components.kind', SalaryComponent::KIND_DEDUCTION)
            ->whereIn('payroll_line_components.system_code', StatutoryPayment::KINDS)
            ->groupBy('payroll_line_components.system_code')
            ->selectRaw('payroll_line_components.system_code as code, SUM(payroll_line_components.amount) as total')
            ->pluck('total', 'code')
            ->map(fn ($v) => Rupees::of((string) $v))
            ->all();

        $employer = PayrollLine::query()
            ->where('run_id', $run->id)
            ->selectRaw('COALESCE(SUM(employer_pf), 0) as pf, COALESCE(SUM(employer_esi), 0) as esi')
            ->first();

        return [
            'employee' => $employee,
            'employer' => [
                StatutoryPayment::PF => Rupees::of((string) ($employer?->getAttribute('pf') ?? '0')),
                StatutoryPayment::ESI => Rupees::of((string) ($employer?->getAttribute('esi') ?? '0')),
            ],
        ];
    }

    /** "₹1,800.00" for a refusal message - display only, the sums stay bcmath. */
    private static function rupees(string $amount): string
    {
        return Money::rupees((float) $amount);
    }
}
