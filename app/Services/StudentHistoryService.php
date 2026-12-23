<?php

namespace App\Services;

use App\Models\CharacterCertificate;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeInstalmentSplit;
use App\Models\FeeLedgerEntry;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\LwtcStudent;
use App\Models\Result;
use App\Models\SessionRolloverStudent;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Student history (owner, 2026-12-06): one student's whole time in the
 * school, a block per academic session they were enrolled in - their class
 * and what happened at the end of the year, their results, their fees, their
 * attendance and the certificates issued to them.
 *
 * Read-only, and the one page that crosses sessions on purpose: the top-bar
 * session does not narrow anything here. Every figure is read the way its
 * own page reads it, so the two never disagree:
 *
 *   - results: the stored result (Result), as the report card prints it;
 *   - fees: the posted ledger, per academic_session_id - a reversed entry and
 *     its reversal are both left out of the "paid", "late fee" and
 *     "concession" figures; what is still owed is FeeLedgerService::
 *     outstanding(), the reading Collect fees and Fee dues use;
 *   - attendance: the days marked, weighted by AttendanceStatus::weight().
 *
 * Who may open whom (visible()): everybody TeachingScope lets see every
 * class sees every student. A teacher sees a student who was, in ANY
 * session, in a class-section they were class teacher or subject teacher
 * of in that same session - the TeachingScope rule, asked once per session instead of only
 * for the session picked in the top bar. A parent sees nobody here.
 */
class StudentHistoryService
{
    /** How many students one search lists. */
    public const SEARCH_LIMIT = 25;

    public function __construct(
        private readonly TeachingScope $scope,
        private readonly FeeLedgerService $ledger,
        private readonly LookupCatalogue $lookups,
    ) {}

    // ------------------------------------------------------------- who

    /**
     * Narrow a query on students to those this person may see the history
     * of.
     *
     * @param  Builder<Student>  $query
     * @return Builder<Student>
     */
    public function visible(Builder $query, ?User $user): Builder
    {
        if ($this->scope->seesEverything($user)) {
            return $query;
        }

        $staffId = $user?->staff?->id;

        if ($staffId === null || $this->scope->isParent($user)) {
            return $query->whereRaw('1 = 0');
        }

        // A class teacher or a subject teacher (owner, 2026-12-06) of the
        // student's class-section, in the same session as that enrollment.
        $taught = fn (string $table) => function (QueryBuilder $sub) use ($staffId, $table) {
            $sub->selectRaw('1')
                ->from('enrollments as h_e')
                ->join($table.' as h_t', function (JoinClause $join) {
                    $join->on('h_t.academic_session_id', '=', 'h_e.academic_session_id')
                        ->on('h_t.school_class_id', '=', 'h_e.school_class_id');
                })
                ->whereColumn('h_e.student_id', 'students.id')
                ->where('h_t.staff_id', $staffId)
                ->where(fn (QueryBuilder $w) => $w->whereNull('h_t.section_id')->orWhereColumn('h_t.section_id', 'h_e.section_id'));
        };

        return $query->where(fn (Builder $w) => $w
            ->whereExists($taught('class_teachers'))
            ->orWhereExists($taught('subject_teachers')));
    }

    public function canSee(?User $user, Student $student): bool
    {
        return $this->visible(Student::query()->whereKey($student->id), $user)->exists();
    }

    /**
     * Students of every session matching a name, an admission number or a
     * Parent ID - those who took a TC or left without one included. A
     * removed student is not listed.
     *
     * @return Collection<int, Student> each with `latestEnrollment` set (or null)
     */
    public function search(string $term, ?User $user): Collection
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return collect();
        }

        $words = array_values(array_filter(preg_split('/\s+/', $term) ?: [], fn ($w) => $w !== ''));

        $query = Student::query()
            ->with(['family', 'photo'])
            ->where(function (Builder $all) use ($words, $term) {
                // A Parent ID or an admission number typed whole.
                $all->where('admission_no', 'like', "%{$term}%")
                    ->orWhereHas('family', fn (Builder $f) => $f->where('code', 'like', "%{$term}%"))
                    // Every word somewhere in the name: "aarav rao".
                    ->orWhere(function (Builder $name) use ($words) {
                        foreach ($words as $word) {
                            $name->where(fn (Builder $one) => $one->where('first_name', 'like', "%{$word}%")
                                ->orWhere('middle_name', 'like', "%{$word}%")
                                ->orWhere('last_name', 'like', "%{$word}%"));
                        }
                    });
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->limit(self::SEARCH_LIMIT);

        $students = $this->visible($query, $user)->get();

        $latest = $this->latestEnrollments($students->pluck('id')->all());

        return $students->each(fn (Student $s) => $s->setAttribute('latestEnrollment', $latest[$s->id] ?? null));
    }

    // ------------------------------------------------------------ history

    /**
     * The whole history: a summary, then one block per session, newest
     * first.
     *
     * @return array{
     *     summary: array{admitted_on: ?Carbon, admission_class: ?string, current_class: ?string, current_session: ?string, years: int, first_year: ?string, due: float, status: ?string, lwtc: bool},
     *     years: list<array<string, mixed>>
     * }
     */
    public function history(Student $student): array
    {
        $enrollments = $this->enrollments($student);
        $sessionIds = $enrollments->pluck('academic_session_id')->map(fn ($id) => (int) $id)->all();

        $results = $this->results($student, $sessionIds);
        $attendance = $this->attendance($student, $sessionIds);
        $tcs = TransferCertificate::query()
            ->where('student_id', $student->id)
            ->whereIn('status', [TransferCertificate::ISSUED, TransferCertificate::CANCELLED])
            ->orderBy('id')
            ->get()
            ->groupBy('academic_session_id');
        $certificates = CharacterCertificate::query()
            ->where('student_id', $student->id)
            ->orderBy('id')
            ->get()
            ->groupBy('academic_session_id');
        $passedOut = SessionRolloverStudent::query()
            ->where('student_id', $student->id)
            ->where('decision', SessionRolloverStudent::PASSED_OUT)
            ->whereNotNull('done_at')
            ->whereHas('sessionRollover', fn (Builder $r) => $r->whereIn('from_session_id', $sessionIds ?: [0]))
            ->with('sessionRollover')
            ->get()
            ->mapWithKeys(fn (SessionRolloverStudent $row) => [(int) $row->sessionRollover?->from_session_id => true]);

        // Oldest first to know each year's previous and next year.
        $ordered = $enrollments->values();
        $years = [];

        foreach ($ordered as $i => $enrollment) {
            $sessionId = (int) $enrollment->academic_session_id;
            $previous = $ordered[$i - 1] ?? null;
            $next = $ordered[$i + 1] ?? null;
            $sessionTcs = $tcs->get($sessionId, collect());

            $years[] = [
                'session' => $enrollment->academicSession,
                'session_id' => $sessionId,
                'enrollment' => $enrollment,
                'class' => $enrollment->schoolClass?->name ?? '—',
                'class_code' => $enrollment->schoolClass?->code,
                'section' => $enrollment->section?->name,
                'roll_no' => $enrollment->roll_no,
                'change' => $previous !== null && $previous->schoolClass && $enrollment->schoolClass
                    ? $previous->schoolClass->code.' → '.$enrollment->schoolClass->code
                    : null,
                'outcome' => $this->outcome($enrollment, $next, $sessionTcs, (bool) ($passedOut[$sessionId] ?? false)),
                'results' => $results->get($sessionId, collect())->values(),
                'attendance' => $attendance[$sessionId] ?? null,
                'fees' => $this->fees($student, $sessionId),
                'tcs' => $sessionTcs->values(),
                'certificates' => $certificates->get($sessionId, collect())->values(),
            ];
        }

        $first = $ordered->first();
        $last = $ordered->last();
        $statusCode = $this->lookups->code($student->status_id);
        $lwtcDue = (float) LwtcStudent::query()
            ->where('student_id', $student->id)
            ->withReceived()
            ->get()
            ->sum(fn (LwtcStudent $row) => max(0.0, round((float) $row->due_amount - (float) $row->received(), 2)));

        return [
            'summary' => [
                'admitted_on' => $student->admission_date,
                'admission_class' => $first?->schoolClass?->name,
                'current_class' => $last ? $last->classLabel() : null,
                'current_session' => $last?->academicSession?->name,
                'years' => count($years),
                'first_year' => $first?->academicSession?->name,
                // The fee ledger's balance plus what an LWTC student still owes
                // on the typed due (owner, 2026-12-06).
                'due' => Money::paise((float) array_sum(array_map(fn (array $y) => $y['fees']['balance'], $years)) + $lwtcDue),
                'lwtc_due' => Money::paise($lwtcDue),
                'status' => $this->lookups->label($student->status_id),
                'lwtc' => $statusCode !== null && in_array($statusCode, $this->lookups->codesMappedTo('student_status', 'LWTC'), true),
            ],
            'years' => array_reverse($years),
        ];
    }

    // ------------------------------------------------------------ internal

    /**
     * The student's enrolments, oldest session first.
     *
     * @return Collection<int, Enrollment>
     */
    private function enrollments(Student $student): Collection
    {
        return Enrollment::query()
            ->where('enrollments.student_id', $student->id)
            ->join('academic_sessions as h_s', 'h_s.id', '=', 'enrollments.academic_session_id')
            ->select('enrollments.*')
            ->with([
                // A session removed later still names the year it was.
                'academicSession' => fn ($q) => $q->withTrashed(),
                'schoolClass', 'section',
            ])
            ->orderBy('h_s.starts_on')
            ->orderBy('enrollments.id')
            ->get();
    }

    /**
     * The latest enrolment of each student, by session start.
     *
     * @param  list<int>  $studentIds
     * @return array<int, Enrollment>
     */
    private function latestEnrollments(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return Enrollment::query()
            ->whereIn('enrollments.student_id', $studentIds)
            ->join('academic_sessions as h_s', 'h_s.id', '=', 'enrollments.academic_session_id')
            ->select('enrollments.*')
            ->with(['academicSession' => fn ($q) => $q->withTrashed(), 'schoolClass', 'section'])
            ->orderBy('h_s.starts_on')
            ->orderBy('enrollments.id')
            ->get()
            ->keyBy('student_id')
            ->all();
    }

    /**
     * What happened to the student that year, in words, with a tone for the
     * chip: a TC, leaving without one, going up, staying, passing out, or
     * still studying.
     *
     * @param  Collection<int, TransferCertificate>  $tcs
     * @return array{label: string, tone: string}
     */
    private function outcome(Enrollment $enrollment, ?Enrollment $next, Collection $tcs, bool $passedOut): array
    {
        $issued = $tcs->firstWhere('status', TransferCertificate::ISSUED);

        if ($issued !== null) {
            return ['label' => __('Left with TC :no', ['no' => $issued->number]), 'tone' => 'error'];
        }

        if ($enrollment->status === LwtcService::STATUS) {
            return ['label' => __('Left without TC (LWTC)'), 'tone' => 'error'];
        }

        if ($enrollment->status === 'LEFT') {
            return ['label' => __('Left the school'), 'tone' => 'error'];
        }

        if ($next !== null && $next->schoolClass && $enrollment->schoolClass) {
            $from = (int) $enrollment->schoolClass->sequence;
            $to = (int) $next->schoolClass->sequence;

            return match (true) {
                $next->school_class_id === $enrollment->school_class_id => ['label' => __('Same class again: :class', ['class' => $next->schoolClass->name]), 'tone' => 'warn'],
                $to > $from => ['label' => __('Promoted to :class', ['class' => $next->schoolClass->name]), 'tone' => 'ok'],
                default => ['label' => __('Moved to :class', ['class' => $next->schoolClass->name]), 'tone' => 'neutral'],
            };
        }

        if ($passedOut) {
            return ['label' => __('Passed out'), 'tone' => 'ok'];
        }

        return ['label' => __('Studying'), 'tone' => 'neutral'];
    }

    /**
     * Every stored result of the student, by session, in the order the
     * school lists its results.
     *
     * @param  list<int>  $sessionIds
     * @return Collection<int, Collection<int, Result>>
     */
    private function results(Student $student, array $sessionIds): Collection
    {
        return Result::query()
            ->where('results.student_id', $student->id)
            ->join('result_setups as h_rs', 'h_rs.id', '=', 'results.result_setup_id')
            ->whereNull('h_rs.deleted_at')
            ->whereIn('h_rs.academic_session_id', $sessionIds ?: [0])
            ->select('results.*', 'h_rs.academic_session_id as history_session_id')
            ->with('setup')
            ->orderBy('h_rs.sort_order')
            ->orderBy('h_rs.name')
            ->get()
            ->groupBy('history_session_id');
    }

    /**
     * Days marked, days attended (weighted) and the percentage, by session.
     *
     * @param  list<int>  $sessionIds
     * @return array<int, array{days: int, present: float, absent: int, percent: ?float}>
     */
    private function attendance(Student $student, array $sessionIds): array
    {
        $rows = StudentAttendance::query()
            ->where('student_id', $student->id)
            ->whereIn('academic_session_id', $sessionIds ?: [0])
            ->groupBy('academic_session_id', 'status')
            ->selectRaw('academic_session_id, status, COUNT(*) AS days')
            ->toBase()
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $id = (int) $row->academic_session_id;
            $out[$id] ??= ['days' => 0, 'present' => 0.0, 'absent' => 0, 'percent' => null];
            $out[$id]['days'] += (int) $row->days;
            $out[$id]['present'] += AttendanceStatus::weight((string) $row->status) * (int) $row->days;
            $out[$id]['absent'] += AttendanceStatus::isAbsence((string) $row->status) ? (int) $row->days : 0;
        }

        foreach ($out as $id => $a) {
            $out[$id]['percent'] = $a['days'] > 0 ? round($a['present'] / $a['days'] * 100, 1) : null;
        }

        return $out;
    }

    /**
     * One session's fees.
     *
     *   billed      the bill lines raised that year (not cancelled), before
     *               any concession - the "Previous year pending fees" line
     *               left out, as it is shown on its own
     *   carried_in  that line: what was brought in from an earlier year
     *   fine        late fee charged and still standing
     *   relief      concessions, waivers, RTE and adjustments down
     *   concession, waiver, tc, rte, payable
     *               FeeStandingFigures::charged() for the year (owner,
     *               2026-12-15): Payable = fees + late fee - concession -
     *               waive off, the same figure as every fee page
     *   adjusted    other adjustments down (not instalment splits)
     *   paid        payments not reversed
     *   refunded    money handed back
     *   carried_out what was moved on to a later year
     *   balance     what is still owed on that year's open lines
     *
     * @return array{billed: float, concession: float, waiver: float, tc: float, rte: float, adjusted: float, payable: float, carried_in: list<array{for_year: string, amount: float}>, carried_in_total: float, fine: float, relief: float, paid: float, refunded: float, carried_out: float, balance: float, receipts: Collection<int, FeeReceipt>}
     */
    private function fees(Student $student, int $sessionId): array
    {
        $carriedIn = FeePreviousYearDue::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNull('removed_at')
            ->orderBy('id')
            ->get();

        $carriedDemandIds = FeePreviousYearDue::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNotNull('fee_demand_id')
            ->pluck('fee_demand_id')
            ->all();

        $billed = (float) FeeDemand::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('status', '!=', FeeDemand::CANCELLED)
            ->when($carriedDemandIds !== [], fn ($q) => $q->whereNotIn('id', $carriedDemandIds))
            ->sum('gross_amount');

        // A reversed entry and the reversal itself cancel out: neither is
        // counted as money moved.
        $reversed = 'EXISTS (SELECT 1 FROM fee_ledger_entries AS r WHERE r.reversal_of_id = fee_ledger_entries.id)';

        $sums = FeeLedgerEntry::query()
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->whereNull('reversal_of_id')
            ->whereRaw("NOT {$reversed}")
            ->where(fn ($q) => $q->where('type', '!=', FeeLedgerEntry::ADJUSTMENT)
                ->orWhereNull('reference_type')
                ->orWhere('reference_type', '!=', FeeInstalmentSplit::LEDGER_REF))
            ->groupBy('type')
            ->selectRaw('type, SUM(amount) AS total')
            ->toBase()
            ->pluck('total', 'type')
            ->map(fn ($v) => (float) $v);

        $relief = -(($sums[FeeLedgerEntry::CONCESSION] ?? 0) + ($sums[FeeLedgerEntry::WAIVER] ?? 0)
            + ($sums[FeeLedgerEntry::RTE_TRANSFER] ?? 0) + ($sums[FeeLedgerEntry::ADJUSTMENT] ?? 0));
        $standing = app(FeeStandingFigures::class)->charged($sessionId, [(int) $student->id])[(int) $student->id];

        return [
            'billed' => Money::paise($billed),
            'concession' => $standing['concession'],
            'waiver' => $standing['waiver'],
            'tc' => $standing['tc'],
            'rte' => $standing['rte'],
            'adjusted' => Money::paise(-($sums[FeeLedgerEntry::ADJUSTMENT] ?? 0)),
            'payable' => $standing['payable'],
            'carried_in' => $carriedIn->map(fn (FeePreviousYearDue $row) => [
                'for_year' => (string) $row->for_year,
                'amount' => Money::paise((float) $row->amount),
            ])->values()->all(),
            'carried_in_total' => Money::paise((float) $carriedIn->sum('amount')),
            'fine' => Money::paise($sums[FeeLedgerEntry::FINE] ?? 0),
            'relief' => Money::paise($relief),
            'paid' => Money::paise(-($sums[FeeLedgerEntry::PAYMENT] ?? 0)),
            'refunded' => Money::paise($sums[FeeLedgerEntry::REFUND] ?? 0),
            'carried_out' => Money::paise(-($sums[FeeLedgerEntry::CARRY_FORWARD] ?? 0)),
            'balance' => Money::paise((float) $this->ledger->outstanding($student, $sessionId)->sum('balance')),
            'receipts' => FeeReceipt::query()
                ->where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->with('mode')
                ->orderBy('receipt_date')
                ->orderBy('id')
                ->get(),
        ];
    }
}
