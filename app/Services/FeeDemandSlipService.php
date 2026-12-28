<?php

namespace App\Services;

use App\Models\FeeDemand;
use App\Models\FeePlanInstalment;
use App\Models\FeePreviousYearDue;
use App\Models\School;
use App\Support\Barcode\Code128;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Printing\Letterhead;
use App\Support\Printing\PrintablePdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection as Models;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The fee demand slip (owner, 2026-12-22): the accountant ticks unpaid fees
 * on Fee dues or Fee defaulters and prints, for each student, one page with a
 * parent's, a school's and a bank's copy - so the parent knows what to pay
 * and by when. Every figure is FeeDuesReportService's line for the fee as of
 * today: each ticked fee on its own line, the late fee owing on them, the
 * total. Print only; nothing is saved.
 */
class FeeDemandSlipService
{
    /** Students on one print, one page each: a whole school (Select all takes every page of the list). */
    public const MAX_STUDENTS = 1000;

    /** @var array<int, Carbon|null> the next instalment's due date, by instalment id, once read */
    private array $nextDue = [];

    public function __construct(
        private readonly FeeDuesReportService $dues,
        private readonly SchoolContext $context,
    ) {}

    /**
     * One slip a student, in the list's order.
     *
     * @param  list<int>  $demandIds  ticked bill lines
     * @param  bool  $lateOnly  only those already defaulted (Fee dues -> Defaulters)
     * @return Collection<int, array<string, mixed>>
     */
    public function slips(array $demandIds, bool $lateOnly = false): Collection
    {
        if ($demandIds === []) {
            return collect();
        }

        // Paid since it was ticked: gone from lines(), so not on the slip.
        $lines = $this->dues->lines(['ids' => $demandIds], $lateOnly);

        if ($lines->isEmpty()) {
            return collect();
        }

        $demands = FeeDemand::query()->whereKey($lines->pluck('id'))->with('head')->get()->keyBy('id');
        // Read for all the students at once: a whole class or school is printed together.
        Models::make($lines->pluck('student')->unique('id')->all())->loadMissing(['father.relationshipLookup', 'mother.relationshipLookup']);
        $school = $this->context->school();
        $headings = Letterhead::forStudents($school instanceof School ? $school : null, $lines->pluck('student_id')->unique()->all());
        $sessionEnd = $this->context->session()?->ends_on;

        return $lines->groupBy('student_id')->map(function (Collection $own) use ($demands, $headings, $sessionEnd) {
            $first = $own->first();
            $student = $first['student'];
            $mine = $own->map(fn (array $l) => $demands[$l['id']])->filter();
            $total = Money::paise((float) $own->sum('balance'));
            $barcodeText = $first['admission_no'].'-'.number_format(Money::round($total), 0, '', '');

            return [
                'student_id' => (int) $first['student_id'],
                'name' => $first['name'],
                'admission_no' => $first['admission_no'],
                'class' => $first['class'].($first['section'] !== '' ? ' ('.$first['section'].')' : ''),
                'parent' => $student->printedParent(),
                'mobile' => (string) ($student->namedParent()?->mobile ?? ''),
                'period' => $this->period($mine, $sessionEnd),
                'last_date' => $this->lastDate($mine),
                'lines' => $own->map(fn (array $l) => [
                    'label' => trim($l['head'].' - '.$l['instalment'], ' -'),
                    'previous_year' => ($demands[$l['id']]->head?->system_key ?? null) === FeePreviousYearDue::HEAD_KEY,
                    'amount' => $l['fees'],
                ])->values(),
                'fees' => Money::paise((float) $own->sum('fees')),
                'fine' => Money::paise((float) $own->sum('fine')),
                'total' => $total,
                'barcode' => Code128::png($barcodeText, 1, 34),
                'barcode_text' => $barcodeText,
                'letterhead' => $headings[(int) $first['student_id']],
            ];
        })->values();
    }

    /**
     * The slips as a print, one landscape page a student.
     *
     * @param  Collection<int, array<string, mixed>>  $slips  from slips()
     */
    public function pdf(Collection $slips): PrintablePdf
    {
        /** @var PrintablePdf $pdf */
        $pdf = Pdf::loadView('pdf.fees.demand-slips', ['slips' => $slips]);
        $headings = $slips->pluck('letterhead');

        return $pdf->withImages([
            ...$headings->pluck('image')->uniqueStrict(),
            ...$headings->pluck('logo')->uniqueStrict(),
        ])->setPaper('a4', 'landscape');
    }

    /**
     * "Apr'26 - Jun'26": from the month the earliest ticked instalment falls
     * due to the month before the instalment after the latest one (the end of
     * the session when it is the last). A monthly part covers its own month.
     * One-time fees and previous year dues set no period unless nothing else
     * is ticked; then their due months.
     *
     * @param  Collection<int, FeeDemand>  $demands
     */
    public function period(Collection $demands, ?Carbon $sessionEnd): string
    {
        $regular = $demands->filter(fn (FeeDemand $d) => ! $d->isOneTimeFee() && ! $d->isOneOff() && $d->due_date !== null);
        $ranges = ($regular->isNotEmpty() ? $regular : $demands->filter(fn (FeeDemand $d) => $d->due_date !== null))
            ->map(fn (FeeDemand $d) => [$d->due_date->copy()->startOfMonth(), $regular->contains($d) ? $this->coversUntil($d, $sessionEnd) : $d->due_date->copy()->startOfMonth()]);

        if ($ranges->isEmpty()) {
            return '';
        }

        $start = $ranges->min(fn (array $r) => $r[0]);
        $end = $ranges->max(fn (array $r) => $r[1]);

        return $start->isSameMonth($end)
            ? $start->format("M'y")
            : $start->format("M'y").' - '.$end->format("M'y");
    }

    /** The last month an instalment pays for. */
    private function coversUntil(FeeDemand $demand, ?Carbon $sessionEnd): Carbon
    {
        $own = $demand->due_date->copy()->startOfMonth();

        if ($demand->isSplitPart() || $demand->fee_plan_instalment_id === null) {
            return $own;
        }

        $id = (int) $demand->fee_plan_instalment_id;

        if (! array_key_exists($id, $this->nextDue)) {
            $instalment = FeePlanInstalment::query()->find($id);
            $this->nextDue[$id] = $instalment ? FeePlanInstalment::query()
                ->where('fee_plan_id', $instalment->fee_plan_id)
                ->where('academic_session_id', $instalment->academic_session_id)
                ->where('seq', '>', $instalment->seq)
                ->orderBy('seq')
                ->first()?->due_date : null;
        }

        $next = $this->nextDue[$id];

        $end = $next
            ? $next->copy()->startOfMonth()->subMonthNoOverflow()
            : ($sessionEnd?->copy()->startOfMonth() ?? $own);

        return $end->lt($own) ? $own : $end;
    }

    /**
     * The last day to pay before a late fee is added: the earliest day,
     * today or later, a ticked fee is still free of it - pay by then and no
     * ticked fee takes a new late fee. Today when every one is late already.
     *
     * @param  Collection<int, FeeDemand>  $demands
     */
    private function lastDate(Collection $demands): Carbon
    {
        $today = today();

        return $demands->filter(fn (FeeDemand $d) => $d->due_date !== null && ! $d->isOneOff())
            ->map(fn (FeeDemand $d) => $d->fineStartsOn())
            ->filter(fn (Carbon $day) => $day->gte($today))
            ->min() ?? $today;
    }
}
