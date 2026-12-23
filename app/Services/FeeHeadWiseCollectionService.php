<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\FeeHead;
use App\Models\LwtcStudent;
use App\Models\Student;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee collection head-wise: every student the filters list, grouped by
 * student type, class or student by student, with the money received
 * between From and To split by fee head, and each student's Payable,
 * Concession, Waive off, Paid and Balance.
 *
 * Every figure is FeeStandingFigures' (owner, 2026-12-15: "Head-wise's
 * calculation was right; other pages follow it") - the same calculation as
 * the Fee collection summary, so for the same session, dates and filters
 * the two pages' totals are always equal:
 *
 *   - Payable  fees + late fee - concession - waive off for the whole
 *              session (never below 0; dues closed on TC and the RTE claim
 *              are not taken off)
 *   - Paid     money received on receipts between the dates (and in the
 *              payment mode picked; cancelled receipts never count): each
 *              receipt line's fee under its head (through the demand, so a
 *              renamed head stays one column; the frozen name only when the
 *              demand is gone), its late fee under "Late fee", anything paid
 *              over what was owed under "Advance", and LWTC receipts under
 *              "LWTC paid" (an LWTC receipt has no heads). Heads + late fee +
 *              advance + LWTC paid = Paid.
 *   - Balance  Payable - fees and late fee received in these dates; advance
 *              and LWTC paid are not taken off. Below zero when more came in.
 *
 * LWTC due is the amount typed on Student fees -> LWTC students; LWTC
 * balance what is left of it on the last day of the range.
 *
 * Who is listed is the Students filter (Active by default, TC taken, LWTC -
 * FeeStandingFigures::roll), then class, section, school and search, then
 * this report's own student type filter. Every listed student is a row, paid
 * in these dates or not.
 *
 * Every student also has a type (owner, 2026-11-23: "admission type wise -
 * rte, lwtc, general"), the first of these that fits: LWTC (status maps to
 * LWTC), TC taken (status maps to TRANSFERRED), RTE (Student::isRte - the
 * RTE tick or the RTE concession), else the student's admission type from
 * the school's list (Regular, Dummy, ...). It is the student's type today,
 * not on the day of the receipt.
 *
 * Filters: ['from', 'to', 'mode_code', 'class_id', 'section_id', 'students',
 * 'type', 'search', 'company_id'].
 */
class FeeHeadWiseCollectionService
{
    public const VIEW_STUDENTS = 'students';

    public const VIEW_CLASSES = 'classes';

    public const VIEW_TYPES = 'types';

    /** Labels are English source strings - pass them through __(). */
    #[Words]
    public const VIEWS = [
        self::VIEW_STUDENTS => 'Student-wise',
        self::VIEW_CLASSES => 'Class-wise',
        self::VIEW_TYPES => 'Student type-wise',
    ];

    public const TYPE_LWTC = 'lwtc';

    public const TYPE_TC = 'tc';

    public const TYPE_RTE = 'rte';

    /** A student with no admission type set. */
    public const TYPE_NONE = 'none';

    /** Money a total adds up from its rows: received in the dates, then the session's figures. */
    private const ADDED = [
        'fine', 'advance', 'lwtc', 'lwtc_due', 'lwtc_balance', 'total',
        'fee', 'fine_charged', 'concession', 'waiver', 'tc', 'rte', 'payable',
        'received_fee', 'received_fine', 'paid', 'balance',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly FeeStandingFigures $figures,
    ) {}

    /**
     * Every student type, in report order: LWTC, TC taken, RTE, then the
     * school's admission types as listed in Settings, then "not set".
     *
     * @return array<string, string> key => label
     */
    public function types(): array
    {
        $types = [
            self::TYPE_LWTC => __('LWTC'),
            self::TYPE_TC => __('TC taken'),
            self::TYPE_RTE => __('RTE'),
        ];

        foreach ($this->lookups->options('admission_type') as $code => $label) {
            $id = $this->lookups->id('admission_type', (string) $code);

            if ($id !== null) {
                $types['a'.$id] = (string) $label;
            }
        }

        return [...$types, self::TYPE_NONE => __('Admission type not set')];
    }

    /** One student's type - a types() key. */
    public function typeOf(Student $student): string
    {
        $status = $student->status_id !== null ? (int) $student->status_id : null;

        if ($status !== null && in_array($status, $this->lookups->idsMappedTo('student_status', 'LWTC'), true)) {
            return self::TYPE_LWTC;
        }

        if ($status !== null && in_array($status, $this->lookups->idsMappedTo('student_status', 'TRANSFERRED'), true)) {
            return self::TYPE_TC;
        }

        if ($student->isRte()) {
            return self::TYPE_RTE;
        }

        return $student->admission_type_id !== null ? 'a'.(int) $student->admission_type_id : self::TYPE_NONE;
    }

    /**
     * Student types the type filter offers: RTE and the admission types.
     * LWTC and TC taken are the Students filter's (FeeStandingFigures), not
     * this one's.
     *
     * @return array<string, string>
     */
    public function filterTypes(): array
    {
        return array_diff_key($this->types(), [self::TYPE_LWTC => true, self::TYPE_TC => true]);
    }

    /**
     * Filters: from, to, mode_code (narrow Paid and Balance), class_id, section_id, students (a FeeStandingFigures::STUDENTS key),
     * type (a types() key), search, company_id (narrow who is listed).
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     heads: list<array{key: string, name: string}>,
     *     groups: list<array{key: string, class: string, order: array, rows: list<array>, totals: array}>,
     *     types: list<array>,
     *     totals: array<string, mixed>,
     *     has_lwtc: bool,
     * }
     */
    public function report(array $filters): array
    {
        $sessionId = (int) $this->context->sessionId();
        $classId = filled($filters['class_id'] ?? null) ? (int) $filters['class_id'] : null;
        $sectionId = $classId !== null && filled($filters['section_id'] ?? null) ? (int) $filters['section_id'] : null;
        $companyId = app(FeeCompanyService::class)->validFilter($filters['company_id'] ?? null);

        // Who is listed: the Students filter, exactly as the summary reads it.
        $roll = $this->figures
            ->roll($sessionId, (string) ($filters['students'] ?? FeeStandingFigures::ACTIVE), $classId !== null ? [$classId] : [], $sectionId, $companyId, (string) ($filters['search'] ?? ''))
            ->with(['student', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->unique('student_id')
            ->values();

        $typeOf = $roll->mapWithKeys(fn (Enrollment $e) => [(int) $e->student_id => $this->typeOf($e->student)]);

        // The type filter is this report's own, on top of the Students filter.
        $type = (string) ($filters['type'] ?? '');

        if ($type !== '') {
            $roll = $roll->filter(fn (Enrollment $e) => $typeOf[(int) $e->student_id] === $type)->values();
        }

        if ($roll->isEmpty()) {
            return $this->blank();
        }

        $ids = $roll->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $from = (string) ($filters['from'] ?? today()->toDateString());
        $to = (string) ($filters['to'] ?? today()->toDateString());
        [$from, $to] = $from <= $to ? [$from, $to] : [$to, $from];
        $mode = filled($filters['mode_code'] ?? null) ? (string) $filters['mode_code'] : null;

        // Every figure from the shared calculation (FeeStandingFigures): the
        // ledger's for the session, the receipts' between the dates.
        $standing = $this->figures->perStudent($sessionId, $ids, $from, $to, $mode);
        $lines = $this->figures->receiptLines($sessionId, $ids, $from, $to, $mode);
        $heads = $this->heads($lines);

        // Student → head key → fee received.
        $paid = [];

        foreach ($lines as $line) {
            $key = $this->headKey($line);
            $student = (int) $line->student_id;
            $paid[$student][$key] = ($paid[$student][$key] ?? 0) + (float) $line->fee;
        }

        $types = $this->types();
        $lwtcStanding = $this->lwtcStanding(
            $roll->filter(fn (Enrollment $e) => $typeOf[(int) $e->student_id] === self::TYPE_LWTC)->pluck('student_id')->map(fn ($id) => (int) $id)->all(),
            $to,
        );

        $rows = $roll->map(function (Enrollment $enrollment) use ($paid, $heads, $typeOf, $types, $lwtcStanding, $standing) {
            $student = $enrollment->student;
            $id = (int) $student->id;
            $f = $standing[$id] ?? [...FeeStandingFigures::ZERO, 'receipts' => 0];

            return [
                'student' => $student,
                'name' => $student->fullName(),
                'admission_no' => (string) $student->admission_no,
                // Shown on this report, student by student (owner, 2026-12-06).
                'board' => $student->lookupLabel('board_code') ?? '—',
                'roll_no' => (string) ($enrollment->roll_no ?? ''),
                'class_id' => $enrollment->school_class_id,
                'section_id' => $enrollment->section_id,
                'class' => $enrollment->classLabel() ?? '—',
                'type' => $typeOf[$id],
                'type_label' => $types[$typeOf[$id]] ?? __('Admission type not set'),
                'order' => [...$this->classOrder($enrollment), mb_strtolower($student->fullName())],
                'heads' => array_map(
                    fn (array $head) => Money::paise($paid[$id][$head['key']] ?? 0),
                    array_column($heads, null, 'key'),
                ),
                'lwtc_due' => $lwtcStanding[$id]['due'] ?? 0.0,
                'lwtc_balance' => $lwtcStanding[$id]['balance'] ?? 0.0,
                // Payable, Concession, Waive off, TC, RTE, Paid, Balance, Advance, LWTC paid.
                ...$f,
                // The late fee column is the late fee received; the charged one is fine_charged.
                'fine_charged' => $f['fine'],
                'fine' => $f['received_fine'],
                // Total paid: heads + late fee + advance + LWTC paid.
                'total' => $f['paid'],
                'receipts' => (int) $f['receipts'],
            ];
        })
            ->sort(fn (array $a, array $b) => $a['order'] <=> $b['order'])
            ->values();

        $groups = $rows
            ->groupBy(fn (array $row) => ($row['class_id'] ?? 0).'-'.($row['section_id'] ?? 0))
            ->map(fn ($group, string $key) => [
                'key' => $key,
                'order' => array_slice($group->first()['order'], 0, 4),
                'class' => $group->first()['class'],
                'rows' => $group->values()->all(),
                'totals' => $this->sum($group->all(), $heads),
            ])
            ->values()
            ->all();

        $totals = $this->sum($rows->all(), $heads);

        return [
            'heads' => $heads,
            'groups' => $groups,
            'types' => $this->typeGroups($rows->groupBy('type'), $heads),
            'totals' => $totals,
            // The LWTC columns only when some was received or is due.
            'has_lwtc' => $totals['lwtc'] > 0.004 || $totals['lwtc_due'] > 0.004,
        ];
    }

    /** Where a class group sorts: classes in order, then sections; no class last. */
    private function classOrder(?Enrollment $enrollment): array
    {
        return [
            $enrollment?->schoolClass === null ? 1 : 0,
            (int) ($enrollment?->schoolClass?->sequence ?? 0),
            (string) ($enrollment?->schoolClass?->code ?? ''),
            (string) ($enrollment?->section?->name ?? ''),
        ];
    }

    /**
     * The groups a view lists: classes with their students, types, or
     * classes alone - each with its total students and paid students.
     */
    public function groupsFor(array $report, string $view): array
    {
        return $view === self::VIEW_TYPES ? $report['types'] : $report['groups'];
    }

    /**
     * The grand total a view shows: every listed student, whichever view -
     * so Payable, Paid, Concession, Waive off and Balance always equal the
     * Fee collection summary's for the same filters.
     */
    public function grandTotals(array $report, string $view): array
    {
        return $report['totals'];
    }

    /**
     * The Graph tab's charts for the level on screen, as <x-chart> specs
     * (resources/js/charts/index.js) - every figure the table's own:
     *
     *   collection  per type, class or student: fees and late fee paid in
     *               these dates and Balance stacked, so the whole bar is the
     *               Payable. Types and classes are clickable - the same
     *               drill-down as the table.
     *   students    per type or class: Total students beside Paid students
     *               (counts, so a chart of their own - never a second axis).
     *   heads       the money received in these dates, fee head by fee
     *               head, and late fee.
     *
     * @param  list<array>  $groups  the groups on screen (groupsFor, or a page of students)
     * @return array{collection: array, students: ?array, heads: array}
     */
    public function charts(array $report, string $view, array $groups): array
    {
        $students = $view === self::VIEW_STUDENTS;

        $bars = $students
            ? collect($groups)->pluck('rows')->flatten(1)->map(fn (array $row) => [
                'id' => $row['student']->id, 'label' => $row['name'], 'totals' => $row,
            ])
            : collect($groups)->map(fn (array $group) => [
                'id' => $group['key'], 'label' => $group['class'], 'totals' => $group['totals'],
            ]);

        $collection = [
            'categories' => $bars->pluck('label')->all(),
            'ids' => $bars->pluck('id')->all(),
            'unit' => 'money',
            'clickable' => ! $students,
            'series' => [
                ['id' => 'paid', 'name' => __('Fees and late fee paid'), 'color' => 'copper', 'stack' => 'payable',
                    'data' => $bars->map(fn (array $b) => Money::paise((float) ($b['totals']['received_fee'] ?? 0) + (float) ($b['totals']['received_fine'] ?? 0)))->all()],
                // Over-paid shows as nothing left, not a bar below zero.
                ['id' => 'balance', 'name' => __('Balance'), 'muted' => true, 'stack' => 'payable',
                    'data' => $bars->map(fn (array $b) => max(0.0, $this->balance($b['totals'])))->all()],
            ],
        ];

        $counts = $students ? null : [
            'categories' => $bars->pluck('label')->all(),
            'ids' => $bars->pluck('id')->all(),
            'unit' => 'count',
            'series' => [
                ['id' => 'strength', 'name' => __('Total students'), 'muted' => true,
                    'data' => $bars->map(fn (array $b) => (int) ($b['totals']['strength'] ?? 0))->all()],
                ['id' => 'paid', 'name' => __('Paid students'), 'color' => 'copper',
                    'data' => $bars->map(fn (array $b) => (int) ($b['totals']['students'] ?? 0))->all()],
            ],
        ];

        $grand = $this->grandTotals($report, $view);
        $slices = collect($report['heads'])
            ->map(fn (array $head) => ['name' => $head['name'], 'value' => (float) ($grand['heads'][$head['key']] ?? 0)])
            ->push(['name' => __('Late fee'), 'value' => (float) ($grand['fine'] ?? 0)])
            ->filter(fn (array $slice) => $slice['value'] > 0.004)
            ->values();

        return [
            'collection' => $collection,
            'students' => $counts,
            'heads' => [
                'categories' => $slices->pluck('name')->all(),
                'ids' => $slices->keys()->all(),
                'unit' => 'money',
                'clickable' => false,
                'series' => [['name' => __('Received'), 'data' => $slices->pluck('value')->all()]],
            ],
        ];
    }

    /** The report as an Excel workbook, with the school's print header. */
    public function download(array $report, string $view, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => Sheet::writeBook('php://output', [[
                'name' => __('Head-wise collection'),
                'headings' => $this->headings($report, $view),
                'rows' => $this->sheetRows($report, $view),
                'widths' => $view === self::VIEW_STUDENTS ? [1 => 28, 2 => 16, 3 => 14, 4 => 14, 6 => 18] : [1 => 22],
            ]], letterhead: true),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** @return list<string> */
    public function headings(array $report, string $view): array
    {
        $money = [
            ...array_column($report['heads'], 'name'),
            __('Late fee'), __('Advance'),
            ...(($report['has_lwtc'] ?? false) ? [__('LWTC due'), __('LWTC paid'), __('LWTC balance')] : []),
            __('Payable'), __('Concession'), __('Waive off'), __('Paid'), __('Balance'), __('Receipts'),
        ];

        return $view === self::VIEW_STUDENTS
            ? [__('Student'), __('Admission no.'), __('Board'), __('Class'), __('Roll no.'), __('Student type'), ...$money]
            : [$view === self::VIEW_TYPES ? __('Student type') : __('Class'), __('Total students'), __('Paid students'), ...$money];
    }

    /** @return list<list<mixed>> */
    public function sheetRows(array $report, string $view): array
    {
        $out = [];

        foreach ($this->groupsFor($report, $view) as $group) {
            if ($view === self::VIEW_STUDENTS) {
                foreach ($group['rows'] as $row) {
                    $out[] = [$row['name'], $row['admission_no'], $row['board'], $row['class'], $row['roll_no'], $row['type_label'], ...$this->moneyCells($row, $report)];
                }

                $out[] = [__('Total :class', ['class' => $group['class']]), '', '', '', '', '', ...$this->moneyCells($group['totals'], $report)];
            } else {
                $out[] = [$group['class'], $group['totals']['strength'], $group['totals']['students'], ...$this->moneyCells($group['totals'], $report)];
            }
        }

        $grand = $this->grandTotals($report, $view);
        $blank = match ($view) {
            self::VIEW_STUDENTS => ['', '', '', '', ''],
            default => [$grand['strength'], $grand['students']],
        };
        $out[] = [__('Grand total'), ...$blank, ...$this->moneyCells($grand, $report)];

        return $out;
    }

    // -------------------------------------------------------------- internal

    /** @return list<float|int> */
    private function moneyCells(array $row, array $report): array
    {
        return [
            ...array_map(fn (array $head) => $row['heads'][$head['key']] ?? 0.0, $report['heads']),
            $row['fine'], $row['advance'],
            ...(($report['has_lwtc'] ?? false) ? [$row['lwtc_due'] ?? 0.0, $row['lwtc'], $row['lwtc_balance'] ?? 0.0] : []),
            $row['payable'], $row['concession'], $row['waiver'], $row['total'], $row['balance'], $row['receipts'],
        ];
    }

    /**
     * Payable less the fees and late fee received in these dates
     * (FeeStandingFigures::balanceOf) - advance and LWTC money are not taken
     * off. Below zero when more came in than was payable.
     */
    public function balance(array $totals): float
    {
        return Money::paise((float) ($totals['balance'] ?? 0));
    }

    /**
     * The heads that took money, in Fee setup's order; a head whose demand is
     * gone (only its frozen name left) after them.
     *
     * @return list<array{key: string, name: string}>
     */
    private function heads($lines): array
    {
        $ids = $lines->pluck('fee_head_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        $known = FeeHead::withTrashed()
            ->whereIn('id', $ids)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (FeeHead $head) => ['key' => 'h'.$head->id, 'name' => (string) $head->name]);

        $orphans = $lines->whereNull('fee_head_id')
            ->pluck('head_name')
            ->map(fn ($name) => trim((string) $name) ?: '—')
            ->unique()
            ->sort()
            ->map(fn (string $name) => ['key' => 'n:'.$name, 'name' => $name]);

        return $known->concat($orphans)->values()->all();
    }

    private function headKey(object $line): string
    {
        return $line->fee_head_id !== null
            ? 'h'.(int) $line->fee_head_id
            : 'n:'.(trim((string) $line->head_name) ?: '—');
    }

    /**
     * Rows added up: the received columns, the session figures, how many
     * students (strength) and how many had a receipt in these dates (students).
     *
     * @return array<string, mixed>
     */
    private function sum(array $rows, array $heads): array
    {
        $totals = $this->blankTotals($heads);

        foreach ($rows as $row) {
            foreach ($row['heads'] as $key => $amount) {
                $totals['heads'][$key] += $amount;
            }

            foreach (self::ADDED as $key) {
                $totals[$key] += (float) ($row[$key] ?? 0);
            }

            $totals['receipts'] += $row['receipts'];
            $totals['strength']++;
            $totals['students'] += $row['receipts'] > 0 ? 1 : 0;
        }

        $totals['heads'] = array_map(fn (float $v) => Money::paise($v), $totals['heads']);

        foreach (self::ADDED as $key) {
            $totals[$key] = Money::paise($totals[$key]);
        }

        return $totals;
    }

    /**
     * Type by type, in types() order; a type with no students left out.
     *
     * @param  Collection<string, Collection<int, array>>  $byType
     */
    private function typeGroups(Collection $byType, array $heads): array
    {
        $groups = [];

        foreach ($this->types() as $key => $label) {
            if (! $byType->has($key)) {
                continue;
            }

            $groups[] = ['key' => $key, 'class' => $label, 'rows' => [], 'totals' => $this->sum($byType[$key]->all(), $heads)];
        }

        return $groups;
    }

    /**
     * Each LWTC student's standing on the last day of the range: the amount
     * due typed on Student fees -> LWTC students, and what is left after
     * every receipt up to that day (cancelled ones never count) - the same
     * due and balance that list shows. Student id => due, balance.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{due: float, balance: float}>
     */
    private function lwtcStanding(array $studentIds, string $to): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = LwtcStudent::query()
            ->open()
            ->whereIn('student_id', $studentIds)
            ->withSum(['activeReceipts as received_to' => fn ($q) => $q->whereDate('received_at', '<=', $to)], 'amount')
            ->get(['id', 'student_id', 'due_amount']);

        $out = [];

        foreach ($rows as $row) {
            $id = (int) $row->student_id;
            $due = (float) $row->due_amount;
            $received = (float) ($row->received_to ?? 0);
            $out[$id] = [
                'due' => Money::paise(($out[$id]['due'] ?? 0) + $due),
                'balance' => Money::paise(($out[$id]['balance'] ?? 0) + max(0, $due - $received)),
            ];
        }

        return $out;
    }

    private function blank(): array
    {
        return ['heads' => [], 'groups' => [], 'types' => [], 'totals' => $this->blankTotals([]), 'has_lwtc' => false];
    }

    private function blankTotals(array $heads): array
    {
        return [
            'heads' => array_fill_keys(array_column($heads, 'key'), 0.0),
            ...array_fill_keys(self::ADDED, 0.0),
            'receipts' => 0, 'students' => 0, 'strength' => 0,
        ];
    }
}
