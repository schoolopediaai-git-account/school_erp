<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\User;
use App\Support\Content\Words;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Collection;

/**
 * "Dono milakar" (multi-company plan §6, M10-101) - Tally's Group Company:
 * the Balance Sheet, Income & Expenditure or Trial Balance of several
 * accounts companies side by side, one column per company and a Total.
 * Read only.
 *
 * Each company's figures are worked out by the ordinary report services
 * inside AccountsContext::forCompany(), so a company here reads exactly as it
 * does on its own Reports screen. The trees are then laid over each other: a
 * group or ledger with a system_key meets the same system_key in the other
 * company (each company has its own chart, so ids never match); one without
 * a system_key meets the same name under the same parent. A ledger only one
 * company has still shows, with nothing in the other columns.
 */
class ConsolidatedReportService
{
    #[Words]
    public const REPORTS = [
        'balance' => 'Balance Sheet',
        'income' => 'Income & Expenditure',
        'trial' => 'Trial Balance',
    ];

    /** Reports read as of the To date. */
    public const AS_OF = ['balance', 'trial'];

    /** The most companies one report lays side by side. */
    public const MAX_COMPANIES = 8;

    public function __construct(private readonly AccountsContext $context) {}

    /**
     * The companies this user may put in a consolidated report.
     *
     * @return array<int, string> id => name
     */
    public function companyOptions(?User $user = null): array
    {
        return $this->context->allowedCompanies($user)
            ->mapWithKeys(fn (AccountCompany $c) => [$c->id => (string) $c->name])
            ->all();
    }

    /**
     * One consolidated report's figures.
     *
     * @param  list<int>  $companyIds
     * @return array{report: string, from: string, to: string, as_of: string, width: int, companies: list<array{id: int, name: string, short: string}>, sections: list<array{label: string, nodes: list<array<string, mixed>>, extra: list<array{label: string, note: ?string, values: list<list<string>>}>, totals: list<list<string>>, total_label: string}>, closing: ?array{label: string, values: list<list<string>>}}
     */
    public function report(string $report, array $companyIds, string $from, string $to, ?User $user = null): array
    {
        if (! array_key_exists($report, self::REPORTS)) {
            throw new DomainRefusal(__('There is no report called ":r".', ['r' => $report]), 'report');
        }

        [$from, $to] = AccountReportService::range($from, $to);
        $companies = $this->companies($companyIds, $user);
        $width = $report === 'trial' ? 2 : 1;

        $perCompany = [];
        foreach ($companies as $company) {
            $perCompany[] = $this->context->forCompany($company->id, fn () => $this->one($report, $from, $to));
        }

        $n = count($companies);
        $sections = [];

        foreach (array_keys($perCompany[0]['sections']) as $s) {
            $merged = [];
            foreach ($perCompany as $c => $figures) {
                self::merge($merged, $figures['sections'][$s]['nodes'], $c);
            }

            $extra = [];
            foreach ($perCompany[0]['sections'][$s]['extra'] as $e => $line) {
                $extra[] = [
                    'label' => $line['label'],
                    'note' => $line['note'],
                    'values' => array_map(fn (array $f) => $f['sections'][$s]['extra'][$e]['value'], $perCompany),
                ];
            }

            $sections[] = [
                'label' => $perCompany[0]['sections'][$s]['label'],
                'nodes' => self::finish($merged, $n, $width),
                'extra' => $extra,
                'totals' => array_map(fn (array $f) => $f['sections'][$s]['total'], $perCompany),
                'total_label' => $perCompany[0]['sections'][$s]['total_label'],
            ];
        }

        $closing = $perCompany[0]['closing'] === null ? null : [
            'label' => $perCompany[0]['closing']['label'],
            'values' => array_map(fn (array $f) => $f['closing']['value'], $perCompany),
        ];

        return [
            'report' => $report,
            'from' => $from,
            'to' => $to,
            'as_of' => $to,
            'width' => $width,
            'companies' => $companies->map(fn (AccountCompany $c) => ['id' => $c->id, 'name' => (string) $c->name, 'short' => $c->displayName()])->values()->all(),
            'sections' => $sections,
            'closing' => $closing,
        ];
    }

    /**
     * The figures as a table in AccountReportService::table()'s shape (title,
     * period, columns, rows, summary), so the PDF and Excel files draw it the
     * way they draw any account report. Columns: Particulars, one per company
     * (Debit and Credit each on the Trial Balance), then the Total.
     *
     * @param  array<string, mixed>  $d  report()
     * @return array{title: string, period: string, columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: list<array<string, mixed>>, empty: bool}
     */
    public function table(array $d): array
    {
        $report = (string) $d['report'];
        $width = (int) $d['width'];
        $companies = $d['companies'];

        $columns = [self::col(__('Particulars'))];
        foreach ([...array_column($companies, 'short'), __('Total')] as $name) {
            if ($width === 2) {
                $columns[] = self::col(__(':company Debit', ['company' => $name]), true);
                $columns[] = self::col(__(':company Credit', ['company' => $name]), true);
            } else {
                $columns[] = self::col((string) $name, true);
            }
        }

        // One vector per company, then their sum: the cells after the name.
        $cells = function (array $values) use ($width): array {
            $total = array_fill(0, $width, '0.00');
            $out = [];
            foreach ($values as $vector) {
                foreach ($vector as $i => $v) {
                    $out[] = $width === 2 ? self::blank($v) : $v;
                    $total[$i] = bcadd($total[$i], $v, 2);
                }
            }
            foreach ($total as $v) {
                $out[] = $width === 2 ? self::blank($v) : $v;
            }

            return $out;
        };

        $rows = [];
        $node = 0;
        foreach ($d['sections'] as $section) {
            if ($section['label'] !== '') {
                $rows[] = self::row('heading', [$section['label'], ...array_fill(0, count($columns) - 1, null)]);
            }
            array_push($rows, ...self::flatten($section['nodes'], $cells, $node));
            foreach ($section['extra'] as $line) {
                $rows[] = self::row('group', [$line['label'], ...$cells($line['values'])], ['note' => $line['note']]);
            }
            $rows[] = self::row($section['label'] === '' ? 'total' : 'subtotal', [$section['total_label'], ...$cells($section['totals'])]);
        }

        // A balance sheet that agrees in every company needs no difference line.
        $quiet = $report === 'balance' && $d['closing'] !== null
            && array_filter($d['closing']['values'], fn (array $v) => bccomp($v[0], '0', 2) !== 0) === [];

        if ($d['closing'] !== null && ! $quiet) {
            $rows[] = self::row('total', [$d['closing']['label'], ...$cells($d['closing']['values'])]);
        }

        $title = __('Consolidated :report', ['report' => __(self::REPORTS[$report])]);
        $period = in_array($report, self::AS_OF, true)
            ? __('As of :date', ['date' => AccountReportService::show((string) $d['as_of'])])
            : __(':from to :to', ['from' => AccountReportService::show((string) $d['from']), 'to' => AccountReportService::show((string) $d['to'])]);

        return [
            'title' => $title,
            'period' => $period.' · '.implode(' + ', array_column($companies, 'name')),
            'columns' => $columns,
            'rows' => $rows,
            'summary' => $this->summary($d),
            'empty' => array_filter($d['sections'], fn (array $s) => $s['nodes'] !== []) === [],
        ];
    }

    /**
     * The companies asked for, in the order the user may open them. Refuses
     * an empty pick, too many, and any the user may not open.
     *
     * @param  list<int>  $ids
     * @return Collection<int, AccountCompany>
     */
    private function companies(array $ids, ?User $user)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            throw new DomainRefusal(__('Pick at least one company.'), 'companies');
        }

        if (count($ids) > self::MAX_COMPANIES) {
            throw new DomainRefusal(__('Pick :n companies or fewer.', ['n' => self::MAX_COMPANIES]), 'companies');
        }

        $allowed = $this->context->allowedCompanies($user);

        foreach ($ids as $id) {
            if (! $allowed->contains('id', $id)) {
                throw new DomainRefusal(__('You cannot open the books of one of those companies. Ask the admin to give you access.'), 'companies');
            }
        }

        return $allowed->filter(fn (AccountCompany $c) => in_array($c->id, $ids, true))->values();
    }

    /**
     * One company's report, read inside its forCompany(): its sections as
     * keyed trees, so they can be laid over another company's.
     *
     * @return array{sections: list<array{label: string, nodes: list<array<string, mixed>>, extra: list<array{label: string, note: ?string, value: list<string>}>, total: list<string>, total_label: string}>, closing: ?array{label: string, value: list<string>}}
     */
    private function one(string $report, string $from, string $to): array
    {
        // A fresh service per company: AccountReportService keeps the chart it read.
        $reports = app(AccountReportService::class);
        $tally = $reports->tally();
        $keyed = fn (array $nodes) => $this->keyed($nodes, $reports, $tally);

        if ($report === 'balance') {
            $d = $tally->balanceSheet($to);

            return [
                'sections' => [
                    ['label' => __('Liabilities'), 'nodes' => $keyed($d['liabilities']),
                        'extra' => [['label' => __('Income & Expenditure A/c'), 'note' => __('Surplus / deficit to date'), 'value' => [(string) $d['surplus']]]],
                        'total' => [(string) $d['liabilities_total']], 'total_label' => __('Total liabilities')],
                    ['label' => __('Assets'), 'nodes' => $keyed($d['assets']), 'extra' => [],
                        'total' => [(string) $d['assets_total']], 'total_label' => __('Total assets')],
                ],
                'closing' => ['label' => __('Difference (assets less liabilities)'), 'value' => [(string) $d['difference']]],
            ];
        }

        if ($report === 'income') {
            $d = $tally->incomeExpenditure($from, $to);

            return [
                'sections' => [
                    ['label' => __('Income'), 'nodes' => $keyed([...$d['gross_income']['nodes'], ...$d['income']['nodes']]), 'extra' => [],
                        'total' => [(string) $d['income_total']], 'total_label' => __('Total income')],
                    ['label' => __('Expenditure'), 'nodes' => $keyed([...$d['gross_expense']['nodes'], ...$d['expense']['nodes']]), 'extra' => [],
                        'total' => [(string) $d['expense_total']], 'total_label' => __('Total expenditure')],
                ],
                'closing' => ['label' => __('Surplus (deficit shows with a minus)'), 'value' => [(string) $d['surplus']]],
            ];
        }

        $d = $tally->trialBalance($to);

        return [
            'sections' => [
                ['label' => '', 'nodes' => $keyed($d['nodes']), 'extra' => [],
                    'total' => [(string) $d['debit'], (string) $d['credit']], 'total_label' => __('Grand total')],
            ],
            'closing' => null,
        ];
    }

    /**
     * A report tree with each node's merge key: a system_key, else the name.
     *
     * @param  list<array<string, mixed>>  $nodes  TallyReportService::tree()
     * @return list<array{key: string, type: string, name: string, values: list<string>, children: list<array<string, mixed>>}>
     */
    private function keyed(array $nodes, AccountReportService $reports, TallyReportService $tally): array
    {
        $out = [];

        foreach ($nodes as $n) {
            $isGroup = $n['type'] === 'group';
            $systemKey = $isGroup ? ($tally->groups()[$n['id']]['key'] ?? null) : $reports->ledgerInfo((int) $n['id'])['system_key'];
            $key = ($isGroup ? 'g:' : 'l:').($systemKey !== null && $systemKey !== '' ? 'k:'.$systemKey : 'n:'.mb_strtolower(trim((string) $n['name'])));

            $out[] = [
                'key' => $key,
                'type' => (string) $n['type'],
                'name' => (string) $n['name'],
                'values' => array_map('strval', $n['values']),
                'children' => $this->keyed($n['children'], $reports, $tally),
            ];
        }

        return $out;
    }

    /**
     * Lays one company's keyed tree ($c-th company) into the merged one.
     *
     * @param  array<string, array<string, mixed>>  $into
     * @param  list<array<string, mixed>>  $nodes
     */
    private static function merge(array &$into, array $nodes, int $c): void
    {
        foreach ($nodes as $n) {
            $into[$n['key']] ??= ['key' => $n['key'], 'type' => $n['type'], 'name' => $n['name'], 'values' => [], 'children' => []];
            $into[$n['key']]['values'][$c] = $n['values'];
            self::merge($into[$n['key']]['children'], $n['children'], $c);
        }
    }

    /**
     * The merged tree as lists, every company's vector filled in (zeros where
     * a company has nothing on that line).
     *
     * @param  array<string, array<string, mixed>>  $merged
     * @return list<array{key: string, type: string, name: string, values: list<list<string>>, children: list<array<string, mixed>>}>
     */
    private static function finish(array $merged, int $companies, int $width): array
    {
        $out = [];

        foreach ($merged as $n) {
            $values = [];
            for ($c = 0; $c < $companies; $c++) {
                $values[] = $n['values'][$c] ?? array_fill(0, $width, '0.00');
            }

            $out[] = ['key' => $n['key'], 'type' => $n['type'], 'name' => $n['name'], 'values' => $values, 'children' => self::finish($n['children'], $companies, $width)];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  callable(list<list<string>>): list<?string>  $cells
     * @param  list<string>  $parents
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $nodes, callable $cells, int &$counter, int $depth = 0, array $parents = []): array
    {
        $rows = [];

        foreach ($nodes as $n) {
            $isGroup = $n['type'] === 'group';
            $key = 'n'.(++$counter);
            $rows[] = self::row($isGroup ? 'group' : 'row', [$n['name'], ...$cells($n['values'])], [
                'depth' => $depth,
                'node' => $isGroup && $n['children'] !== [] ? $key : null,
                'parents' => $parents,
            ]);

            if ($isGroup) {
                array_push($rows, ...self::flatten($n['children'], $cells, $counter, $depth + 1, [...$parents, $key]));
            }
        }

        return $rows;
    }

    /**
     * Tiles over the table: the Total column's key figures.
     *
     * @param  array<string, mixed>  $d
     * @return list<array{label: string, amount: ?string, text: ?string, tone: string, side: bool}>
     */
    private function summary(array $d): array
    {
        $sum = function (array $vectors, int $i = 0): string {
            $t = '0.00';
            foreach ($vectors as $v) {
                $t = bcadd($t, $v[$i], 2);
            }

            return $t;
        };
        $tile = fn (string $label, string $amount, string $tone = 'ink') => ['label' => $label, 'amount' => $amount, 'text' => null, 'tone' => $tone, 'side' => false];
        $note = fn (string $label, string $text, bool $ok) => ['label' => $label, 'amount' => null, 'text' => $text, 'tone' => $ok ? 'success' : 'error', 'side' => false];
        $companies = (string) count($d['companies']);

        if ($d['report'] === 'trial') {
            $dr = $sum($d['sections'][0]['totals'], 0);
            $cr = $sum($d['sections'][0]['totals'], 1);

            return [
                $tile(__('Debit total'), $dr),
                $tile(__('Credit total'), $cr),
                $note(__('Check'), bccomp($dr, $cr, 2) === 0 ? __('Debit equals credit') : __('Out by :amount', ['amount' => ltrim(bcsub($dr, $cr, 2), '-')]), bccomp($dr, $cr, 2) === 0),
                ['label' => __('Companies'), 'amount' => null, 'text' => $companies, 'tone' => 'ink', 'side' => false],
            ];
        }

        if ($d['report'] === 'income') {
            $net = $sum($d['closing']['values']);

            return [
                $tile(__('Income'), $sum($d['sections'][0]['totals'])),
                $tile(__('Expenditure'), $sum($d['sections'][1]['totals'])),
                $tile(bccomp($net, '0', 2) >= 0 ? __('Surplus') : __('Deficit'), ltrim($net, '-'), bccomp($net, '0', 2) >= 0 ? 'success' : 'error'),
                ['label' => __('Companies'), 'amount' => null, 'text' => $companies, 'tone' => 'ink', 'side' => false],
            ];
        }

        $difference = $sum($d['closing']['values']);

        return [
            $tile(__('Liabilities and funds'), $sum($d['sections'][0]['totals'])),
            $tile(__('Assets'), $sum($d['sections'][1]['totals'])),
            $note(__('Check'), bccomp($difference, '0', 2) === 0 ? __('Both sides agree') : __('Out by :amount', ['amount' => ltrim($difference, '-')]), bccomp($difference, '0', 2) === 0),
            ['label' => __('Companies'), 'amount' => null, 'text' => $companies, 'tone' => 'ink', 'side' => false],
        ];
    }

    /** @return array{label: string, align: string, money: bool} */
    private static function col(string $label, bool $money = false): array
    {
        return ['label' => $label, 'align' => $money ? 'right' : 'left', 'money' => $money];
    }

    /**
     * @param  list<?string>  $cells
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function row(string $kind, array $cells, array $extra = []): array
    {
        return ['kind' => $kind, 'cells' => array_values($cells), 'ledger_id' => null, 'status' => null] + $extra;
    }

    private static function blank(string $amount): ?string
    {
        return bccomp($amount, '0', 2) === 0 ? null : $amount;
    }
}
