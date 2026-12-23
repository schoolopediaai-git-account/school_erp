<?php

namespace App\Support\Api\Reports;

use App\Models\Student;
use App\Services\FeeHeadWiseCollectionService;
use App\Services\FeeStandingFigures;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\Request;

/**
 * Fee head-wise collection: Reports -> Fee collection head-wise on the web
 * (Livewire\Reports\FeeHeadWiseCollection) - what each fee head took over
 * the dates, by student type, by class or student by student, with Payable,
 * Paid and Balance (FeeStandingFigures, the same as the summary). Every figure FeeHeadWiseCollectionService's.
 */
final class FeesHeadWiseReport extends ReportBuilder
{
    public function key(): string
    {
        return 'fees-head-wise';
    }

    public function title(): string
    {
        return __('Fee head-wise collection');
    }

    public function group(): string
    {
        return __('Fees');
    }

    public function build(Request $request): array
    {
        $service = app(FeeHeadWiseCollectionService::class);

        // The session so far, as the page opens.
        $from = $this->date($request, 'from') ?? $this->sessionStart();
        $to = $this->date($request, 'to') ?? today()->toDateString();
        [$from, $to] = $from <= $to ? [$from, $to] : [$to, $from];

        $views = array_map(fn (string $label) => __($label), FeeHeadWiseCollectionService::VIEWS);
        $view = (string) $this->choice($request, 'view', $views, FeeHeadWiseCollectionService::VIEW_TYPES);
        [$class, $section, $classFilters] = $this->classAndSection($request);
        $modes = app(LookupCatalogue::class)->options('payment_mode');
        $mode = $this->choice($request, 'mode', $modes);
        [$company, $companyFilter] = $this->company($request);
        // Student type: set by drilling into a type row, as on the web page.
        // LWTC and TC taken are the Students filter's, not the type's.
        $types = $service->filterTypes();
        $type = (string) $this->choice($request, 'type', $types);
        $choices = array_map(fn (string $label) => __($label), FeeStandingFigures::STUDENTS);
        $who = (string) $this->choice($request, 'students', $choices, FeeStandingFigures::ACTIVE);

        $report = $service->report([
            'from' => $from,
            'to' => $to,
            'class_id' => $class,
            'section_id' => $section,
            'mode_code' => $mode,
            'search' => '',
            'type' => $type,
            'students' => $who,
            'company_id' => $company,
        ]);

        $heads = $report['heads'];
        $grand = $service->grandTotals($report, $view);
        $students = $view === FeeHeadWiseCollectionService::VIEW_STUDENTS;

        $columns = [$this->column('name', match ($view) {
            FeeHeadWiseCollectionService::VIEW_STUDENTS => __('Student'),
            FeeHeadWiseCollectionService::VIEW_CLASSES => __('Class'),
            default => __('Student type'),
        }, 'text', true)];

        if ($students) {
            $columns[] = $this->column('class', __('Class'));
        } else {
            $columns[] = $this->column('strength', __('Students'), 'number');
        }

        // A column a head, in Fee setup's order: head_1, head_2 ... (head keys hold names).
        foreach ($heads as $i => $head) {
            $columns[] = ['key' => 'head_'.($i + 1), 'label' => $head['name'], 'kind' => 'money', 'primary' => false];
        }

        $columns[] = $this->column('fine', __('Late fee'), 'money');
        $columns[] = $this->column('payable', __('Payable'), 'money');
        $columns[] = $this->column('total', __('Paid'), 'money');
        $columns[] = $this->column('balance', __('Balance'), 'money');

        $line = function (array $figures) use ($heads): array {
            $cells = [];

            foreach ($heads as $i => $head) {
                $cells['head_'.($i + 1)] = $this->money($figures['heads'][$head['key']] ?? 0);
            }

            return $cells + [
                'fine' => $this->money($figures['fine'] ?? 0),
                'total' => $this->money($figures['total'] ?? 0),
                'payable' => $this->money($figures['payable'] ?? 0),
                'balance' => $this->money($figures['balance'] ?? 0),
            ];
        };

        if ($students) {
            $all = [];
            foreach ($report['groups'] as $group) {
                foreach ($group['rows'] as $row) {
                    $all[] = $row;
                }
            }

            [$page, $meta] = $this->slice($all, $this->page($request));
            // A student opens their own collection (key fees-collection) over the same dates.
            $rows = array_map(function (array $row) use ($line, $from, $to) {
                /** @var Student $student */
                $student = $row['student'];

                return ['name' => $this->student($row['name'], $student->isRte()), 'class' => $row['class']] + $line($row)
                    + ['drill' => $this->collectionDrill((int) $student->id, $row['name'], $from, $to)];
            }, $page);
            $totalsDrill = null;
        } else {
            // Type-wise and class-wise are a line a group: always one page.
            // A row drills down as on the web page (FeeHeadWiseCollection::
            // drill / drillClass): a type -> its classes; a class -> its students.
            $groups = $service->groupsFor($report, $view);
            $rows = array_map(fn (array $group) => [
                'name' => (string) $group['class'],
                'strength' => (int) ($group['totals']['strength'] ?? 0),
            ] + $line($group['totals']) + ['drill' => $this->drillFor($view, (string) $group['key'], (string) $group['class'])], $groups);
            $meta = $this->onePage(count($rows));
            // The totals open the next level for everything shown.
            $totalsDrill = $view === FeeHeadWiseCollectionService::VIEW_TYPES
                ? $this->drill(__('All student types'), ['view' => FeeHeadWiseCollectionService::VIEW_CLASSES])
                : $this->drill(__('All classes'), ['view' => FeeHeadWiseCollectionService::VIEW_STUDENTS]);
        }

        $totals = $line($grand);
        if (! $students) {
            $totals = ['strength' => (int) ($grand['strength'] ?? 0)] + $totals;
        }

        // Where the drill-down stands, after the dates: "... · RTE · Class 5 A".
        $where = array_filter([
            $type !== '' ? ($types[$type] ?? null) : null,
            $class !== null ? $this->classLabel($classFilters, $class, $section) : null,
        ]);

        return $this->respond(
            implode(' · ', [$this->range($from, $to), ...$where]),
            [
                $this->filter('from', __('From'), 'date', $from, true),
                $this->filter('to', __('To'), 'date', $to, true),
                $this->filter('view', __('View'), 'select', $view, true, $views),
                $this->filter('students', __('Students'), 'select', $who, true, $choices),
                $this->filter('type', __('Student type'), 'select', $type !== '' ? $type : null, false, $types),
                ...$classFilters,
                $this->filter('mode', __('Mode'), 'select', $mode, false, $modes),
                ...$companyFilter,
            ],
            [
                $this->stat(__('Payable'), $this->money($grand['payable'] ?? 0)),
                $this->stat(__('Concession'), $this->money($grand['concession'] ?? 0)),
                $this->stat(__('Waive off'), $this->money($grand['waiver'] ?? 0)),
                $this->stat(__('Paid'), $this->money($grand['total'] ?? 0)),
                $this->stat(__('Balance'), $this->money($grand['balance'] ?? 0)),
                $this->stat(__('Receipts'), (int) ($grand['receipts'] ?? 0), 'number'),
                $this->stat(__('Students who paid'), (int) ($grand['students'] ?? 0), 'number'),
            ],
            $columns,
            $rows,
            $totals,
            __('No students to show.'),
            $meta,
            $totalsDrill,
        );
    }

    /**
     * One level down from a group row: a type opens its classes, a class
     * (group key "classId-sectionId") its students. A type already chosen
     * stays, as on the web page.
     *
     * @return array{title: string, query: array<string, string|null>, key: ?string}
     */
    private function drillFor(string $view, string $key, string $label): array
    {
        if ($view === FeeHeadWiseCollectionService::VIEW_TYPES) {
            return $this->drill($label, ['view' => FeeHeadWiseCollectionService::VIEW_CLASSES, 'type' => $key]);
        }

        [$classId, $sectionId] = array_map('intval', explode('-', $key.'-0'));

        return $this->drill($label, [
            'view' => FeeHeadWiseCollectionService::VIEW_STUDENTS,
            'class_id' => $classId > 0 ? $classId : null,
            'section_id' => $sectionId > 0 ? $sectionId : null,
        ]);
    }

    /** "Class 5 A" from the class/section filters' own options. */
    private function classLabel(array $classFilters, int $class, ?int $section): ?string
    {
        $label = null;
        foreach ($classFilters as $filter) {
            $match = collect($filter['options'] ?? [])->firstWhere('value', (string) ($filter['name'] === 'class_id' ? $class : $section));
            if ($match !== null) {
                $label = trim(($label ?? '').' '.$match['label']);
            }
        }

        return $label;
    }

    /** From the session's first day, as the web page opens (FeeHeadWiseCollection::sessionStart). */
    private function sessionStart(): string
    {
        $today = today();
        $start = app(SchoolContext::class)->session()?->starts_on;

        if ($start === null || $start->gt($today)) {
            $start = $today->copy()->setDate($today->year, 4, 1);
            if ($start->gt($today)) {
                $start->subYear();
            }
        }

        return $start->toDateString();
    }
}
