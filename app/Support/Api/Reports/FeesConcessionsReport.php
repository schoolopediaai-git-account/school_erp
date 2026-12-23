<?php

namespace App\Support\Api\Reports;

use App\Services\FeeConcessionReportService;
use App\Support\Content\Words;
use Illuminate\Http\Request;

/**
 * Concession and waiver report: Reports -> Concessions and waivers on the
 * web (Livewire\Reports\FeeConcessionReport), entry by entry, every figure
 * FeeConcessionReportService's. Reversed entries are left out, as the page opens.
 */
final class FeesConcessionsReport extends ReportBuilder
{
    public function key(): string
    {
        return 'fees-concessions';
    }

    public function title(): string
    {
        return __('Concession and waiver report');
    }

    public function group(): string
    {
        return __('Fees');
    }

    /** The web page's two views: a line an entry, or a line a student. */
    #[Words]
    public const VIEWS = ['entries' => 'Entries', 'students' => 'By student'];

    public function build(Request $request): array
    {
        $service = app(FeeConcessionReportService::class);

        // The session so far, as the page opens.
        [$defaultFrom, $defaultTo] = $service->defaultRange();
        $from = $this->date($request, 'from') ?? $defaultFrom;
        $to = $this->date($request, 'to') ?? $defaultTo;

        $views = array_map(fn (string $label) => __($label), self::VIEWS);
        $view = (string) $this->choice($request, 'view', $views, 'entries');
        [$class, $section, $classFilters] = $this->classAndSection($request);
        $kinds = array_map(fn (string $label) => __($label), FeeConcessionReportService::KINDS);
        $kind = $this->choice($request, 'kind', $kinds);
        [$company, $companyFilter] = $this->company($request);
        [$student, $studentFilter] = $this->studentFilter($request);

        $filters = $service->normalise([
            'from' => $from,
            'to' => $to,
            'class_id' => $class,
            'section_id' => $section,
            'kind' => $kind,
            'company_id' => $company,
            'student_id' => $student?->id,
            'include_reversed' => false,
            'sort' => 'date',
            'dir' => 'asc',
        ]);

        $summary = $service->summary($filters);
        $students = $view === 'students';

        if ($students) {
            // A line a student, as the page's By student view (sorted by date
            // there means by name). A line opens that student's entries.
            $lines = $service->byStudentQuery($filters)->paginate(self::PER_PAGE, ['*'], 'page', $this->page($request));
            $enrollments = $service->enrollmentsFor($lines->items());
            $list = [];
            foreach ($lines->items() as $line) {
                $list[] = $service->studentRow($line, $enrollments->get((int) $line->student_id));
            }
            $rte = $this->rte(array_column($list, 'student_id'));

            $columns = [
                $this->column('student', __('Student'), 'text', true),
                $this->column('admission_no', __('Admission no.')),
                $this->column('class', __('Class')),
            ];
            foreach (FeeConcessionReportService::KINDS as $code => $label) {
                $columns[] = ['key' => strtolower($code), 'label' => __($label), 'kind' => 'money', 'primary' => false];
            }
            $columns[] = $this->column('entries', __('Entries'), 'number');
            $columns[] = $this->column('amount', __('Total'), 'money');

            $rows = array_map(function (array $row) use ($rte) {
                $cells = [
                    'student' => $this->student($row['student'], $rte[$row['student_id']] ?? false),
                    'admission_no' => $row['admission_no'] !== '' ? $row['admission_no'] : null,
                    'class' => $row['class'],
                ];
                foreach (array_keys(FeeConcessionReportService::KINDS) as $code) {
                    $cells[strtolower($code)] = $this->money($row[$code]);
                }

                return $cells + [
                    'entries' => $row['entries'],
                    'amount' => $this->money($row['total']),
                    'drill' => $this->drill($row['student'], ['view' => 'entries', 'student_id' => $row['student_id']]),
                ];
            }, $list);

            $totals = [];
            foreach (array_keys(FeeConcessionReportService::KINDS) as $code) {
                $totals[strtolower($code)] = $this->money($summary[$code]);
            }
            $totals += ['entries' => $summary['entries'], 'amount' => $this->money($summary['total'])];
            $meta = $this->meta($lines->currentPage(), $lines->lastPage(), $lines->total());
        } else {
            $entries = $service->query($filters)->paginate(self::PER_PAGE, ['*'], 'page', $this->page($request));
            $list = array_values($service->rowsFor($entries->getCollection()));
            $rte = $this->rte(array_column($list, 'student_id'));

            $columns = [
                $this->column('student', __('Student'), 'text', true),
                $this->column('date', __('Date'), 'date'),
                $this->column('class', __('Class')),
                $this->column('type', __('Type')),
                $this->column('head', __('Fee')),
                $this->column('instalment', __('Instalment')),
                $this->column('amount', __('Amount'), 'money'),
                $this->column('reason', __('Reason')),
                $this->column('given_by', __('Given by')),
            ];

            // The entries are the last level.
            $rows = array_map(fn (array $row) => [
                'student' => $this->student($row['student'], $rte[$row['student_id']] ?? false),
                'date' => $row['date']->toDateString(),
                'class' => $row['class'],
                'type' => __($row['kind_label']),
                'head' => $row['head'],
                'instalment' => $row['instalment'] !== '' ? $row['instalment'] : null,
                'amount' => $this->money($row['amount']),
                'reason' => $row['reason'] !== '' ? $row['reason'] : null,
                'given_by' => $row['given_by'] !== '' ? $row['given_by'] : null,
            ], $list);
            $totals = ['amount' => $this->money($summary['total'])];
            $meta = $this->meta($entries->currentPage(), $entries->lastPage(), $entries->total());
        }

        return $this->respond(
            implode(' · ', array_filter([$this->range($filters['from'], $filters['to']), $student?->fullName()])),
            [
                $this->filter('from', __('From'), 'date', $filters['from'], true),
                $this->filter('to', __('To'), 'date', $filters['to'], true),
                $this->filter('view', __('View'), 'select', $view, true, $views),
                ...$classFilters,
                $this->filter('kind', __('Type'), 'select', $filters['kind'], false, $kinds),
                ...$studentFilter,
                ...$companyFilter,
            ],
            [
                $this->stat(__('Total relief'), $this->money($summary['total'])),
                $this->stat(__('Concessions'), $this->money($summary[FeeConcessionReportService::LIST] + $summary[FeeConcessionReportService::COUNTER])),
                $this->stat(__('Waive off'), $this->money($summary[FeeConcessionReportService::WAIVER_FEE] + $summary[FeeConcessionReportService::WAIVER_FINE])),
                $this->stat(__('Adjusted on TC'), $this->money($summary[FeeConcessionReportService::TC])),
                $this->stat(__('Entries'), $summary['entries'], 'number'),
                // The students card opens the By student view, as the page's switch.
                $this->stat(__('Students'), $summary['students'], 'number', $students ? null : $this->drill(__('By student'), ['view' => 'students'])),
            ],
            $columns,
            $rows,
            $totals,
            __('No concessions or waive offs in these dates.'),
            $meta,
        );
    }
}
