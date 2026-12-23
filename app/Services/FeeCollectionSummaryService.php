<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Support\Content\Words;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee collection summary (owner, 2026-10-23, after the old ERP's report of
 * the same name): one row per student for a session - every one-time head in
 * a column of its own, then each instalment with what was paid, the balance,
 * the concession, the waive off and the late fee on it, then the session's
 * payable, concession, waive off, adjusted on TC, RTE claim, paid and balance.
 *
 * **Nothing is fixed in code.** The one-time columns are the school's own
 * heads charged once (ticked "charge once", or on a One time or Annual plan) - a head added in Fee
 * setup shows here with no change - and the instalment columns are the plan
 * calendars the students were actually billed on. A head that falls due
 * several times (Tuition on Quarterly) lands in the instalment columns.
 *
 * Read-only. **Every student's figures are FeeStandingFigures::perStudent()**
 * (owner, 2026-12-15) - the one calculation Fee collection head-wise uses,
 * so for the same session, dates and filters the two pages' totals are equal:
 *
 *   - Payable     fees + late fee - concession - waive off, never below 0
 *                 (dues closed on TC and the RTE claim are NOT taken off)
 *   - Concession / Waive off  relief, not money - shown apart
 *   - Adjusted on TC / RTE claim  their own figures
 *   - Paid        money received on receipts between From and To (issued fee
 *                 receipts, incl. late fee and advance, and LWTC receipts)
 *   - Balance     Payable - fees and late fee received in those dates
 *
 * An instalment's Paid is the receipt lines for it in those dates (fee and
 * late fee); its Balance is its fee + late fee - concession - waive off less
 * that. Advance, LWTC receipts and money for a bill line of another session
 * are in the student's Paid but under no instalment.
 *
 * Who is listed is the Students filter (FeeStandingFigures::STUDENTS):
 * Active (on the roll this session, the default), TC taken or LWTC.
 */
class FeeCollectionSummaryService
{
    /** Who is listed: FeeStandingFigures' Students filter. */
    public const STUDENTS = FeeStandingFigures::STUDENTS;

    /** A row's figures (FeeStandingFigures::ZERO's keys). */
    private const FIGURES = ['fee', 'fine', 'concession', 'waiver', 'tc', 'rte', 'payable', 'received_fee', 'received_fine', 'advance', 'lwtc', 'paid', 'balance'];

    /** Plan cycles that fall due once - their heads get a column each. */
    private const ONCE = [FeePlan::ONE_TIME, FeePlan::ANNUAL];

    /** The figures under every instalment, in column order. */
    #[Words]
    public const PARTS = ['paid' => 'Paid', 'balance' => 'Balance', 'concession' => 'Concession', 'waiver' => 'Waive off', 'fine' => 'Late fee'];

    /**
     * Figure tiles that narrow the list (owner, 2026-12-13): tile key =>
     * the row column whose session total the tile shows. A row is listed
     * under a tile when that column is above zero, so the narrowed list adds
     * up to the tile's figure exactly.
     */
    #[Words]
    public const CARDS = ['concession' => 'Concession', 'waiver' => 'Waive off', 'paid' => 'Paid', 'balance' => 'Balance'];

    /**
     * `$classIds` empty is every class; several are allowed (owner, 2026-10-23).
     * `$from` / `$to` (Y-m-d) narrow Paid and Balance; null is the session's
     * first day / today (never after the session's last day).
     *
     * @param  list<int>  $classIds
     * @return array{
     *     heads: list<array{id: int, name: string}>,
     *     instalments: list<array{key: string, label: string, hint: string}>,
     *     rows: list<array<string, mixed>>,
     *     totals: array<string, mixed>
     * }
     */
    public function report(AcademicSession $s, array $classIds = [], ?int $sectionId = null, string $students = 'active', string $search = '', ?int $companyId = null, ?string $from = null, ?string $to = null): array
    {
        [$from, $to] = self::dates($s, $from, $to);

        // The "School" filter (multi-company plan §4.4); null is everybody.
        $companyId = app(FeeCompanyService::class)->validFilter($companyId);
        $figures = app(FeeStandingFigures::class);

        $roll = $figures->roll((int) $s->id, $students, $classIds, $sectionId, $companyId, $search)
            ->with(['student', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [
                (int) ($e->schoolClass?->sequence ?? 0),
                $e->section === null ? 1 : 0,
                (string) ($e->section?->name ?? ''),
                is_numeric($e->roll_no) ? (int) $e->roll_no : PHP_INT_MAX,
                $e->student->fullName(),
            ])
            ->values();

        $studentIds = $roll->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        // Each student's figures: the shared calculation, nothing else.
        $standing = $figures->perStudent((int) $s->id, $studentIds, $from, $to);
        // The same lines, for the split into columns.
        $lines = $figures->lines((int) $s->id, $studentIds);
        $demands = $lines->pluck('demand');
        $receivedOn = [];
        foreach ($figures->receiptLines((int) $s->id, $studentIds, $from, $to) as $r) {
            if ($r->fee_demand_id !== null) {
                $receivedOn[(int) $r->fee_demand_id] = ($receivedOn[(int) $r->fee_demand_id] ?? 0.0) + (float) $r->fee + (float) $r->fine;
            }
        }

        // Every head the school has, removed ones too: an old bill line still
        // names its head. Each with the plan it falls due on.
        $heads = FeeHead::withTrashed()->with('plan')->get()->keyBy('id');
        $planOfInstalment = FeePlanInstalment::query()
            ->whereIn('id', $demands->pluck('fee_plan_instalment_id')->filter()->unique())
            ->pluck('fee_plan_id', 'id');
        $plans = FeePlan::query()->get()->keyBy('id');

        // Where each bill line goes: a one-time head's column, or an
        // instalment of the plan it was billed on.
        // The head's own plan wins when it falls due once: an admission fee
        // priced on a quarterly list is still billed on that list's first
        // instalment, but it is a one-time fee all the same.
        $columnOf = function (FeeDemand $d) use ($heads, $planOfInstalment, $plans): array {
            if ($this->once($heads[$d->fee_head_id] ?? null)) {
                return ['head', (int) $d->fee_head_id];
            }

            $planId = $planOfInstalment[$d->fee_plan_instalment_id] ?? $heads[$d->fee_head_id]?->fee_plan_id;
            $plan = $planId !== null ? $plans[$planId] ?? null : null;

            if ($plan === null || in_array($plan->cycle, self::ONCE, true)) {
                return ['head', (int) $d->fee_head_id];
            }

            return ['instalment', $plan->id.'-'.$d->instalment_seq];
        };

        $rows = [];
        $usedHeads = [];
        $usedInstalments = [];
        $byStudent = $lines->groupBy(fn (array $l) => (int) $l['demand']->student_id);

        foreach ($roll as $enrollment) {
            $own = $byStudent->get((int) $enrollment->student_id, collect());
            $row = [
                'student' => $enrollment->student,
                'enrollment' => $enrollment,
                'heads' => [],
                'instalments' => [],
                // The figures exactly as every other page reads them.
                ...($standing[(int) $enrollment->student_id] ?? FeeStandingFigures::ZERO),
            ];
            unset($row['receipts']);

            foreach ($own as $line) {
                [$kind, $key] = $columnOf($line['demand']);
                $bucket = $kind === 'head' ? 'heads' : 'instalments';
                $kind === 'head' ? $usedHeads[$key] = true : $usedInstalments[$key] = true;

                $paid = $receivedOn[(int) $line['demand']->id] ?? 0.0;
                $parts = [
                    'fee' => $line['fee'],
                    'paid' => $paid,
                    'balance' => $line['fee'] + $line['fine'] - $line['concession'] - $line['waiver'] - $paid,
                    'concession' => $line['concession'],
                    'waiver' => $line['waiver'],
                    'fine' => $line['fine'],
                ];

                foreach ($parts as $part => $amount) {
                    $row[$bucket][$key][$part] = ($row[$bucket][$key][$part] ?? 0.0) + $amount;
                }
            }

            $rows[] = $this->rounded($row);
        }

        return [
            'heads' => $this->headColumns($heads, $usedHeads),
            'instalments' => $this->instalmentColumns($s, $plans, array_keys($usedInstalments)),
            'rows' => $rows,
            'totals' => $this->totals($rows),
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * The report's dates: the ones given, kept inside the session and the
     * right way round; else the session's first day to today (or its last
     * day, for a session already over).
     *
     * @return array{0: string, 1: string}
     */
    public static function dates(AcademicSession $s, ?string $from = null, ?string $to = null): array
    {
        $first = $s->starts_on->toDateString();
        $last = $s->ends_on->toDateString();
        $today = today()->toDateString();
        $valid = fn (?string $d) => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 ? $d : null;

        $from = $valid($from) ?? $first;
        $to = $valid($to) ?? min(max($today, $first), $last);

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [max($from, $first), min($to, $last)];
    }

    /**
     * The report kept to the rows a figure tile counts (a CARDS key), with
     * the totals worked out again over those rows. An unknown or empty key
     * returns the report as it is.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function narrowed(array $report, string $card): array
    {
        if (! array_key_exists($card, self::CARDS)) {
            return $report;
        }

        $report['rows'] = array_values(array_filter($report['rows'], fn (array $row) => $row[$card] > 0.004));
        $report['totals'] = $this->totals($report['rows']);

        return $report;
    }

    /** The workbook with its own title, e.g. naming the picked figure tile. */
    public function downloadTitled(array $report, string $fileName, string $title): StreamedResponse
    {
        return Sheet::download($fileName, $title, $this->headings($report), $this->sheetRows($report), letterhead: true);
    }

    /**
     * The report as a workbook, column for column the table on screen, with
     * the totals as its last line. Amounts go in as numbers.
     */
    public function download(array $report, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Collection summary'), $this->headings($report), $this->sheetRows($report), letterhead: true);
    }

    /** @return list<string> */
    public function headings(array $report): array
    {
        $headings = [__('Admission no'), __('Student'), __('Board'), __('Class'), __('Section'), __('Roll no')];

        foreach ($report['heads'] as $head) {
            $headings[] = $head['name'].' - '.__('Paid');
            $headings[] = $head['name'].' - '.__('Balance');
        }

        foreach ($report['instalments'] as $instalment) {
            foreach (self::PARTS as $label) {
                $headings[] = $instalment['label'].' - '.__($label);
            }
        }

        return [...$headings, __('Payable'), __('Concession'), __('Waive off'), __('Adjusted on TC'), __('RTE claim'), __('Paid'), __('Balance')];
    }

    /** @return \Generator<int, list<string|int|float|null>> */
    public function sheetRows(array $report): \Generator
    {
        foreach ($report['rows'] as $row) {
            yield [
                $row['student']->admission_no,
                $row['student']->fullName(),
                // Shown on this report (owner, 2026-12-06).
                $row['student']->lookupLabel('board_code') ?? '—',
                $row['enrollment']->schoolClass?->name,
                $row['enrollment']->section?->name,
                $row['enrollment']->roll_no,
                ...$this->amounts($report, $row),
            ];
        }

        if ($report['rows'] !== []) {
            yield [];
            yield [null, __('Total'), null, null, null, null, ...$this->amounts($report, $report['totals'])];
        }
    }

    // -------------------------------------------------------------- internal

    /** @return list<float> a row's money in the order of headings() */
    private function amounts(array $report, array $row): array
    {
        $cells = [];

        foreach ($report['heads'] as $head) {
            $cells[] = $row['heads'][$head['id']]['paid'] ?? 0.0;
            $cells[] = $row['heads'][$head['id']]['balance'] ?? 0.0;
        }

        foreach ($report['instalments'] as $instalment) {
            foreach (array_keys(self::PARTS) as $part) {
                $cells[] = $row['instalments'][$instalment['key']][$part] ?? 0.0;
            }
        }

        return [...$cells, $row['payable'], $row['concession'], $row['waiver'], $row['tc'], $row['rte'], $row['paid'], $row['balance']];
    }

    /**
     * Every one-time head the school has set up, and any other head these
     * students were billed on once (a library fine), in the school's order.
     *
     * @param  Collection<int, FeeHead>  $heads
     * @param  array<int, true>  $used
     * @return list<array{id: int, name: string}>
     */
    private function headColumns(Collection $heads, array $used): array
    {
        return $heads
            ->filter(fn (FeeHead $h) => isset($used[$h->id])
                || (! $h->trashed() && ! $h->isSystem() && $h->is_active && $this->once($h)))
            ->sortBy(fn (FeeHead $h) => [(int) $h->sort_order, (string) $h->name])
            ->map(fn (FeeHead $h) => ['id' => (int) $h->id, 'name' => (string) $h->name])
            ->values()
            ->all();
    }

    /**
     * The instalments billed, in plan then sequence order: "Instalment 1",
     * with the month it fell due. The plan's name leads only when more than
     * one plan is on the report.
     *
     * @param  Collection<int, FeePlan>  $plans
     * @param  list<string>  $keys  "planId-seq"
     * @return list<array{key: string, label: string, hint: string}>
     */
    private function instalmentColumns(AcademicSession $s, Collection $plans, array $keys): array
    {
        $parsed = collect($keys)
            ->map(fn (string $key) => ['key' => $key, 'plan' => (int) explode('-', $key)[0], 'seq' => (int) explode('-', $key)[1]])
            ->sortBy(fn (array $k) => [$k['plan'], $k['seq']])
            ->values();

        $manyPlans = $parsed->pluck('plan')->unique()->count() > 1;

        $dueDates = FeePlanInstalment::query()
            ->where('academic_session_id', $s->id)
            ->whereIn('fee_plan_id', $parsed->pluck('plan')->unique())
            ->get(['fee_plan_id', 'seq', 'due_date'])
            ->mapWithKeys(fn (FeePlanInstalment $i) => [$i->fee_plan_id.'-'.$i->seq => $i->due_date]);

        return $parsed->map(fn (array $k) => [
            'key' => $k['key'],
            'label' => ($manyPlans ? $plans[$k['plan']]?->name.' · ' : '').__('Instalment :n', ['n' => $k['seq']]),
            'hint' => $dueDates[$k['key']]?->translatedFormat('M Y') ?? '',
        ])->all();
    }

    /** Charged once: ticked "charge once", or on a plan that falls due once. */
    private function once(?FeeHead $head): bool
    {
        return $head !== null && ((bool) $head->charge_once || in_array($head->plan?->cycle, self::ONCE, true));
    }

    /** @param array<string, mixed> $row */
    private function rounded(array $row): array
    {
        foreach (['heads', 'instalments'] as $bucket) {
            foreach ($row[$bucket] as $key => $parts) {
                $row[$bucket][$key] = array_map(fn (float $v) => Money::paise($v), $parts);
            }
        }

        foreach (self::FIGURES as $field) {
            $row[$field] = Money::paise($row[$field]);
        }

        return $row;
    }

    /**
     * The same columns added up over every row.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function totals(array $rows): array
    {
        $totals = ['heads' => [], 'instalments' => [], ...array_fill_keys(self::FIGURES, 0.0)];

        foreach ($rows as $row) {
            foreach (['heads', 'instalments'] as $bucket) {
                foreach ($row[$bucket] as $key => $parts) {
                    foreach ($parts as $part => $amount) {
                        $totals[$bucket][$key][$part] = ($totals[$bucket][$key][$part] ?? 0.0) + $amount;
                    }
                }
            }

            foreach (self::FIGURES as $field) {
                $totals[$field] += $row[$field];
            }
        }

        return $this->rounded($totals);
    }
}
