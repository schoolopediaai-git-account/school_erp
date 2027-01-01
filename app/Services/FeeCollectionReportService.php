<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The fee collection report: every receipt taken over a stretch of days,
 * narrowed by class, section and payment mode - on the screen, and as an
 * Excel workbook for the accountant.
 *
 * Read-only. It never touches the ledger; it reads the receipts as they were
 * issued. The totals count issued receipts only, even when cancelled ones are
 * shown alongside them - a cancelled receipt is money that was given back, and
 * adding it in would overstate the takings.
 *
 * Beside the receipts it lists the relief given over the same days -
 * concessions, fees and late fees waived off - so the office sees how every
 * fee was settled. Relief is never money: it is never added into a collected
 * figure; it has its own column, its own totals and its own summary. What
 * counts as relief (reversals netted, the RTE shortfall left out, who gave it)
 * is FeeConcessionReportService's reading, not repeated here.
 *
 * The class a receipt belongs to is the student's class in the session the
 * receipt was issued in, not today's class: a receipt from last April stays
 * under the class the child was in last April.
 *
 * Filters, everywhere in this class:
 * ['from' => 'Y-m-d', 'to' => 'Y-m-d', 'class_id' => ?int, 'section_id' => ?int,
 *  'mode_code' => ?string, 'include_cancelled' => bool, 'show' => both|receipts|relief,
 *  'search' => ?string (a student's name or admission number)]
 * A missing key is no filter; from and to default to this month, show to both.
 * The mode and the cancelled switch narrow receipts only - relief has no mode.
 */
class FeeCollectionReportService
{
    /** Lines fetched per database round trip while exporting. */
    private const CHUNK = 500;

    public const SHOW_BOTH = 'both';

    public const SHOW_RECEIPTS = 'receipts';

    public const SHOW_RELIEF = 'relief';

    /** What the list can show. Labels are English source strings - pass them through __(). */
    #[Words]
    public const SHOWS = [
        self::SHOW_BOTH => 'Receipts and relief',
        self::SHOW_RECEIPTS => 'Receipts only',
        self::SHOW_RELIEF => 'Relief only',
    ];

    public const BY_PAYMENT = 'payment';

    public const BY_ENTRY = 'entry';

    /**
     * Which day From and To are about: the day the money was taken, or the
     * day it was typed in or imported (owner, 2026-12-30). Labels pass through __().
     */
    #[Words]
    public const DATES = [
        self::BY_PAYMENT => 'Payment date',
        self::BY_ENTRY => 'Entry date',
    ];

    /**
     * The cards above the list, and what each leaves on it: which receipts
     * (a column that must not be nought, '*' for every one, null for none) and
     * which kinds of relief (null for every kind). Labels pass through __().
     */
    #[Words]
    public const CARDS = [
        'collected' => ['label' => 'Collected', 'receipts' => '*', 'relief' => []],
        'fees' => ['label' => 'Fees', 'receipts' => 'fees', 'relief' => []],
        'fine' => ['label' => 'Late fee', 'receipts' => 'fine', 'relief' => []],
        'advance' => ['label' => 'Advance held', 'receipts' => 'advance', 'relief' => []],
        'concessions' => ['label' => 'Concessions', 'receipts' => null, 'relief' => [FeeConcessionReportService::LIST, FeeConcessionReportService::COUNTER]],
        'waive_off' => ['label' => 'Waive off', 'receipts' => null, 'relief' => [FeeConcessionReportService::WAIVER_FEE, FeeConcessionReportService::WAIVER_FINE]],
        'relief' => ['label' => 'Total relief', 'receipts' => null, 'relief' => null],
        'settled' => ['label' => 'Fees settled', 'receipts' => '*', 'relief' => null],
    ];

    /**
     * A line of By mode or By class, clicked: "mode:ID" or "class:ID" (0 for
     * none). It leaves that mode's or class's receipts on the list, no relief.
     */
    public const LINE_CARD = '/^(mode|class):(\d{1,10})$/';

    public const RECEIPT = 'RECEIPT';

    /** The type of every line, in the order the totals are shown. Labels pass through __(). */
    #[Words]
    public const TYPES = [
        self::RECEIPT => 'Receipt',
        FeeConcessionReportService::LIST => 'Concession',
        FeeConcessionReportService::COUNTER => 'Concession at counter',
        FeeConcessionReportService::WAIVER_FEE => 'Waive off — fee',
        FeeConcessionReportService::WAIVER_FINE => 'Waive off — late fee',
        // Dues closed on "TC taken" (owner, 2026-11-19).
        FeeConcessionReportService::TC => 'Adjusted on TC',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly LookupCatalogue $lookups,
        private readonly FeeConcessionReportService $relief,
    ) {}

    /**
     * The receipts to list, oldest first, with everything a row needs loaded
     * up front - the student, the mode, who collected it, and the student's
     * enrolment for the receipt's session with its class and section.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<FeeReceipt>
     */
    public function query(array $filters): Builder
    {
        $filters = $this->normalise($filters);

        return $this->filtered($filters, $filters['include_cancelled'])
            ->with($this->receiptLoads())
            ->orderBy('receipt_date')
            ->orderBy('receipt_no')
            // A tie-breaker, so paging through the export never skips a row.
            ->orderBy('id');
    }

    /**
     * The issued receipts the filters leave, unordered and unloaded - for a
     * report that reads the same receipts another way (head-wise), so both
     * reports always count the same money.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<FeeReceipt>
     */
    public function issued(array $filters): Builder
    {
        return $this->filtered($this->normalise($filters), false);
    }

    /**
     * The filters as this report reads them (dates defaulted and the right
     * way round, blanks as no filter) - for a report that applies the same
     * filters to other receipts.
     *
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, include_cancelled: bool, show: string, search: ?string, student_id: ?int, company_id: ?int}
     */
    public function readFilters(array $filters): array
    {
        return $this->normalise($filters);
    }

    /**
     * The lines of the list - receipts, relief or both, as the Show filter
     * says - by the date the filters go by, a day's receipts before its relief. Only what identifies
     * a line is read here (its source, id and date), so the list pages in the
     * database; linesFor() turns a page of them into rows.
     *
     * @param  array<string, mixed>  $filters
     */
    public function lines(array $filters): QueryBuilder
    {
        $filters = $this->normalise($filters);
        $parts = [];

        $kinds = $this->listedRelief($filters);
        $byEntry = $filters['date_by'] === self::BY_ENTRY;
        $receiptDay = $byEntry ? 'DATE(fee_receipts.created_at)' : 'fee_receipts.receipt_date';
        $reliefDay = $byEntry ? 'DATE('.FeeConcessionReportService::ENTERED_AT.')' : 'fee_ledger_entries.value_date';

        if ($this->listsReceipts($filters)) {
            $parts[] = $this->onCard($this->filtered($filters, $filters['include_cancelled']), $filters)
                ->toBase()
                ->selectRaw("'R' AS line_source, fee_receipts.id AS line_id, {$receiptDay} AS line_date, 0 AS line_rank, fee_receipts.receipt_no AS line_key");
        }

        // Every kind is one query; only some are one each, so the rule of
        // what a kind is stays FeeConcessionReportService's.
        foreach ($kinds === array_keys(FeeConcessionReportService::KINDS) ? [null] : $kinds as $kind) {
            $parts[] = $this->relief->standing($this->reliefFilters($filters) + ['kind' => $kind])
                ->toBase()
                ->selectRaw("'L' AS line_source, fee_ledger_entries.id AS line_id, {$reliefDay} AS line_date, 1 AS line_rank, '' AS line_key");
        }

        $union = array_shift($parts);

        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        return DB::query()
            ->fromSub($union, 'report_lines')
            ->orderBy('line_date')
            ->orderBy('line_rank')
            ->orderBy('line_key')
            // Tie-breakers, so paging through the export never skips a line.
            ->orderBy('line_source')
            ->orderBy('line_id');
    }

    /**
     * A page of lines() as rows, in the same order, with what a row needs
     * read once for the page: the receipts with their student, mode and
     * collector; the relief through FeeConcessionReportService's own reading.
     *
     * @param  iterable<object>  $lines
     * @param  array<string, mixed>  $filters
     * @return list<array{source: string, key: string, id: int, type: string, type_label: string, relief: bool, date: Carbon, receipt_no: string, student_id: int, student: string, admission_no: string, class: string, head: string, instalment: string, mode: string, reference: string, fees: ?float, fine: ?float, advance: ?float, total: ?float, relief_amount: ?float, reason: string, by: string, status: ?string}>
     */
    public function linesFor(iterable $lines, array $filters): array
    {
        $lines = collect($lines);

        $receiptIds = $lines->where('line_source', 'R')->pluck('line_id')->map(fn ($id) => (int) $id)->values();
        $reliefIds = $lines->where('line_source', 'L')->pluck('line_id')->map(fn ($id) => (int) $id)->values();

        $receipts = $receiptIds->isEmpty() ? collect() : FeeReceipt::query()
            ->whereIn('fee_receipts.id', $receiptIds)
            ->with($this->receiptLoads())
            // The fee heads each receipt paid, so a previous year fees receipt reads as one.
            ->with('lines:id,fee_receipt_id,head_name')
            ->get()
            ->keyBy('id');

        $entries = $reliefIds->isEmpty() ? collect() : $this->relief
            ->query($this->reliefFilters($this->normalise($filters)))
            ->whereIn('fee_ledger_entries.id', $reliefIds)
            ->get();
        $reliefRows = $entries->isEmpty() ? [] : $this->relief->rowsFor($entries);

        $rows = [];

        foreach ($lines as $line) {
            $id = (int) $line->line_id;

            if ($line->line_source === 'R' && $receipts->has($id)) {
                /** @var FeeReceipt $receipt */
                $receipt = $receipts->get($id);
                $rows[] = $this->receiptLine($receipt);
            } elseif ($line->line_source === 'L' && isset($reliefRows[$id])) {
                $rows[] = $this->reliefLine($id, $reliefRows[$id]);
            }
        }

        // The student's board on every line (owner, 2026-12-06: this report shows it), read once for the page.
        $boards = Student::withTrashed()->whereIn('id', array_unique(array_column($rows, 'student_id')))->pluck('board_id', 'id');
        foreach ($rows as $i => $row) {
            $rows[$i]['board'] = $this->lookups->label($boards[$row['student_id']] ?? null) ?? '—';
        }

        return $rows;
    }

    /**
     * The totals under the list: of the receipts and the kinds of relief the
     * clicked card leaves on it. The figures above the list are not narrowed.
     *
     * @param  array<string, mixed>  $filters
     * @return array{receipts: bool, fees: float, fine: float, total: float, kinds: list<string>}
     */
    public function listTotals(array $filters): array
    {
        $filters = $this->normalise($filters);
        $sums = $this->onCard($this->filtered($filters, false), $filters)->toBase()
            ->selectRaw('COALESCE(SUM(total_amount), 0) AS total, COALESCE(SUM(fine_amount), 0) AS fine, COALESCE(SUM(advance_amount), 0) AS advance')
            ->first();
        $total = (float) ($sums->total ?? 0);
        $fine = (float) ($sums->fine ?? 0);

        return [
            'receipts' => $this->listsReceipts($filters),
            'fees' => Money::paise($total - $fine - (float) ($sums->advance ?? 0)),
            'fine' => Money::paise($fine),
            'total' => Money::paise($total),
            'kinds' => $this->listedRelief($filters),
        ];
    }

    /**
     * The figures above the list. Every total is over issued receipts only;
     * `cancelled` counts the cancelled ones in the same range, whether or not
     * they are being shown. Relief is not in here - see reliefSummary().
     *
     * @param  array<string, mixed>  $filters
     * @return array{receipts: int, total: float, fees: float, fine: float, advance: float, cancelled: int, by_mode: list<array{id: int, mode: string, count: int, total: float}>, by_class: list<array{id: int, class: string, count: int, total: float}>}
     */
    public function summary(array $filters): array
    {
        $filters = $this->normalise($filters);

        $totals = $this->filtered($filters, false)
            ->toBase()
            ->selectRaw('COUNT(*) AS receipts, COALESCE(SUM(total_amount), 0) AS total, COALESCE(SUM(fine_amount), 0) AS fine, COALESCE(SUM(advance_amount), 0) AS advance')
            ->first();

        $total = Money::paise((float) ($totals->total ?? 0));
        $fine = Money::paise((float) ($totals->fine ?? 0));
        $advance = Money::paise((float) ($totals->advance ?? 0));

        $cancelled = $this->filtered($filters, true)
            ->where('fee_receipts.status', FeeReceipt::CANCELLED)
            ->count();

        $byMode = $this->filtered($filters, false)
            ->toBase()
            ->select('mode_id')
            ->selectRaw('COUNT(*) AS receipts, SUM(total_amount) AS total')
            ->groupBy('mode_id')
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->mode_id,
                'mode' => $this->lookups->label((int) $row->mode_id) ?? '—',
                'count' => (int) $row->receipts,
                'total' => Money::paise((float) $row->total),
            ])
            // Biggest first; equal takings in the mode's name order.
            ->sort(fn (array $x, array $y) => [$y['total'], $x['mode']] <=> [$x['total'], $y['mode']])
            ->values()
            ->all();

        return [
            'receipts' => (int) ($totals->receipts ?? 0),
            'total' => $total,
            'fees' => Money::paise($total - $fine - $advance),
            'fine' => $fine,
            'advance' => $advance,
            'cancelled' => $cancelled,
            'by_mode' => $byMode,
            'by_class' => $this->byClass($filters),
        ];
    }

    /**
     * What was let off over the same days, for the same class and section -
     * never part of any collected figure. Concessions are the list's and the
     * counter's together; waive off is fees and late fees together.
     *
     * @param  array<string, mixed>  $filters
     * @return array{LIST: float, COUNTER: float, WAIVER_FEE: float, WAIVER_FINE: float, TC: float, concessions: float, waive_off: float, total: float, entries: int}
     */
    public function reliefSummary(array $filters): array
    {
        $summary = $this->relief->summary($this->reliefFilters($this->normalise($filters)));

        return [
            'LIST' => $summary['LIST'],
            'COUNTER' => $summary['COUNTER'],
            'WAIVER_FEE' => $summary['WAIVER_FEE'],
            'WAIVER_FINE' => $summary['WAIVER_FINE'],
            'TC' => $summary['TC'],
            'concessions' => Money::paise($summary['LIST'] + $summary['COUNTER']),
            'waive_off' => Money::paise($summary['WAIVER_FEE'] + $summary['WAIVER_FINE']),
            'total' => $summary['total'],
            'entries' => $summary['entries'],
        ];
    }

    /**
     * The Show filter as the service reads it, so a screen knows whether
     * receipts or relief are on the list.
     *
     * @param  array<string, mixed>  $filters
     */
    public function show(array $filters): string
    {
        return $this->normalise($filters)['show'];
    }

    /**
     * One receipt line of the report, the same on the screen and in the workbook.
     *
     * @return array{date: Carbon, receipt_no: string, student: string, admission_no: string, class: string, mode: string, reference: string, fees: float, fine: float, advance: float, total: float, collected_by: string, status: string}
     */
    public function row(FeeReceipt $receipt): array
    {
        $total = Money::paise((float) $receipt->total_amount);
        $fine = Money::paise((float) $receipt->fine_amount);
        $advance = Money::paise((float) $receipt->advance_amount);

        return [
            'date' => Carbon::parse($receipt->receipt_date),
            'receipt_no' => (string) $receipt->receipt_no,
            'student' => $receipt->student?->fullName() ?? '—',
            'admission_no' => (string) ($receipt->student?->admission_no ?? ''),
            'class' => $this->enrollmentOf($receipt)?->classLabel() ?? '—',
            'mode' => $receipt->mode?->name ?? '—',
            // The cheque's number and bank, and the school's account it went into.
            'reference' => collect([
                $receipt->instrument_no,
                $receipt->bank?->name,
                $receipt->depositAccount ? __('into :account', ['account' => $receipt->depositAccount->moneyLabel()]) : null,
            ])
                ->map(fn ($part) => trim((string) $part))
                ->filter()
                ->implode(', '),
            'fees' => Money::paise($total - $fine - $advance),
            'fine' => $fine,
            'advance' => $advance,
            'total' => $total,
            'collected_by' => (string) ($receipt->collectedBy?->name ?? ''),
            'status' => $receipt->isCancelled() ? FeeReceipt::CANCELLED : FeeReceipt::ISSUED,
        ];
    }

    /**
     * Every matching line as an Excel workbook - the whole range, not the
     * page on the screen - with the totals at the foot, then a Summary sheet
     * that keeps what was collected apart from what was let off.
     *
     * @param  array<string, mixed>  $filters
     */
    public function download(array $filters, string $fileName): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->writeWorkbook('php://output', $filters),
            $fileName,
            ['Content-Type' => Sheet::MIME],
        );
    }

    /** @param array<string, mixed> $filters */
    public function writeWorkbook(string $target, array $filters): void
    {
        Sheet::writeBook($target, [
            ['name' => __('Fee collection'), 'headings' => $this->headings(), 'rows' => $this->rows($filters), 'widths' => [2 => 22, 4 => 26, 17 => 36]],
            ['name' => __('Summary'), 'headings' => [__('Item'), __('Amount')], 'rows' => $this->summaryRows($filters), 'widths' => [1 => 44, 2 => 22]],
        ], letterhead: true);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            __('Date'), __('Type'), __('Receipt no'), __('Student'), __('Adm. no'), __('Board'), __('Class'),
            __('Fee head'), __('Instalment'), __('Mode'), __('Reference'),
            __('Fees'), __('Fine'), __('Advance'), __('Collected'), __('Relief (not cash)'),
            __('Reason'), __('Collected / given by'), __('Status'),
        ];
    }

    /**
     * The workbook's lines, in the order of headings(): one per receipt or
     * relief, read a chunk at a time so a year is never in memory at once,
     * then a blank line and the totals - the collected total over issued
     * receipts, and each kind of relief on a line of its own in the relief
     * column. The two are never added together.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, list<string|int|float|null>>
     */
    public function rows(array $filters): \Generator
    {
        $read = $this->normalise($filters);
        $kinds = $this->listedRelief($read);
        $sums = ['fees' => 0.0, 'fine' => 0.0, 'advance' => 0.0, 'total' => 0.0];
        $relief = array_fill_keys(array_keys(FeeConcessionReportService::KINDS), 0.0);

        // lazy(), not lazyById(): the lines come in date order, and paging by
        // id under another order skips lines.
        foreach ($this->lines($filters)->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            foreach ($this->linesFor($chunk, $filters) as $line) {
                if ($line['relief']) {
                    $relief[$line['type']] += (float) $line['relief_amount'];
                } elseif ($line['status'] === FeeReceipt::ISSUED) {
                    foreach ($sums as $key => $sum) {
                        $sums[$key] = $sum + (float) $line[$key];
                    }
                }

                yield [
                    $line['date']->format('d/m/Y'),
                    $line['type_label'],
                    $line['receipt_no'],
                    $line['student'],
                    $line['admission_no'],
                    $line['board'],
                    $line['class'],
                    $line['head'],
                    $line['instalment'],
                    $line['mode'],
                    $line['reference'],
                    $line['fees'],
                    $line['fine'],
                    $line['advance'],
                    $line['total'],
                    $line['relief_amount'],
                    $line['reason'],
                    $line['by'],
                    match ($line['status']) {
                        FeeReceipt::CANCELLED => __('Cancelled'),
                        FeeReceipt::ISSUED => __('Issued'),
                        default => '',
                    },
                ];
            }
        }

        yield [];

        if ($this->listsReceipts($read)) {
            yield [
                __('Total collected'), null, null, null, null, null, null, null, null, null, null,
                Money::paise($sums['fees']),
                Money::paise($sums['fine']),
                Money::paise($sums['advance']),
                Money::paise($sums['total']),
                null, null, null, null,
            ];
        }

        if ($kinds !== []) {
            foreach (array_intersect_key($relief, array_flip($kinds)) as $kind => $amount) {
                yield [__(self::TYPES[$kind]), null, null, null, null, null, null, null, null, null, null, null, null, null, null, Money::paise($amount), null, null, null];
            }

            yield [__('Total relief'), null, null, null, null, null, null, null, null, null, null, null, null, null, null, Money::paise(array_sum($relief)), null, null, null];
        }
    }

    /**
     * The Summary sheet: what was collected, then - apart - what was let off,
     * then what the two settled together, and the filters it was read under.
     *
     * @param  array<string, mixed>  $filters
     * @return list<list<string|int|float|null>>
     */
    public function summaryRows(array $filters): array
    {
        $show = $this->show($filters);
        $rows = [];
        $collected = $this->summary($filters);
        $relief = $show !== self::SHOW_RECEIPTS ? $this->reliefSummary($filters) : null;

        if ($show !== self::SHOW_RELIEF) {
            $rows[] = [__('Collected (money received)'), null];
            $rows[] = [__('Receipts'), $collected['receipts']];
            $rows[] = [__('Fees'), $collected['fees']];
            $rows[] = [__('Late fee'), $collected['fine']];
            $rows[] = [__('Advance held'), $collected['advance']];

            foreach ($collected['by_mode'] as $line) {
                $rows[] = [__('By :mode', ['mode' => $line['mode']]), $line['total']];
            }

            $rows[] = [__('Total collected'), $collected['total']];
            $rows[] = [];
        }

        if ($relief !== null) {
            $rows[] = [__('Relief (not money, never in the collected total)'), null];

            foreach (array_keys(FeeConcessionReportService::KINDS) as $kind) {
                $rows[] = [__(self::TYPES[$kind]), $relief[$kind]];
            }

            $rows[] = [__('Concessions'), $relief['concessions']];
            $rows[] = [__('Waive off'), $relief['waive_off']];
            $rows[] = [__('Total relief'), $relief['total']];
            $rows[] = [];

            if ($show === self::SHOW_BOTH) {
                $rows[] = [__('Fees settled (collected + relief)'), Money::paise($collected['total'] + $relief['total'])];
                $rows[] = [];
            }
        }

        $rows[] = [__('Filters'), $this->describe($filters)];

        return $rows;
    }

    /**
     * The filters in words, for the foot of the workbook:
     * "01/10/2026 to 31/10/2026 · Class V · Section A · Cash · Receipts and relief".
     *
     * @param  array<string, mixed>  $filters
     */
    public function describe(array $filters): string
    {
        $filters = $this->normalise($filters);
        $parts = [Carbon::parse($filters['from'])->format('d/m/Y').' '.__('to').' '.Carbon::parse($filters['to'])->format('d/m/Y')];

        if ($filters['class_id'] !== null) {
            $parts[] = (string) SchoolClass::query()->whereKey($filters['class_id'])->value('name');
        }

        if ($filters['section_id'] !== null) {
            $parts[] = __('Section :name', ['name' => Section::query()->whereKey($filters['section_id'])->value('name')]);
        }

        if ($filters['mode_code'] !== null) {
            $modeId = $this->lookups->find('payment_mode', $filters['mode_code']);
            $parts[] = ($modeId !== null ? $this->lookups->label($modeId) : null) ?? $filters['mode_code'];
        }

        if ($filters['search'] !== null) {
            $parts[] = __('Search ":term"', ['term' => $filters['search']]);
        }

        if ($filters['company_id'] !== null) {
            $parts[] = app(FeeCompanyService::class)->nameOf($filters['company_id']);
        }

        $parts[] = $filters['card'] !== null ? $this->cardLabel($filters['card']) : __(self::SHOWS[$filters['show']]);

        return implode(' · ', array_filter($parts, fn ($part) => trim((string) $part) !== ''));
    }

    /** The clicked card's name: "Late fee", "Cash", "V". */
    public function cardLabel(string $card): string
    {
        if (! preg_match(self::LINE_CARD, $card, $m)) {
            return __(self::CARDS[$card]['label']);
        }

        return (string) (($m[1] === 'mode'
            ? $this->lookups->label((int) $m[2])
            : SchoolClass::query()->whereKey((int) $m[2])->value('code')) ?? '—');
    }

    /**
     * The card as the page may pick it under this Show filter, else ''.
     * Relief's cards are not on the page when only receipts are shown, and
     * Fees settled and the By mode / By class lines only when receipts are.
     */
    public static function validCard(string $card, string $show): string
    {
        $known = self::knowsCard($card) ? self::card($card) : null;

        if ($known === null
            || ($show === self::SHOW_RECEIPTS && $known['relief'] !== [])
            || ($show === self::SHOW_RELIEF && ($card === 'settled' || str_contains($card, ':')))) {
            return '';
        }

        return $card;
    }

    /** Whether the report has this card: one of CARDS, or a line of By mode or By class. */
    public static function knowsCard(string $card): bool
    {
        return array_key_exists($card, self::CARDS) || preg_match(self::LINE_CARD, $card) === 1;
    }

    /**
     * What a card leaves on the list: a line of By mode or By class, receipts only.
     *
     * @return array{receipts: ?string, relief: ?list<string>}
     */
    public static function card(string $card): array
    {
        return self::CARDS[$card] ?? ['receipts' => '*', 'relief' => []];
    }

    // -------------------------------------------------------------- internal

    /**
     * The filters with every key present: this month when no dates are given,
     * the dates the right way round, blanks read as "no filter".
     *
     * @param  array<string, mixed>  $filters
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, include_cancelled: bool, show: string, search: ?string, student_id: ?int, company_id: ?int, card: ?string}
     */
    private function normalise(array $filters): array
    {
        $from = filled($filters['from'] ?? null)
            ? Carbon::parse((string) $filters['from'])->toDateString()
            : now()->startOfMonth()->toDateString();
        $to = filled($filters['to'] ?? null)
            ? Carbon::parse((string) $filters['to'])->toDateString()
            : now()->endOfMonth()->toDateString();

        // Somebody who picks 30/04 to 01/04 means April, not nothing.
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $show = (string) ($filters['show'] ?? '');

        return [
            'from' => $from,
            'to' => $to,
            // The payment's own day unless the entry day is asked for.
            'date_by' => ($filters['date_by'] ?? null) === self::BY_ENTRY ? self::BY_ENTRY : self::BY_PAYMENT,
            'class_id' => filled($filters['class_id'] ?? null) ? (int) $filters['class_id'] : null,
            'section_id' => filled($filters['section_id'] ?? null) ? (int) $filters['section_id'] : null,
            'mode_code' => filled($filters['mode_code'] ?? null) ? strtoupper((string) $filters['mode_code']) : null,
            'include_cancelled' => (bool) ($filters['include_cancelled'] ?? false),
            // Anything it does not know shows both, as the screen opens.
            'show' => array_key_exists($show, self::SHOWS) ? $show : self::SHOW_BOTH,
            // A student's name or admission number; blank is everybody.
            'search' => trim((string) ($filters['search'] ?? '')) ?: null,
            // One student (the app's drill to a student's own collection).
            'student_id' => filled($filters['student_id'] ?? null) ? (int) $filters['student_id'] : null,
            // The "School" filter (multi-company plan §4.4): an active
            // accounts company, else everybody.
            'company_id' => app(FeeCompanyService::class)->validFilter($filters['company_id'] ?? null),
            // The card clicked; one the school does not have is none.
            'card' => self::knowsCard((string) ($filters['card'] ?? '')) ? (string) $filters['card'] : null,
        ];
    }

    /** Whether receipts are on the list: the clicked card says, else the Show filter. */
    private function listsReceipts(array $filters): bool
    {
        return $filters['card'] !== null
            ? self::card($filters['card'])['receipts'] !== null
            : $filters['show'] !== self::SHOW_RELIEF;
    }

    /** @return list<string> the kinds of relief on the list */
    private function listedRelief(array $filters): array
    {
        $all = array_keys(FeeConcessionReportService::KINDS);

        if ($filters['card'] !== null) {
            return self::card($filters['card'])['relief'] ?? $all;
        }

        return $filters['show'] !== self::SHOW_RECEIPTS ? $all : [];
    }

    /**
     * Only the receipts the clicked card counts: Late fee, those with a late
     * fee in them.
     *
     * @param  Builder<FeeReceipt>  $query
     * @return Builder<FeeReceipt>
     */
    private function onCard(Builder $query, array $filters): Builder
    {
        if ($filters['card'] !== null && preg_match(self::LINE_CARD, $filters['card'], $m)) {
            $id = (int) $m[2];

            if ($m[1] === 'mode') {
                return $id === 0 ? $query->whereNull('fee_receipts.mode_id') : $query->where('fee_receipts.mode_id', $id);
            }

            // Read as byClass() reads it; 0 is a student without a class.
            return $query->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('enrollments')
                ->whereColumn('enrollments.student_id', 'fee_receipts.student_id')
                ->whereColumn('enrollments.academic_session_id', 'fee_receipts.academic_session_id')
                ->when($id === 0, fn ($e) => $e->whereNotNull('enrollments.school_class_id'), fn ($e) => $e->where('enrollments.school_class_id', $id)), 'and', $id === 0);
        }

        return match ($filters['card'] !== null ? self::CARDS[$filters['card']]['receipts'] : '*') {
            'fees' => $query->whereRaw('COALESCE(fee_receipts.total_amount, 0) - COALESCE(fee_receipts.fine_amount, 0) - COALESCE(fee_receipts.advance_amount, 0) > 0'),
            'fine' => $query->where('fee_receipts.fine_amount', '>', 0),
            'advance' => $query->where('fee_receipts.advance_amount', '>', 0),
            default => $query,
        };
    }

    /**
     * The collection filters the relief takes: the days, the class, the
     * section. Mode and cancelled are about receipts only.
     *
     * @param  array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, include_cancelled: bool, show: string, search: ?string, student_id: ?int, company_id: ?int}  $filters
     * @return array{from: string, to: string, class_id: ?int, section_id: ?int, search: ?string, student_id: ?int, company_id: ?int}
     */
    private function reliefFilters(array $filters): array
    {
        return [
            'from' => $filters['from'],
            'to' => $filters['to'],
            'date_by' => $filters['date_by'],
            'class_id' => $filters['class_id'],
            'section_id' => $filters['section_id'],
            'search' => $filters['search'],
            'student_id' => $filters['student_id'],
            'company_id' => $filters['company_id'],
        ];
    }

    /**
     * The receipts the filters leave, with no ordering or loading - the one
     * place the filters are applied, so the list, the totals and the workbook
     * always agree.
     *
     * @param  array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, include_cancelled: bool, show: string, search: ?string, student_id: ?int, company_id: ?int}  $filters
     * @return Builder<FeeReceipt>
     */
    private function filtered(array $filters, bool $withCancelled): Builder
    {
        $query = FeeReceipt::query()
            ->where('fee_receipts.academic_session_id', $this->context->sessionId());

        $filters['date_by'] === self::BY_ENTRY
            ? $query->whereBetween('fee_receipts.created_at', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            : $query->whereBetween('fee_receipts.receipt_date', [$filters['from'], $filters['to']]);

        if (! $withCancelled) {
            $query->where('fee_receipts.status', FeeReceipt::ISSUED);
        }

        if ($filters['mode_code'] !== null) {
            // A mode the school does not have matches nothing, rather than
            // quietly dropping the filter and showing every mode.
            $modeId = $this->lookups->find('payment_mode', $filters['mode_code']);
            $modeId === null
                ? $query->whereRaw('1 = 0')
                : $query->where('fee_receipts.mode_id', $modeId);
        }

        if ($filters['class_id'] !== null || $filters['section_id'] !== null) {
            $query->whereExists(function (QueryBuilder $enrolment) use ($filters) {
                $enrolment->selectRaw('1')
                    ->from('enrollments')
                    ->whereColumn('enrollments.student_id', 'fee_receipts.student_id')
                    ->whereColumn('enrollments.academic_session_id', 'fee_receipts.academic_session_id')
                    ->when($filters['class_id'] !== null, fn ($q) => $q->where('enrollments.school_class_id', $filters['class_id']))
                    ->when($filters['section_id'] !== null, fn ($q) => $q->where('enrollments.section_id', $filters['section_id']));
            });
        }

        // The same student search as Concessions and waivers (Student::search).
        if ($filters['search'] !== null) {
            $query->whereIn('fee_receipts.student_id', Student::query()->search($filters['search'])->select('id'));
        }

        // One student: the app's drill down to a student's own collection.
        if ($filters['student_id'] !== null) {
            $query->where('fee_receipts.student_id', $filters['student_id']);
        }

        // The student's school (accounts company) - never the board.
        if ($filters['company_id'] !== null) {
            app(FeeCompanyService::class)->constrainStudents($query, 'fee_receipts.student_id', [$filters['company_id']]);
        }

        return $query;
    }

    /** @return array<int|string, mixed> what a receipt row reads, loaded up front */
    private function receiptLoads(): array
    {
        $sessionId = $this->context->sessionId();

        return [
            'student' => fn ($q) => $q->with([
                // Only the one enrolment the report reads - the receipt's
                // session is the current one (filtered()).
                'enrollments' => fn ($e) => $e->where('academic_session_id', $sessionId)
                    ->with(['schoolClass', 'section']),
            ]),
            'mode',
            'bank',
            'depositAccount',
            'collectedBy',
        ];
    }

    /**
     * A receipt as a line of the combined list.
     *
     * @return array{source: string, key: string, id: int, type: string, type_label: string, relief: bool, date: Carbon, receipt_no: string, student_id: int, student: string, admission_no: string, class: string, head: string, instalment: string, mode: string, reference: string, fees: ?float, fine: ?float, advance: ?float, total: ?float, relief_amount: ?float, reason: string, by: string, status: ?string}
     */
    private function receiptLine(FeeReceipt $receipt): array
    {
        $row = $this->row($receipt);

        return [
            'source' => 'receipt',
            'key' => 'r-'.$receipt->id,
            'id' => (int) $receipt->id,
            'type' => self::RECEIPT,
            'type_label' => __(self::TYPES[self::RECEIPT]),
            'relief' => false,
            'date' => $row['date'],
            'receipt_no' => $row['receipt_no'],
            'student_id' => (int) $receipt->student_id,
            'student' => $row['student'],
            'admission_no' => $row['admission_no'],
            'class' => $row['class'],
            // The heads the receipt paid, as printed on it ("Tuition Fee, Previous year pending fees").
            'head' => $receipt->relationLoaded('lines') ? $receipt->lines->pluck('head_name')->map(fn ($name) => trim((string) $name))->filter()->unique()->implode(', ') : '',
            'instalment' => '',
            'mode' => $row['mode'],
            'reference' => $row['reference'],
            // The payment itself, for the transactions report.
            'txn_no' => trim((string) $receipt->instrument_no),
            'bank' => (string) ($receipt->bank?->name ?? ''),
            'account' => $receipt->depositAccount ? $receipt->depositAccount->moneyLabel() : '',
            'fees' => $row['fees'],
            'fine' => $row['fine'],
            'advance' => $row['advance'],
            'total' => $row['total'],
            'relief_amount' => null,
            'reason' => '',
            'by' => $row['collected_by'],
            // When it was typed in; the receipt may be dated another day.
            'at' => $receipt->created_at,
            'status' => $row['status'],
        ];
    }

    /**
     * A concession or waive off as a line of the combined list - no receipt,
     * no mode, no money; its amount sits in the relief column only.
     *
     * @param  array{date: Carbon, student_id: int, student: string, admission_no: string, class: string, head: string, instalment: string, kind: string, kind_label: string, amount: float, reason: string, given_by: string, approved_by: string, reversed: bool}  $row
     * @return array{source: string, key: string, id: int, type: string, type_label: string, relief: bool, date: Carbon, receipt_no: string, student_id: int, student: string, admission_no: string, class: string, head: string, instalment: string, mode: string, reference: string, fees: ?float, fine: ?float, advance: ?float, total: ?float, relief_amount: ?float, reason: string, by: string, status: ?string}
     */
    private function reliefLine(int $id, array $row): array
    {
        return [
            'source' => 'relief',
            'key' => 'l-'.$id,
            'id' => $id,
            'type' => $row['kind'],
            'type_label' => __(self::TYPES[$row['kind']]),
            'relief' => true,
            'date' => $row['date'],
            'receipt_no' => '',
            'student_id' => $row['student_id'],
            'student' => $row['student'],
            'admission_no' => $row['admission_no'],
            'class' => $row['class'],
            'head' => $row['head'],
            'instalment' => $row['instalment'],
            'mode' => '—',
            'reference' => '',
            'txn_no' => '',
            'bank' => '',
            'account' => '',
            'fees' => null,
            'fine' => null,
            'advance' => null,
            'total' => null,
            'relief_amount' => $row['amount'],
            'reason' => $row['reason'],
            'by' => $row['given_by'],
            'at' => $row['given_at'] ?? null,
            'status' => null,
        ];
    }

    /**
     * Issued takings by class, in the school's class order. A receipt for a
     * student with no enrolment that session is counted under "—" rather than
     * dropped, so the classes always add up to the total.
     *
     * @param  array{from: string, to: string, class_id: ?int, section_id: ?int, mode_code: ?string, include_cancelled: bool, show: string, search: ?string, student_id: ?int, company_id: ?int}  $filters
     * @return list<array{id: int, class: string, count: int, total: float}>
     */
    private function byClass(array $filters): array
    {
        return $this->filtered($filters, false)
            ->toBase()
            ->leftJoin('enrollments', function ($join) {
                $join->on('enrollments.student_id', '=', 'fee_receipts.student_id')
                    ->on('enrollments.academic_session_id', '=', 'fee_receipts.academic_session_id');
            })
            ->leftJoin('school_classes', 'school_classes.id', '=', 'enrollments.school_class_id')
            ->select('school_classes.id', 'school_classes.code', 'school_classes.sequence')
            ->selectRaw('COUNT(*) AS receipts, SUM(fee_receipts.total_amount) AS total')
            ->groupBy('school_classes.id', 'school_classes.code', 'school_classes.sequence')
            // Students without a class last.
            ->orderByRaw('school_classes.id IS NULL, school_classes.sequence, school_classes.code')
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'class' => $row->code !== null ? (string) $row->code : '—',
                'count' => (int) $row->receipts,
                'total' => Money::paise((float) $row->total),
            ])
            ->values()
            ->all();
    }

    /**
     * The student's enrolment in the receipt's session - from what query()
     * loaded when it can, from the database for a receipt fetched elsewhere.
     */
    private function enrollmentOf(FeeReceipt $receipt): ?Enrollment
    {
        $student = $receipt->student;

        if ($student === null) {
            return null;
        }

        if ($student->relationLoaded('enrollments')) {
            /** @var Enrollment|null */
            return $student->enrollments->firstWhere('academic_session_id', $receipt->academic_session_id);
        }

        return $student->enrollments()
            ->where('academic_session_id', $receipt->academic_session_id)
            ->with(['schoolClass', 'section'])
            ->first();
    }
}
