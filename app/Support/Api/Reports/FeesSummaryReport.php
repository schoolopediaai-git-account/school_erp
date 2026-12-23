<?php

namespace App\Support\Api\Reports;

use App\Models\Enrollment;
use App\Models\Student;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeStandingFigures;
use App\Support\Context\SchoolContext;
use Illuminate\Http\Request;

/**
 * Fee summary (session): Reports -> Fee collection summary on the web
 * (Livewire\Reports\FeeCollectionSummary) - each student's fees for the
 * session: payable, paid, concession, waive off, adjusted on TC, RTE claim
 * and the balance. Every figure FeeCollectionSummaryService::report()'s
 * (FeeStandingFigures), for the token's session.
 *
 * The web page may tick several classes; the phone picks one class (or all),
 * which is one of the page's own choices.
 */
final class FeesSummaryReport extends ReportBuilder
{
    public function key(): string
    {
        return 'fees-summary';
    }

    public function title(): string
    {
        return __('Fee summary (session)');
    }

    public function group(): string
    {
        return __('Fees');
    }

    public function build(Request $request): array
    {
        $session = app(SchoolContext::class)->session();

        [$class, $section, $classFilters] = $this->classAndSection($request);
        $types = array_map(fn (string $label) => __($label), FeeCollectionSummaryService::STUDENTS);
        $students = (string) $this->choice($request, 'students', $types, 'active');
        [$company, $companyFilter] = $this->company($request);

        // Paid and Balance follow the dates, as on the web page (the session so far by default).
        [$from, $to] = $this->sessionRange();
        $from = $this->date($request, 'from') ?? $from;
        $to = $this->date($request, 'to') ?? $to;
        [$from, $to] = $from <= $to ? [$from, $to] : [$to, $from];

        $report = $session !== null
            ? app(FeeCollectionSummaryService::class)->report($session, $class !== null ? [$class] : [], $section, $students, '', $company, $from, $to)
            : ['rows' => [], 'totals' => FeeStandingFigures::ZERO];

        $totals = $report['totals'];
        [$rows, $meta] = $this->slice($report['rows'], $this->page($request));
        // A student's line opens their own collection over the same dates.

        return $this->respond(
            (string) ($session?->name ?? ''),
            [
                $this->filter('from', __('From'), 'date', $from, true),
                $this->filter('to', __('To'), 'date', $to, true),
                ...$classFilters,
                $this->filter('students', __('Students'), 'select', $students, true, $types),
                ...$companyFilter,
            ],
            [
                $this->stat(__('Students'), count($report['rows']), 'number'),
                $this->stat(__('Payable'), $this->money($totals['payable'])),
                $this->stat(__('Paid'), $this->money($totals['paid'])),
                $this->stat(__('Concession'), $this->money($totals['concession'])),
                $this->stat(__('Waive off'), $this->money($totals['waiver'])),
                $this->stat(__('Adjusted on TC'), $this->money($totals['tc'])),
                $this->stat(__('RTE claim'), $this->money($totals['rte'])),
                $this->stat(__('Balance'), $this->money($totals['balance'])),
            ],
            [
                $this->column('student', __('Student'), 'text', true),
                $this->column('admission_no', __('Admission no.')),
                $this->column('class', __('Class')),
                $this->column('payable', __('Payable'), 'money'),
                $this->column('paid', __('Paid'), 'money'),
                $this->column('concession', __('Concession'), 'money'),
                $this->column('waiver', __('Waive off'), 'money'),
                $this->column('tc', __('Adjusted on TC'), 'money'),
                $this->column('rte', __('RTE claim'), 'money'),
                $this->column('balance', __('Balance'), 'money'),
            ],
            array_map(function (array $row) use ($from, $to) {
                /** @var Student $student */
                $student = $row['student'];
                /** @var Enrollment $enrollment */
                $enrollment = $row['enrollment'];

                return [
                    'student' => $this->student($student->fullName(), $student->isRte()),
                    'admission_no' => (string) $student->admission_no,
                    'class' => $enrollment->classLabel(),
                    'payable' => $this->money($row['payable']),
                    'paid' => $this->money($row['paid']),
                    'concession' => $this->money($row['concession']),
                    'waiver' => $this->money($row['waiver']),
                    'tc' => $this->money($row['tc']),
                    'rte' => $this->money($row['rte']),
                    'balance' => $this->money($row['balance']),
                    'drill' => $this->collectionDrill((int) $student->id, $student->fullName(), $from, $to),
                ];
            }, $rows),
            [
                'payable' => $this->money($totals['payable']),
                'paid' => $this->money($totals['paid']),
                'concession' => $this->money($totals['concession']),
                'waiver' => $this->money($totals['waiver']),
                'tc' => $this->money($totals['tc']),
                'rte' => $this->money($totals['rte']),
                'balance' => $this->money($totals['balance']),
            ],
            __('No students to show.'),
            $meta,
        );
    }
}
