<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeeReceipt;
use App\Models\FeeReceiptLine;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reports -> Fee dues report and Fee defaulters report (owner, 2026-12-03):
 * every unpaid instalment of the session, or only those past their due date.
 *
 * Read-only, on the same rule as Fee dues (FeeReportService): open bill lines
 * with a posted balance above zero, late when the due date has passed. The
 * screens must always agree. The Excel files read the same lines.
 *
 * Filters: ['from' => ?Y-m-d, 'to' => ?Y-m-d (due dates, null for no limit),
 *  'class_id', 'section_id', 'search', 'company_id', 'ids' (only these bill lines)]
 */
class FeeDuesReportService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeReportService $reports,
        private readonly FeeCompanyService $companies,
    ) {}

    /**
     * One row per unpaid instalment, in class order, then name, then due date.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function lines(array $filters, bool $lateOnly = false): Collection
    {
        $sessionId = $this->context->sessionId();
        $today = today();
        // Defaulted by the school's setting (FeeDefaulterRuleService).
        $lateBefore = app(FeeDefaulterRuleService::class)->lateBefore($today);

        $query = FeeDemand::query()
            ->where('academic_session_id', $sessionId)
            ->open()
            ->whereIn('student_id', Student::query()->when(filled($filters['search'] ?? null), fn ($q) => $q->search(trim($filters['search'])))->select('id'))
            ->when(isset($filters['ids']), fn ($q) => $q->whereKey($filters['ids']))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('due_date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('due_date', '<=', $to))
            ->when($filters['class_id'] ?? null, fn ($q, $class) => $q->whereIn('student_id', Enrollment::query()
                ->where('academic_session_id', $sessionId)
                ->where('school_class_id', $class)
                ->when($filters['section_id'] ?? null, fn ($e, $section) => $e->where('section_id', $section))
                ->select('student_id')))
            ->when($lateOnly, fn ($q) => $q->where('due_date', '<', $lateBefore->toDateString()))
            ->withSum('entries as balance', 'amount')
            ->with('head');

        if ($company = $this->companies->validFilter($filters['company_id'] ?? null)) {
            $this->companies->constrainStudents($query, 'fee_demands.student_id', [$company]);
        }

        $demands = $query->get()->filter(fn (FeeDemand $d) => (float) $d->balance > 0.004)->values();

        $fines = $this->finesOwing($demands);
        $students = collect();
        $places = collect();

        foreach ($demands->pluck('student_id')->unique()->chunk(500) as $ids) {
            $students = $students->union(Student::query()->whereIn('id', $ids)->get()->keyBy('id'));
            $places = $places->union(Enrollment::query()->where('academic_session_id', $sessionId)
                ->whereIn('student_id', $ids)->with(['schoolClass', 'section'])->get()->keyBy('student_id'));
        }

        return $demands->map(function (FeeDemand $d) use ($fines, $students, $places, $today, $lateBefore) {
            $student = $students[$d->student_id];
            $place = $places->get($d->student_id);
            $balance = Money::paise((float) $d->balance);
            $fine = $fines[(int) $d->id] ?? 0.0;
            $days = max(0, (int) $d->due_date->copy()->startOfDay()->diffInDays($today, false));

            return [
                'id' => (int) $d->id,
                'student_id' => (int) $d->student_id,
                'student' => $student,
                'name' => $student->fullName(),
                'admission_no' => (string) $student->admission_no,
                // Shown on Fee dues and Fee defaulters (owner, 2026-12-06).
                'board' => $student->lookupLabel('board_code') ?? '—',
                'class_id' => (int) $place?->school_class_id,
                'class' => $place?->schoolClass?->name ?? '—',
                'section' => $place?->section?->name ?? '',
                'sequence' => $place?->schoolClass?->sequence ?? PHP_INT_MAX,
                'head_id' => (int) $d->fee_head_id,
                'head' => $d->head?->name ?? __('Fee'),
                'instalment' => $d->instalmentLabel(),
                'due_date' => $d->due_date,
                'days' => $days,
                // On the defaulter list. Past due but not yet defaulted
                // (inside the days the setting allows) is not late.
                'late' => $d->due_date->copy()->startOfDay()->lt($lateBefore),
                'past_due' => $days > 0,
                'fees' => Money::paise($balance - $fine),
                'fine' => $fine,
                'balance' => $balance,
            ];
        })->sort(fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']
            ?: strnatcasecmp($a['section'], $b['section'])
            ?: strnatcasecmp($a['name'], $b['name'])
            ?: $a['student_id'] <=> $b['student_id']
            ?: $a['due_date'] <=> $b['due_date']
            ?: $a['id'] <=> $b['id'])->values();
    }

    /**
     * The students to chase: late lines only, one row a student.
     *
     * @param  Collection<int, array<string, mixed>>  $lines  from lines()
     * @return Collection<int, array<string, mixed>>
     */
    public function defaulters(Collection $lines): Collection
    {
        return $lines->where('late', true)->groupBy('student_id')->map(function (Collection $own) {
            $oldest = $own->sortByDesc('days')->first();

            return [
                ...array_intersect_key($oldest, array_flip(['student_id', 'student', 'name', 'admission_no', 'board', 'class', 'section', 'sequence'])),
                'oldest_due' => $oldest['due_date'],
                'days' => $oldest['days'],
                'bucket' => $this->bucket($oldest['days']),
                'fees' => Money::paise((float) $own->sum('fees')),
                'fine' => Money::paise((float) $own->sum('fine')),
                'balance' => Money::paise((float) $own->sum('balance')),
            ];
        })->values();
    }

    /**
     * Students with a fee past its due date - the Fee defaulters report's own
     * rule, without the amounts, so it is quick.
     *
     * @return list<int>
     */
    public function defaulterIds(): array
    {
        return FeeDemand::query()
            ->where('academic_session_id', $this->context->sessionId())
            ->open()
            ->where('due_date', '<', app(FeeDefaulterRuleService::class)->lateBefore()->toDateString())
            ->withSum('entries as balance', 'amount')
            ->get()
            ->filter(fn (FeeDemand $d) => (float) $d->balance > 0.004)
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * The figures over the lists: always of every filtered line, whatever
     * card is picked.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @param  Collection<int, array<string, mixed>>  $defaulters
     * @return array<string, mixed>
     */
    public function summary(Collection $lines, Collection $defaulters): array
    {
        $group = fn (string $key) => $lines->groupBy($key.'_id')->map(fn (Collection $of, $id) => [
            'id' => (int) $id,
            'name' => (string) $of->first()[$key],
            'students' => $of->pluck('student_id')->unique()->count(),
            'total' => Money::paise((float) $of->sum('balance')),
        ])->values()->all();

        return [
            ...$this->totals($lines),
            'students' => $lines->pluck('student_id')->unique()->count(),
            'upcoming' => Money::paise((float) $lines->where('late', false)->sum('balance')),
            'late' => Money::paise((float) $defaulters->sum('balance')),
            'defaulters' => $defaulters->count(),
            'aging' => $this->reports->aging($defaulters),
            'by_head' => $group('head'),
            'by_class' => $group('class'),
        ];
    }

    /** The cards that narrow the list on Fee dues; beside them "head:ID" and "class:ID", a line of By fee head or By class. */
    public const CARDS = ['fees', 'fine', 'upcoming'];

    /**
     * The card as the page may pick it, else '': one of CARDS (on Defaulters
     * Fees, Late fee and a band of FeeReportService::BUCKETS instead), or a
     * line of By fee head or By class.
     */
    public function validCard(string $card, bool $lateOnly): string
    {
        $cards = $lateOnly ? ['fees', 'fine', ...array_keys(FeeReportService::BUCKETS)] : self::CARDS;

        return preg_match('/^(head|class):\d+$/', $card) || in_array($card, $cards, true) ? $card : '';
    }

    /**
     * The lines a picked card leaves on the list (the figures above it are
     * never narrowed). A band is the student's oldest due, as on its card:
     * all their late lines.
     *
     * @param  Collection<int, array<string, mixed>>  $lines  from lines()
     * @param  Collection<int, array<string, mixed>>  $defaulters  from defaulters()
     * @return Collection<int, array<string, mixed>>
     */
    public function listed(Collection $lines, Collection $defaulters, string $card): Collection
    {
        if (str_contains($card, ':')) {
            [$by, $id] = explode(':', $card);

            return $lines->where($by.'_id', (int) $id)->values();
        }

        return match ($card) {
            'fees' => $lines->filter(fn (array $l) => $l['fees'] > 0.004)->values(),
            'fine' => $lines->filter(fn (array $l) => $l['fine'] > 0.004)->values(),
            'upcoming' => $lines->where('late', false)->values(),
            '' => $lines,
            default => $lines->whereIn('student_id', $defaulters->where('bucket', $card)->pluck('student_id'))->values(),
        };
    }

    /**
     * The picked card's name: "Fees", "Late 31-60 days", or the fee head's
     * or class's own name for a line of By fee head or By class.
     *
     * @param  Collection<int, array<string, mixed>>  $listed  from listed()
     */
    public function cardLabel(string $card, Collection $listed): ?string
    {
        return match (true) {
            $card === '' => null,
            str_contains($card, ':') => (string) ($listed->first()[explode(':', $card)[0]] ?? __('Nothing')),
            default => ['fees' => __('Fees'), 'fine' => __('Late fee'), 'upcoming' => __('Not due yet')][$card] ?? __('Late :band days', ['band' => $card]),
        };
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows  lines or defaulters
     * @return array{fees: float, fine: float, balance: float}
     */
    public function totals(Collection $rows): array
    {
        return [
            'fees' => Money::paise((float) $rows->sum('fees')),
            'fine' => Money::paise((float) $rows->sum('fine')),
            'balance' => Money::paise((float) $rows->sum('balance')),
        ];
    }

    /** @param array<string, mixed> $filters */
    public function download(array $filters, bool $lateOnly = false): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->writeWorkbook('php://output', $filters, $lateOnly),
            ($lateOnly ? 'fee-defaulters-' : 'fee-dues-').today()->format('Y-m-d').'.xlsx',
            ['Content-Type' => Sheet::MIME],
        );
    }

    /**
     * download() narrowed to the card picked on the page (listed()): the
     * list sheet holds only that card's lines, its total adds up to them,
     * and its first row names the card. '' is the whole list, as download().
     *
     * @param  array<string, mixed>  $filters
     */
    public function downloadPicked(array $filters, bool $lateOnly, string $card): StreamedResponse
    {
        $card = $this->validCard($card, $lateOnly);

        return response()->streamDownload(
            fn () => $this->writeBook('php://output', $filters, $lateOnly, $card),
            ($lateOnly ? 'fee-defaulters-' : 'fee-dues-').($card !== '' ? str_replace(':', '-', $card).'-' : '').today()->format('Y-m-d').'.xlsx',
            ['Content-Type' => Sheet::MIME],
        );
    }

    /**
     * The list, then its Summary.
     *
     * @param  array<string, mixed>  $filters
     */
    public function writeWorkbook(string $target, array $filters, bool $lateOnly = false): void
    {
        $this->writeBook($target, $filters, $lateOnly, '');
    }

    /**
     * writeWorkbook(), its list sheet narrowed to a picked card ('' for all).
     * The Summary sheet is the whole filtered list either way, as the cards.
     *
     * @param  array<string, mixed>  $filters
     */
    private function writeBook(string $target, array $filters, bool $lateOnly, string $card): void
    {
        $lines = $this->lines($filters, $lateOnly);
        $defaulters = $this->defaulters($lines);
        $summary = $this->summary($lines, $defaulters);
        $listed = $card !== '' ? $this->listed($lines, $defaulters, $card) : $lines;
        $total = fn (array $of) => [__('Total'), '', '', '', '', '', '', '', '', '', '', $of['fees'], $of['fine'], $of['balance']];
        $who = fn (array $r) => [$r['name'], $r['admission_no'], $r['board'], $r['student']->isRte() ? __('Yes') : __('No'), $r['class'], $r['section']];

        $rows = fn (Collection $of, array $totals) => $of->map(fn (array $l) => [
            ...$who($l), $l['head'], $l['instalment'],
            $l['due_date']->format('d/m/Y'), $l['late'] ? __('Late') : ($l['past_due'] ? __('Due, not late yet') : __('Not due yet')), $l['days'],
            $l['fees'], $l['fine'], $l['balance'],
        ])->push([], $total($totals))->values()->all();

        $sumRows = $lateOnly
            ? [[__('Late amount'), $summary['students'], $summary['balance']]]
            : [[__('Total dues'), $summary['students'], $summary['balance']], [__('Late'), $summary['defaulters'], $summary['late']], [__('Not due yet'), '', $summary['upcoming']]];
        foreach ($lateOnly ? $summary['aging'] : [] as $band => $of) {
            $sumRows[] = [__('Late :band days', ['band' => $band]), $of['count'], $of['total']];
        }
        foreach (['by_head' => __('By fee head'), 'by_class' => __('By class')] as $key => $title) {
            array_push($sumRows, [], [$title], ...array_map(fn (array $r) => [$r['name'], $r['students'], $r['total']], $summary[$key]));
        }

        $headings = [__('Student'), __('Adm. no'), __('Board'), __('RTE'), __('Class'), __('Section'), __('Fee head'), __('Instalment'), __('Due date'), __('Status'), __('Days late'), __('Fees'), __('Late fee'), __('Balance')];
        $widths = [1 => 28, 7 => 22, 8 => 22];

        Sheet::writeBook($target, [
            ['name' => $lateOnly ? __('Defaulters') : __('Fee dues'), 'headings' => $headings, 'rows' => $card !== ''
                ? [[__('Showing: :card', ['card' => $this->cardLabel($card, $listed)])], [], ...$rows($listed, $this->totals($listed))]
                : $rows($lines, $summary), 'widths' => $widths],
            ['name' => __('Summary'), 'headings' => [__('Item'), __('Students'), __('Amount')], 'rows' => $sumRows, 'widths' => [1 => 36, 3 => 20]],
        ], letterhead: true);
    }

    private function bucket(int $days): string
    {
        foreach (FeeReportService::BUCKETS as $name => [$from, $to]) {
            if ($days >= $from && $days <= $to) {
                return $name;
            }
        }

        return (string) array_key_first(FeeReportService::BUCKETS);
    }

    /**
     * The late fee still owed on each line - FeeCalculationService's
     * fine_owing (charged, less waived, less paid, never above the balance),
     * read for the whole list at once.
     *
     * @param  Collection<int, FeeDemand>  $demands
     * @return array<int, float>
     */
    private function finesOwing(Collection $demands): array
    {
        $out = [];

        foreach ($demands->chunk(500) as $chunk) {
            $ids = $chunk->pluck('id')->all();

            $standing = fn (string $type) => FeeLedgerEntry::query()
                ->whereIn('fee_demand_id', $ids)
                ->where('type', $type)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('fee_ledger_entries as rev')->whereColumn('rev.reversal_of_id', 'fee_ledger_entries.id'))
                ->groupBy('fee_demand_id')
                ->selectRaw('fee_demand_id, SUM(amount) as total');

            $charged = $standing(FeeLedgerEntry::FINE)->toBase()->pluck('total', 'fee_demand_id');
            $waived = $standing(FeeLedgerEntry::WAIVER)->where('reason', 'like', FeeCalculationService::FINE_WAIVED.'%')->toBase()->pluck('total', 'fee_demand_id');
            $paid = FeeReceiptLine::query()->whereIn('fee_demand_id', $ids)
                ->whereHas('receipt', fn ($q) => $q->where('status', FeeReceipt::ISSUED))
                ->groupBy('fee_demand_id')->selectRaw('fee_demand_id, SUM(fine_amount) as total')
                ->toBase()->pluck('total', 'fee_demand_id');

            foreach ($chunk as $d) {
                $fine = (float) ($charged[$d->id] ?? 0);
                $off = min($fine, abs((float) ($waived[$d->id] ?? 0)));
                $took = min((float) ($paid[$d->id] ?? 0), max(0.0, $fine - $off));
                $out[(int) $d->id] = Money::paise(max(0.0, min((float) $d->balance, $fine - $off - $took)));
            }
        }

        return $out;
    }
}
