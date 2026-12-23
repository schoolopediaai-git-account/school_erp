<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeChart;
use App\Models\FeeChartHead;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlanInstalment;
use App\Models\FeePreviousYearDue;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The workbook a school fills with the fees it took before this ERP - built
 * from its own fee setup (owner, 2026-11-06: "fees setup ka structure hoga
 * uske basis pe ... excel format erp generate kardega with some sample data").
 *
 * Five sheets:
 *   - How to fill: the rules, in short lines.
 *   - Fee Payments: the headings only. The one sheet the import reads
 *     (FeePaymentImportService), so nothing typed elsewhere comes in.
 *   - Sample: example rows in this school's own fee names and instalments -
 *     a full payment, a part payment with a fine, a one-time fee and
 *     previous year fees. Their admission
 *     numbers are SAMPLE-1, SAMPLE-2..., which no student has, so a sample
 *     row copied by mistake is left out, never paid on a real child.
 *   - Fee types: every Fee Category / Fees Type pair the import knows this
 *     session, from the fee heads and their plans' instalments.
 *   - Students: this session's students, to copy the admission number and
 *     name from, and whether fees are given to them yet.
 */
class FeePaymentTemplateService
{
    public const SHEET = 'Fee Payments';

    /**
     * The headings of the sheet, in the order the template has them - the
     * school's own "fee payments" sheet (owner, 2026-11-16). The import still
     * reads a Concession or Discount column when a sheet has one.
     */
    public const HEADINGS = ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Mode', 'Remarks'];

    public const PREVIOUS_YEAR = 'Previous Year Fee';

    /** Each student's own transport fee, entered from these rows (FeePaymentImportService::addTransportFees). */
    public const TRANSPORT = 'Transport Fee';

    public function __construct(
        private readonly LookupCatalogue $lookups,
        private readonly PreviousYearDuesService $dues,
    ) {}

    public function download(AcademicSession $session): StreamedResponse
    {
        $name = sprintf('fee-payments-%s.xlsx', preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $session->name));

        return response()->streamDownload(fn () => $this->write('php://output', $session), $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function write(string $target, AcademicSession $session): void
    {
        $types = $this->types($session);
        $previous = $this->dues->previousSession()?->name ?? $this->yearBefore((string) $session->name);
        $modes = array_values($this->lookups->options('payment_mode'));

        Sheet::writeBook($target, [
            [
                'name' => 'How to fill',
                'headings' => [__('How to fill the Fee Payments sheet')],
                'rows' => array_map(fn (string $line) => [$line], $this->howTo($session, $previous, $modes)),
                'widths' => [1 => 140],
            ],
            ['name' => self::SHEET, 'headings' => self::HEADINGS, 'rows' => [], 'widths' => [2 => 26, 5 => 22, 6 => 30, 10 => 40]],
            [
                'name' => 'Sample',
                'headings' => self::HEADINGS,
                'rows' => $this->samples($session, $types, $previous, $modes),
                'widths' => [2 => 26, 5 => 22, 6 => 30, 12 => 40],
            ],
            [
                'name' => 'Fee types',
                'headings' => ['Fee Category', 'Fees Type', 'Instalment', 'Due date', 'Charged to', 'Fee chart'],
                'rows' => [
                    ...array_map(fn (array $t) => [$t['category'], $t['type'], $t['instalment'], $t['due'], $t['for'], $t['charts']], $types),
                    [self::PREVIOUS_YEAR, self::PREVIOUS_YEAR, __('Fees left unpaid from :year', ['year' => $previous]), null, __('Students with old dues'), null],
                    [self::TRANSPORT, '1st Instalment (One-time)', __('Each student\'s own transport fee for the year'), null, __('Students who come by school transport'), null],
                    [],
                    [__('Mode'), implode(', ', $modes)],
                    [__('Session / Year'), $session->name.' '.__('(this year)').', '.$previous.' '.__('(previous year fees)')],
                ],
                'widths' => [1 => 26, 2 => 34, 3 => 30, 6 => 30],
            ],
            [
                'name' => 'Students',
                'headings' => ['Admission No.', 'Student Name', 'Class', 'Section', 'Fees given', 'Previous year dues entered'],
                'rows' => $this->students($session),
                'widths' => [2 => 30, 5 => 14, 6 => 26],
            ],
        ]);
    }

    /**
     * Every fee the import can be told about this session: a row per head
     * (by name - each fee chart has its own heads, often with the same name)
     * and instalment of its plan.
     *
     * @return list<array{category: string, type: string, instalment: string, seq: int, due: ?string, for: string, charts: string, head_ids: list<int>}>
     */
    public function types(AcademicSession $session): array
    {
        $heads = FeeHead::query()->chargeable()->where('is_active', true)
            ->where('code', '!=', FeePreviousYearDue::HEAD_CODE)
            ->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
        $instalments = FeePlanInstalment::query()->where('academic_session_id', $session->id)->orderBy('seq')->get();
        $byPlan = $instalments->groupBy('fee_plan_id');
        $charts = FeeChart::query()->pluck('name', 'id');
        $onCharts = FeeChartHead::query()->get(['fee_head_id', 'fee_chart_id'])
            ->groupBy('fee_head_id')
            ->map(fn ($rows) => $rows->pluck('fee_chart_id')->map(fn ($id) => (int) $id));

        // Each head with the instalments it bills on: its own plan's (a head
        // charged once, the first only) - and whatever bills this session were
        // already raised on, which covers a price list with its own plan.
        $pairs = [];
        foreach ($heads as $head) {
            $own = $byPlan->get($head->fee_plan_id, collect());
            foreach ($head->charge_once ? $own->take(1) : $own as $instalment) {
                $pairs[$head->id.'|'.$instalment->id] = [$head, $instalment];
            }
        }

        $billed = FeeDemand::query()->where('academic_session_id', $session->id)->whereNotNull('fee_plan_instalment_id')
            ->select('fee_head_id', 'fee_plan_instalment_id')->distinct()->get();
        $byId = $instalments->keyBy('id');
        foreach ($billed as $bill) {
            $head = $heads->get($bill->fee_head_id);
            $instalment = $byId->get($bill->fee_plan_instalment_id);

            if ($head !== null && $instalment !== null) {
                $pairs[$head->id.'|'.$instalment->id] ??= [$head, $instalment];
            }
        }

        $types = [];

        foreach ($pairs as [$head, $instalment]) {
            $key = mb_strtolower(trim((string) $head->name)).'|'.$instalment->seq.'|'.mb_strtolower((string) $instalment->name);
            $types[$key] ??= [
                'category' => (string) $head->name,
                'type' => self::typeText((int) $instalment->seq, (string) $instalment->name),
                'instalment' => (string) $instalment->name,
                'seq' => (int) $instalment->seq,
                'due' => $instalment->due_date?->format('d/m/Y'),
                // The Who pays list's own name, by the head's id.
                'for' => (string) $head->whoPaysLabel(true),
                'charts' => [],
                'head_ids' => [],
                'order' => [(int) $head->sort_order, (int) $head->id, (int) $instalment->seq],
            ];
            $types[$key]['head_ids'][] = (int) $head->id;

            // The charts it is on, by foreign key (fee_chart_heads).
            foreach ($onCharts->get((int) $head->id, collect()) as $chartId) {
                if ($charts->has($chartId)) {
                    $types[$key]['charts'][] = (string) $charts[$chartId];
                }
            }
        }

        uasort($types, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return array_values(array_map(function (array $t) {
            unset($t['order']);

            return ['charts' => implode(', ', array_unique($t['charts']))] + $t;
        }, $types));
    }

    /** "1st Instalment (April-June)" - the form the import reads. */
    public static function typeText(int $seq, string $name): string
    {
        $suffix = match (true) {
            $seq % 100 >= 11 && $seq % 100 <= 13 => 'th',
            $seq % 10 === 1 => 'st',
            $seq % 10 === 2 => 'nd',
            $seq % 10 === 3 => 'rd',
            default => 'th',
        };

        return sprintf('%d%s Instalment (%s)', $seq, $suffix, $name);
    }

    /** @return list<string> */
    private function howTo(AcademicSession $session, string $previous, array $modes): array
    {
        return [
            __('1. Type on the "Fee Payments" sheet only. Keep its first row (the headings) as it is. The other sheets are there to help you.'),
            __('2. One row for each fee paid on a day. If a parent paid two instalments on one day, type two rows.'),
            __('3. Admission No. and Student Name: as in the ERP. Copy them from the "Students" sheet.'),
            __('4. Date: the day the money was taken, as dd/mm/yyyy. It must be in this session (:session) and not after today.', ['session' => $session->name]),
            __('5. Session / Year: :session. For fees left unpaid from last year, type :previous.', ['session' => $session->name, 'previous' => $previous]),
            __('6. Fee Category and Fees Type: copy a pair from the "Fee types" sheet, for example "Tuition Fee" and "1st Instalment (April-June)".'),
            __('7. Previous year fees: Fee Category and Fees Type both "Previous Year Fee", Session / Year :previous. Any row with Session / Year :previous is taken as previous year fees, whatever its Fee Category and Fees Type. All such rows of one student become one "Previous year pending fees (:previous)" entry, and each row is a receipt for it. If previous year dues are already entered for the student on Collect fees and nothing is paid on them yet, they are raised to the sheet\'s total.', ['previous' => $previous]),
            __('7a. Transport fees: Fee Category "Transport Fee" (any Fees Type, for example "1st Instalment (One-time)"), Session / Year :session. Each student\'s Transport Fee rows become one transport fee line, the same as Collect fees -> Transport fees, and each row is a receipt for it. If a transport fee is already given and nothing is paid on it, it is raised to the sheet\'s total.', ['session' => $session->name]),
            __('8. Amount Paid: the fee money taken, without the fine. It cannot be more than the fee left on that instalment.'),
            __('9. Fine (if Any): the late fee taken with it. The receipt is Amount Paid + Fine.'),
            __('10. Mode: one of :modes. Needed when money was taken.', ['modes' => implode(', ', $modes)]),
            __('11. Remarks: anything about the payment (optional). It is kept with the entry.'),
            __('12. Fees must be given to the student in the ERP first (Fee setup -> Assign fees to students). A row for a student without fees is left out.'),
            __('13. See the "Sample" sheet. Its admission numbers (SAMPLE-1...) belong to nobody: do not copy them.'),
            __('14. Upload the file on Student fees -> Import old fee payments, press Check, read what will come in, then press Import.'),
            __('15. Running the same file again does not bring a row in twice.'),
        ];
    }

    /**
     * Example rows in this school's own fee names and amounts.
     *
     * @param  list<array<string, mixed>>  $types
     * @return list<list<string|int|float|null>>
     */
    private function samples(AcademicSession $session, array $types, string $previous, array $modes): array
    {
        $cash = $this->modeName($modes, 'CASH');
        $online = $this->modeName($modes, 'ONLINE');
        $start = $session->starts_on;
        $day = fn (int $months, int $day) => $start->copy()->addMonthsNoOverflow($months)->setDay($day)->format('d/m/Y');

        // The first fee billed in instalments, and one charged once.
        $recurring = collect($types)->groupBy(fn ($t) => mb_strtolower($t['category']))->first(fn (Collection $t) => $t->count() > 1);
        $once = collect($types)->groupBy(fn ($t) => mb_strtolower($t['category']))->first(fn (Collection $t) => $t->count() === 1);
        $first = $recurring?->get(0) ?? $types[0] ?? null;
        $second = $recurring?->get(1) ?? $first;
        $third = $recurring?->get(2) ?? $second;
        $amount = fn (?array $t, float $fallback) => $t === null ? $fallback : $this->amountOf($t, $session, $fallback);

        $rows = [];

        if ($first !== null) {
            $full = $amount($first, 5000);
            $next = $amount($second, $full);
            $rows[] = ['SAMPLE-1', 'Sample Student One', $day(0, 10), $session->name, $first['category'], $first['type'], $full, null, $cash, __('Paid in full')];
            $rows[] = ['SAMPLE-1', 'Sample Student One', $day(3, 25), $session->name, $second['category'], $second['type'], round($next / 2), 100, $online, __('Part payment, paid late with a fine')];
            $rows[] = ['SAMPLE-2', 'Sample Student Two', $day(0, 12), $session->name, $first['category'], $first['type'], $full, null, $cash, null];
            $rows[] = ['SAMPLE-2', 'Sample Student Two', $day(6, 15), $session->name, $third['category'], $third['type'], $amount($third, $next), null, $online, __('As per last year')];
        }

        if ($once !== null) {
            $t = $once->first();
            $rows[] = ['SAMPLE-3', 'Sample Student Three', $day(0, 2), $session->name, $t['category'], $t['type'], $amount($t, 2000), null, $cash, __('One-time fee')];
        }

        $rows[] = ['SAMPLE-4', 'Sample Student Four', $day(0, 8), $previous, self::PREVIOUS_YEAR, self::PREVIOUS_YEAR, 3000, null, $cash, __('Last year\'s dues')];

        return $rows;
    }

    /** What a student is billed for that fee and instalment, from a bill already made; else $fallback. */
    private function amountOf(array $type, AcademicSession $session, float $fallback): float
    {
        $gross = FeeDemand::query()
            ->where('academic_session_id', $session->id)
            ->whereIn('fee_head_id', $type['head_ids'])
            ->where('instalment_seq', $type['seq'])
            ->where('gross_amount', '>', 0)
            ->orderBy('id')
            ->value('gross_amount');

        return $gross !== null ? (float) $gross : $fallback;
    }

    private function modeName(array $modes, string $code): ?string
    {
        $options = $this->lookups->options('payment_mode');

        return $options[$code] ?? ($modes[0] ?? null);
    }

    /** @return list<list<string|null>> */
    private function students(AcademicSession $session): array
    {
        $billed = FeeDemand::query()->where('academic_session_id', $session->id)->distinct()->pluck('student_id')->flip();
        $dues = FeePreviousYearDue::query()->where('academic_session_id', $session->id)->whereNull('removed_at')->pluck('student_id')->flip();

        return Enrollment::query()
            ->where('academic_session_id', $session->id)
            ->where('status', 'ACTIVE')
            ->with(['student', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (Enrollment $e) => $e->student !== null)
            ->sortBy(fn (Enrollment $e) => [(int) ($e->schoolClass?->sequence ?? 0), (string) ($e->section?->name ?? ''), $e->student->fullName()])
            ->map(fn (Enrollment $e) => [
                (string) $e->student->admission_no,
                $e->student->fullName(),
                $e->schoolClass?->name,
                $e->section?->name,
                $billed->has($e->student_id) ? __('Yes') : __('No'),
                $dues->has($e->student_id) ? __('Yes') : __('No'),
            ])
            ->values()
            ->all();
    }

    /** "2025-26" before "2026-27", when no earlier session is in the ERP. */
    private function yearBefore(string $name): string
    {
        if (preg_match('/^(\d{4})\s*-\s*(\d{2,4})$/', trim($name), $m)) {
            $from = (int) $m[1] - 1;

            return sprintf('%d-%02d', $from, ($from + 1) % 100);
        }

        return __('Previous year');
    }
}
