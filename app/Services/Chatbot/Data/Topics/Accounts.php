<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\DayBookService;
use App\Services\Accounts\LedgerBalanceService;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\AccountsContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The accounts questions, answered the way a Tally accountant reads the
 * books: Cash-in-Hand and Bank Accounts with "Dr" / "Cr", a ledger's closing
 * balance, the Day Book of a date, the Income & Expenditure of a month and
 * the vouchers waiting for approval.
 *
 * Every figure comes from the services the Accounts screens use -
 * LedgerBalanceService (Gateway, Ledgers, Trial Balance), DayBookService
 * (Day Book) and AccountReportService::incomeExpenditure() (the I&E report)
 * - so the bot never shows a third version of a balance. Read-only: nothing
 * here installs, posts or alters anything.
 *
 * "Balance" alone is a fee word as much as an accounts one, so every balance
 * question also needs cash, bank or ledger in it.
 */
class Accounts extends Topic
{
    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /** Words of a question that are never part of a ledger's name. */
    private const NOT_A_NAME = [
        'what', 'whats', 'is', 'the', 'of', 'a', 'an', 'c', 'ac', 'balance', 'closing', 'ledger', 'ledgers', 'account',
        'accounts', 'today', 'yesterday', 'on', 'as', 'at', 'for', 'in', 'show', 'me', 'tell', 'please', 'how', 'much',
        'give', 'current', 'dr', 'cr', 'till', 'date', 'now', 'our', 'school', 'check', 'find', 'see', 'its', 'it',
        'and', 'to', 'kya', 'hai', 'amount',
    ];

    /** Words of a ledger's name that say nothing about which ledger it is. */
    private const GENERIC = ['a', 'c', 'ac', 'account', 'ledger', 'the', 'of', 'and'];

    public function __construct(
        private readonly LedgerBalanceService $balances,
        private readonly DayBookService $dayBook,
        private readonly AccountReportService $reports,
    ) {}

    public function questions(): array
    {
        $date = ['date' => self::shared('date')];

        return [
            'accounts_cash_bank' => [
                'label' => 'Cash-in-Hand and bank balance',
                'audience' => 'staff',
                'abilities' => ['accounts.view'],
                'words' => [
                    ['cash', 'bank', 'banks', 'cashinhand', 'cash in hand'],
                    ['balance', 'balances', 'hand', 'closing', 'left', 'available'],
                ],
                'examples' => [
                    'Cash in hand balance today',
                    'What is the bank balance?',
                    'Cash balance as on 5 September',
                    'How much cash is left in hand?',
                ],
                'description' => 'The Cash-in-Hand and Bank Accounts ledgers with their closing balance (Dr / Cr) as on a date, today by default.',
                'properties' => $date + [
                    'which' => ['type' => 'string', 'enum' => ['cash', 'bank', 'both'], 'description' => 'cash only, bank only, or both (default)'],
                ],
            ],

            'accounts_ledger_balance' => [
                'label' => 'A ledger’s closing balance',
                'audience' => 'staff',
                'abilities' => ['accounts.view'],
                'words' => [
                    ['ledger', 'ledgers', 'a/c'],
                    ['balance', 'balances', 'closing', 'dr', 'cr'],
                ],
                'examples' => [
                    'Balance of the Electricity ledger',
                    'Closing balance of Repairs ledger as on 30 September',
                    'What is the ledger balance of Donation?',
                ],
                'description' => 'One ledger\'s closing balance (Dr / Cr) as on a date, today by default. Give the ledger\'s name as `name`.',
                'properties' => $date + [
                    'name' => ['type' => 'string', 'description' => 'the ledger\'s name as the person typed it'],
                    'ledger_id' => ['type' => 'integer', 'description' => 'the ledger, when already chosen'],
                ],
                'required' => ['name'],
            ],

            // Before the Day Book: "how many vouchers pending" is this one.
            'accounts_pending_vouchers' => [
                'label' => 'Vouchers waiting for approval',
                'audience' => 'staff',
                'abilities' => ['accounts.view'],
                'words' => [
                    ['voucher', 'vouchers'],
                    ['pending', 'waiting', 'approval', 'approve', 'unapproved'],
                ],
                'examples' => [
                    'Vouchers waiting for approval',
                    'How many vouchers are pending?',
                    'Which vouchers need approval?',
                ],
                'description' => 'How many vouchers wait for approval, their total, and the oldest few with number, date and amount.',
                'properties' => [],
            ],

            'accounts_day_book' => [
                'label' => 'Day Book of a date',
                'audience' => 'staff',
                'abilities' => ['accounts.view'],
                'words' => [
                    ['daybook', 'day book', 'voucher', 'vouchers'],
                    ['today', 'yesterday', 'count', 'total', 'summary', 'entered', 'posted', 'book', ...self::MONTHS],
                ],
                'examples' => [
                    'Today’s day book',
                    'How many vouchers today?',
                    'Day book of yesterday',
                    'Vouchers posted on 1 October',
                ],
                'description' => 'The Day Book of one date: how many vouchers, posted / waiting / cancelled, and the total of the Receipt, Payment, Contra and Journal vouchers.',
                'properties' => $date,
            ],

            'accounts_income_expense' => [
                'label' => 'Income and expenses of a month',
                'audience' => 'staff',
                'abilities' => ['accounts.view', 'accounts.reports'],
                'words' => [
                    // Not "income" alone: "income this month" is the fee collection (Fees).
                    ['expense', 'expenses', 'expenditure', 'spent', 'spend', 'surplus', 'deficit'],
                    ['thismonth', 'lastmonth', 'month', 'monthly', 'today', ...self::MONTHS],
                ],
                'examples' => [
                    'Income and expenses this month',
                    'How much did we spend last month?',
                    'Expenditure for September',
                    'Surplus this month',
                ],
                'description' => 'The Income & Expenditure account of a month (this month so far by default): total income, total expenditure, and the excess of income over expenditure.',
                'properties' => ['month' => self::shared('month')],
            ],
        ];
    }

    /** The company answered for, named in the reply while the school has more than one. */
    private ?AccountCompany $company = null;

    private bool $nameCompany = false;

    /**
     * Every answer reads the books of the user's own Accounts company - the
     * one they last opened in Accounts, as the Accounts screens do
     * (multi-company plan §6) - and says which company it is when the school
     * keeps more than one.
     */
    public function answer(Ask $ask): ChatReply
    {
        $context = app(AccountsContext::class);
        $allowed = $context->allowedCompanies($ask->user);

        if ($allowed->isEmpty()) {
            return $this->denied($ask, 'You have not been given any accounts company, so I cannot read any books for you. Ask the admin to tick one on your login page.');
        }

        $saved = $ask->user->account_company_id !== null ? (int) $ask->user->account_company_id : null;
        $default = $context->defaultCompanyId();
        $this->company = $allowed->firstWhere('id', $saved) ?? $allowed->firstWhere('id', $default) ?? $allowed->first();
        $this->nameCompany = AccountCompany::query()->active()->count() > 1;

        return $context->forCompany((int) $this->company->id, fn () => match ($ask->question) {
            'accounts_cash_bank' => $this->cashBank($ask),
            'accounts_ledger_balance' => $this->ledgerBalance($ask),
            'accounts_pending_vouchers' => $this->pending($ask),
            'accounts_day_book' => $this->dayBookOf($ask),
            default => $this->incomeExpense($ask),
        });
    }

    /** @param  list<array{label: string, url: string}|null>  $links */
    protected function answered(Ask $ask, string $text, array $links = []): ChatReply
    {
        if ($this->nameCompany && $this->company !== null) {
            $text = 'Company: '.$this->company->name.".\n".$text;
        }

        return parent::answered($ask, $text, $links);
    }

    // ------------------------------------------------------------ answers

    private function cashBank(Ask $ask): ChatReply
    {
        $on = $this->asOf($ask);
        $which = $ask->string('which');
        $cash = $which === 'cash' || ($which === null && $ask->has('cash') && ! $ask->has('bank'));
        $bank = $which === 'bank' || ($which === null && $ask->has('bank') && ! $ask->has('cash'));
        $kinds = $cash ? [Ledger::CASH] : ($bank ? [Ledger::BANK] : [Ledger::CASH, Ledger::BANK]);

        // The Gateway's own reading: active cash and bank ledgers, balance at the day's end.
        $ledgers = Ledger::query()->active()->ofKind(...$kinds)->orderBy('kind')->orderBy('name')->get();

        $links = [
            $this->link($ask->user, 'Gateway of Accounts', 'accounts.gateway', [], 'accounts.view'),
            in_array(Ledger::BANK, $kinds, true) ? $this->link($ask->user, 'Bank accounts', 'accounts.bank-accounts', [], 'accounts.view') : null,
        ];

        if ($ledgers->isEmpty()) {
            return $this->answered($ask, 'No cash or bank ledger has been made yet, so there is no balance to show.', $links);
        }

        $balances = $this->balances->balances($ledgers->modelKeys(), $on);
        $lines = ['Cash and bank as on '.$on->format('d/m/Y').':'];

        foreach ([Ledger::CASH => 'Cash-in-Hand', Ledger::BANK => 'Bank Accounts'] as $kind => $group) {
            $ofKind = $ledgers->where('kind', $kind);

            if (! in_array($kind, $kinds, true)) {
                continue;
            }

            if ($ofKind->isEmpty()) {
                $lines[] = $group.': no ledger yet';

                continue;
            }

            $total = '0.00';
            foreach ($ofKind as $ledger) {
                $total = bcadd($total, $balances[$ledger->id] ?? '0.00', 2);
            }

            $lines[] = $group.': '.LedgerBalanceService::drCr($total);

            if ($ofKind->count() > 1 || $ofKind->first()->name !== $group) {
                foreach ($ofKind as $ledger) {
                    $lines[] = '- '.$ledger->name.': '.LedgerBalanceService::drCr($balances[$ledger->id] ?? '0.00');
                }
            }
        }

        return $this->answered($ask, implode("\n", $lines), $links);
    }

    private function ledgerBalance(Ask $ask): ChatReply
    {
        $found = $this->ledger($ask);

        if ($found instanceof ChatReply) {
            return $found;
        }

        if ($found === null) {
            // "Bank ledger balance" names no ledger of its own: the bank (or cash) group.
            if ($ask->has('cash') || $ask->has('bank')) {
                return $this->cashBank($ask);
            }

            return $this->clarify($ask, 'Which ledger? Type its name as it is on Display > Ledgers - for example "balance of Electricity ledger".');
        }

        $on = $this->asOf($ask);
        $balance = $this->balances->balance($found->id, $on);
        $group = $found->group?->name;

        $text = $found->name.($group !== null ? ' (under '.$group.')' : '')
            .': closing balance '.LedgerBalanceService::drCr($balance).' as on '.$on->format('d/m/Y').'.';

        if (! $found->is_active) {
            $text .= ' This ledger is switched off.';
        }

        return $this->answered($ask, $text, [
            $this->link($ask->user, 'Ledger Vouchers', 'accounts.reports', ['report' => 'ledger', 'ledger' => $found->id, 'to' => $on->toDateString()], 'accounts.reports'),
            $this->link($ask->user, 'Ledgers', 'accounts.ledgers', [], 'accounts.view'),
        ]);
    }

    private function pending(Ask $ask): ChatReply
    {
        $query = Voucher::query()->where('status', Voucher::PENDING);
        $count = (clone $query)->count();

        if ($count === 0) {
            return $this->answered($ask, 'No voucher is waiting for approval.', [
                $this->link($ask->user, 'Day Book', 'accounts.daybook', [], 'accounts.view'),
            ]);
        }

        $total = (string) (clone $query)->sum('total_amount');
        $oldest = (clone $query)->orderBy('voucher_date')->orderBy('id')->limit(5)->get();
        $first = $oldest->first();

        $lines = [($count === 1 ? '1 voucher is' : $count.' vouchers are').' waiting for approval, '.LedgerBalanceService::grouped($total).' in all.'];
        foreach ($oldest as $voucher) {
            $lines[] = '- '.$voucher->number.' · '.(Voucher::LABELS[$voucher->type] ?? $voucher->type).' · '.$voucher->voucher_date->format('d/m/Y')
                .' · '.LedgerBalanceService::grouped((string) $voucher->total_amount)
                .($voucher->narration ? ' · '.mb_strimwidth((string) $voucher->narration, 0, 60, '…') : '');
        }

        if ($count > $oldest->count()) {
            $lines[] = 'and '.($count - $oldest->count()).' more.';
        }

        $from = $first?->voucher_date?->toDateString() ?? CarbonImmutable::today()->toDateString();
        $to = max($from, CarbonImmutable::today()->toDateString());

        return $this->answered($ask, implode("\n", $lines), [
            $this->link($ask->user, 'Open in Day Book', 'accounts.daybook', ['from' => $from, 'to' => $to, 'status' => Voucher::PENDING], 'accounts.view'),
        ]);
    }

    private function dayBookOf(Ask $ask): ChatReply
    {
        if ($ask->has('pending') || $ask->has('waiting') || $ask->has('approval')) {
            return $this->pending($ask);
        }

        $day = $this->asOf($ask)->toDateString();
        $on = CarbonImmutable::parse($day)->format('d/m/Y');
        $book = $this->dayBook->vouchers(['from' => $day, 'to' => $day]);

        $rows = (clone $book)->reorder()
            ->selectRaw('type, status, (reversal_of_id IS NOT NULL) AS is_reversal, COUNT(*) AS n, COALESCE(SUM(total_amount), 0) AS amount')
            ->groupBy('type', 'status', 'is_reversal')
            ->toBase()
            ->get();

        $link = $this->link($ask->user, 'Open the Day Book', 'accounts.daybook', ['from' => $day, 'to' => $day], 'accounts.view');
        $all = (int) $rows->sum('n');

        if ($all === 0) {
            return $this->answered($ask, 'The Day Book of '.$on.' has no voucher.', [$link]);
        }

        $byStatus = fn (string $status) => (int) $rows->where('status', $status)->sum('n');
        $counts = array_filter([
            'posted' => $byStatus(Voucher::POSTED),
            'waiting for approval' => $byStatus(Voucher::PENDING),
            'cancelled' => $byStatus(Voucher::CANCELLED),
            'rejected' => $byStatus(Voucher::REJECTED),
        ]);

        $parts = [];
        foreach ($counts as $label => $n) {
            $parts[] = $n.' '.$label;
        }

        // The Day Book's own total: posted vouchers, reversals left out.
        $posted = $rows->filter(fn ($r) => $r->status === Voucher::POSTED && ! (bool) $r->is_reversal);
        $lines = ['Day Book of '.$on.': '.($all === 1 ? '1 voucher' : $all.' vouchers').' - '.implode(', ', $parts).'.'];

        foreach (Voucher::LABELS as $type => $label) {
            $ofType = $posted->where('type', $type);

            if ($ofType->isEmpty()) {
                continue;
            }

            $n = (int) $ofType->sum('n');
            $lines[] = '- '.$label.': '.LedgerBalanceService::grouped($this->sum($ofType)).' ('.$n.' '.($n === 1 ? 'voucher' : 'vouchers').')';
        }

        $lines[] = 'Total of posted vouchers: '.LedgerBalanceService::grouped($this->sum($posted)).'.';

        return $this->answered($ask, implode("\n", $lines), [$link]);
    }

    private function incomeExpense(Ask $ask): ChatReply
    {
        $today = CarbonImmutable::today();
        [$year, $month] = $ask->month() ?? [$today->year, $today->month];
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();

        if ($start->gt($today)) {
            $start = $start->subYear();
        }

        $end = $start->endOfMonth()->startOfDay();
        $end = $end->gt($today) ? $today : $end;
        $label = $start->format('F Y').($end->isSameDay($today) && $start->isSameMonth($today) ? ' (till '.$today->format('d/m/Y').')' : '');

        $report = $this->reports->incomeExpenditure($start->toDateString(), $end->toDateString());
        $surplus = (string) $report['surplus'];
        $negative = bccomp($surplus, '0', 2) < 0;

        $text = implode("\n", [
            'Income & Expenditure for '.$label.':',
            '- Income: '.LedgerBalanceService::grouped((string) $report['income']['total']),
            '- Expenditure: '.LedgerBalanceService::grouped((string) $report['expense']['total']),
            ($negative ? '- Excess of expenditure over income: ' : '- Excess of income over expenditure: ').LedgerBalanceService::grouped(ltrim($surplus, '-')),
        ]);

        return $this->answered($ask, $text, [
            $this->link($ask->user, 'Income & Expenditure', 'accounts.reports', ['report' => 'income', 'from' => $start->toDateString(), 'to' => $end->toDateString()], 'accounts.reports'),
        ]);
    }

    // ------------------------------------------------------------ reading

    /**
     * The ledger the question names: by id when one was picked, else the
     * ledger whose name the typed words cover best. Null: no name given.
     * Two or more equally good: "Which one?".
     */
    private function ledger(Ask $ask): Ledger|ChatReply|null
    {
        $id = $ask->int('ledger_id') ?? $ask->int('ledger');

        if ($id !== null) {
            return Ledger::query()->with('group')->find($id) ?? $this->clarify($ask, 'That ledger is not in this school’s books.');
        }

        $typed = $this->tokens($ask->string('name') ?? $ask->text);
        $typed = array_values(array_filter($typed, fn (string $w) => ! in_array($w, self::NOT_A_NAME, true)
            && ! in_array($w, self::MONTHS, true) && ! ctype_digit($w)));

        if ($typed === []) {
            return null;
        }

        $best = [];
        $bestScore = [0.0, 0];

        foreach (Ledger::query()->with('group')->get() as $ledger) {
            $words = array_values(array_diff(array_unique($this->tokens($ledger->name)), self::GENERIC));

            if ($words === []) {
                continue;
            }

            $hits = count(array_intersect($words, $typed));

            if ($hits === 0) {
                continue;
            }

            $score = [$hits / count($words), $hits];

            if ($score > $bestScore) {
                $best = [$ledger];
                $bestScore = $score;
            } elseif ($score === $bestScore) {
                $best[] = $ledger;
            }
        }

        if ($best === []) {
            if ($ask->has('cash') || $ask->has('bank')) {
                return null;
            }

            return $this->clarify($ask, 'No ledger called "'.implode(' ', $typed).'" was found. Check its name on Display > Ledgers.');
        }

        if (count($best) > 1) {
            return $this->clarify($ask, 'Which ledger?', array_map(fn (Ledger $l) => [
                'key' => $ask->key().'?'.http_build_query(['ledger' => $l->id] + array_filter(['date' => $ask->date()?->toDateString()])),
                'label' => $l->name.($l->group ? ' ('.$l->group->name.')' : ''),
            ], array_slice($best, 0, 8)));
        }

        return $best[0];
    }

    /** The day a balance is read at: the date asked, else the end of the month asked, else today - never a day to come. */
    private function asOf(Ask $ask): CarbonImmutable
    {
        $today = CarbonImmutable::today();
        $day = $ask->date();

        if ($day === null && ($month = $ask->month()) !== null) {
            $day = CarbonImmutable::create($month[0], $month[1], 1)->endOfMonth()->startOfDay();
        }

        return $day === null || $day->gt($today) ? $today : $day->startOfDay();
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $plain = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text));

        return array_values(array_filter(explode(' ', $plain), fn (string $w) => $w !== ''));
    }

    /** @param  Collection<int, object>  $rows */
    private function sum(Collection $rows): string
    {
        $total = '0.00';
        foreach ($rows as $row) {
            $total = bcadd($total, (string) $row->amount, 2);
        }

        return $total;
    }

    /** @return array<string, mixed> */
    private static function shared(string $name): array
    {
        return DataTopics::PROPERTIES[$name];
    }
}
