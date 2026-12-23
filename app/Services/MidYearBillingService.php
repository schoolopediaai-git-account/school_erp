<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeAssignment;
use App\Models\FeeBillingRule;
use App\Models\Student;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where a mid-year admission's bill starts, and bringing bills already
 * raised in line with it (owner, 2026-10-06; docs/design/fees-mid-year-billing.md).
 *
 * The setting itself is FeeBillingRule; new bills follow it on their own,
 * because FeeLedgerService::planDemands reads it. This is the Fee setup
 * button "Apply to existing mid-year admissions": a preview that writes
 * nothing, and an apply. Both run FeeLedgerService::rebillForAdmissionChange
 * per student - the preview in its dry-run mode - so the figures on the
 * preview are the figures the apply writes.
 *
 * Who it covers: students with an active fee assignment in the session on
 * screen, which must be open, admitted after that session began.
 */
class MidYearBillingService
{
    public const REASON = 'Mid-year admissions setting applied';

    public function __construct(
        private readonly SchoolContext $context,
        private readonly FeeLedgerService $ledger,
        private readonly ActivityLogger $activity,
    ) {}

    /** The two choices - system behaviours, kept in code like the late-fee modes. */
    public static function options(): array
    {
        return [
            FeeRules::MID_YEAR_FROM_JOINING => __('From the instalment they join in'),
            FeeRules::MID_YEAR_FROM_SESSION_START => __('From the start of the session'),
        ];
    }

    /** Save the school's choice. New bills follow it from now on. */
    public function save(string $midYearFrom): FeeBillingRule
    {
        if (! array_key_exists($midYearFrom, self::options())) {
            throw DomainRefusal::forField('midYearFrom', __('Choose where a mid-year admission’s bill starts.'));
        }

        $before = FeeBillingRule::current()->mid_year_from;

        $rule = FeeBillingRule::query()->updateOrCreate([], ['mid_year_from' => $midYearFrom]);

        if ($before !== $midYearFrom) {
            $this->activity->log(
                'fee.billing_rule',
                sprintf('Mid-year admissions are now billed %s', mb_strtolower(self::options()[$midYearFrom])),
                $rule,
            );
        }

        return $rule;
    }

    /**
     * What Apply would do, one row per student it changes - writing nothing.
     *
     * A student with nothing to change is counted, not listed. A student whose
     * re-bill would be refused (an instalment with no due date) is listed with
     * the reason, and Apply skips them the same way.
     *
     * @return array{
     *     rows: list<array{student_id: int, name: string, rte: bool, admission_no: string, class: string, admitted_on: string, added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, rte_lines: int, kept_paid: list<string>, error: string|null}>,
     *     totals: array{added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, kept_paid: int, students: int},
     *     unchanged: int, covered: int, setting: string
     * }
     */
    public function preview(): array
    {
        $session = $this->openSession();
        $rows = [];
        $unchanged = 0;
        $students = $this->students($session);

        foreach ($students as $student) {
            $error = null;

            try {
                $result = $this->ledger->rebillForAdmissionChange($student, self::REASON, dryRun: true);
            } catch (DomainRefusal $refusal) {
                $result = null;
                $error = $refusal->getMessage();
            }

            if ($result !== null && $result['added_lines'] + $result['removed_lines'] + $result['redated_lines'] === 0 && $result['kept_paid'] === []) {
                $unchanged++;

                continue;
            }

            $rows[] = $this->row($student, $session, $result, $error);
        }

        return [
            'rows' => $rows,
            'totals' => $this->totals($rows),
            'unchanged' => $unchanged,
            'covered' => $students->count(),
            'setting' => (string) FeeBillingRule::current()->mid_year_from,
        ];
    }

    /**
     * Re-bill every covered student by the saved setting. Each student in a
     * transaction of their own, so one refused (an undated instalment, a month
     * accounts has locked) leaves the others done and is reported by name.
     * Idempotent: a second run finds nothing to change.
     *
     * @return array{added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, kept_paid: int, students: int, refused: list<string>}
     */
    public function apply(): array
    {
        $session = $this->openSession();
        $rows = [];
        $refused = [];

        foreach ($this->students($session) as $student) {
            try {
                $result = DB::transaction(fn () => $this->ledger->rebillForAdmissionChange($student, self::REASON));
            } catch (DomainRefusal $refusal) {
                $refused[] = $student->fullName().': '.$refusal->getMessage();

                continue;
            }

            if ($result['added_lines'] + $result['removed_lines'] + $result['redated_lines'] > 0 || $result['kept_paid'] !== []) {
                $rows[] = $this->row($student, $session, $result, null);
            }
        }

        $totals = $this->totals($rows);

        if ($totals['students'] > 0 || $refused !== []) {
            $this->activity->log(
                'fee.billing_rule.applied',
                sprintf(
                    'Applied the mid-year admissions setting: %d students billed again, %s added, %s taken off%s',
                    $totals['students'],
                    Money::rupees($totals['added']),
                    Money::rupees($totals['removed']),
                    $refused === [] ? '' : sprintf('; %d refused', count($refused)),
                ),
            );
        }

        return $totals + ['refused' => $refused];
    }

    // -------------------------------------------------------------- internal

    private function openSession(): AcademicSession
    {
        $session = $this->context->session();

        if ($session === null || $session->isClosed()) {
            throw new DomainRefusal(__('This session is closed, so bills already raised in it cannot change.'));
        }

        return $session;
    }

    /** @return Collection<int, Student> */
    private function students(AcademicSession $session)
    {
        return Student::query()
            ->whereIn('id', FeeAssignment::query()
                ->where('academic_session_id', $session->id)
                ->where('status', FeeAssignment::ACTIVE)
                ->select('student_id'))
            ->whereDate('admission_date', '>', $session->starts_on->toDateString())
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $session->id)->with(['schoolClass', 'section'])])
            ->orderBy('admission_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array{added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, rte_lines: int, kept_paid: list<string>}|null  $result
     * @return array{student_id: int, name: string, rte: bool, admission_no: string, class: string, admitted_on: string, added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, rte_lines: int, kept_paid: list<string>, error: string|null}
     */
    private function row(Student $student, AcademicSession $session, ?array $result, ?string $error): array
    {
        /** @var Enrollment|null $enrollment */
        $enrollment = $student->enrollments->firstWhere('academic_session_id', $session->id);

        return [
            'student_id' => (int) $student->id,
            'name' => $student->fullName(),
            // The RTE badge beside the name (owner, 2026-10-15).
            'rte' => $student->isRte(),
            'admission_no' => (string) $student->admission_no,
            'class' => $enrollment?->classLabel() ?? '—',
            'admitted_on' => (string) $student->admission_date?->format('d/m/Y'),
            'added' => Money::paise($result['added'] ?? 0.0),
            'added_lines' => $result['added_lines'] ?? 0,
            'removed' => Money::paise($result['removed'] ?? 0.0),
            'removed_lines' => $result['removed_lines'] ?? 0,
            'redated_lines' => $result['redated_lines'] ?? 0,
            'rte_lines' => $result['rte_lines'] ?? 0,
            'kept_paid' => $result['kept_paid'] ?? [],
            'error' => $error,
        ];
    }

    /**
     * @param  list<array{added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, kept_paid: list<string>, error: string|null}>  $rows
     * @return array{added: float, added_lines: int, removed: float, removed_lines: int, redated_lines: int, kept_paid: int, students: int}
     */
    private function totals(array $rows): array
    {
        $ok = array_filter($rows, fn (array $r) => $r['error'] === null);

        return [
            'added' => Money::paise(array_sum(array_column($ok, 'added'))),
            'added_lines' => (int) array_sum(array_column($ok, 'added_lines')),
            'removed' => Money::paise(array_sum(array_column($ok, 'removed'))),
            'removed_lines' => (int) array_sum(array_column($ok, 'removed_lines')),
            'redated_lines' => (int) array_sum(array_column($ok, 'redated_lines')),
            'kept_paid' => array_sum(array_map(fn (array $r) => count($r['kept_paid']), $ok)),
            'students' => count(array_filter($ok, fn (array $r) => $r['added_lines'] + $r['removed_lines'] + $r['redated_lines'] > 0)),
        ];
    }
}
