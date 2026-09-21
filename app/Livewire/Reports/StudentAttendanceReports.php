<?php

namespace App\Livewire\Reports;

use App\Livewire\Concerns\PicksClassSection;
use App\Livewire\Reports\Concerns\DownloadsCsv;
use App\Livewire\Reports\Concerns\ReportsTheMonth;
use App\Livewire\Reports\Concerns\ReportsTheYear;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\AttendanceService;
use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Student attendance reports, on a screen of their own - apart from marking
 * (a teacher's job every morning) and from the staff reports (the office's),
 * so each is a menu entry a role can be given on its own (M01-09).
 *
 *   month      - one section's month: people, calendar or sheet
 *   year       - the session month by month, April to March: every section,
 *                or one section's students
 *   defaulters - everyone below the line over a date range
 *   summary    - every section's average and absences over a date range
 *
 * Read-only. Every number comes from AttendanceService.
 */
class StudentAttendanceReports extends Component
{
    use DownloadsCsv;
    use PicksClassSection;
    use ReportsTheMonth;
    use ReportsTheYear;

    public const REPORTS = ['month', 'year', 'defaulters', 'summary'];

    #[Url(as: 'report')]
    public string $report = 'month';

    /** Month: "<class id>-<section id>", 0 for a class without sections. */
    #[Url(as: 'for')]
    public string $for = '';

    /** Year: "all" for every section, or one section as in $for. */
    #[Url(as: 'scope')]
    public string $scope = 'all';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    /** Defaulters: one class, or all. */
    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'below')]
    public int $below = AttendanceStatus::THRESHOLD;

    public function mount(): void
    {
        // No ability catalogue yet (M01-09); signed in is the gate for now.
        abort_unless(auth()->check(), 403);

        // "register" is what the month report was called before the split.
        $this->report = $this->report === 'register' ? 'month' : $this->report;
        $this->report = in_array($this->report, self::REPORTS, true) ? $this->report : 'month';
        $this->settleMonth();

        $session = app(SchoolContext::class)->session();
        $this->from = $this->validDate($this->from) ?? ($session?->starts_on?->toDateString() ?? now()->startOfMonth()->toDateString());
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
        $this->below = max(1, min(100, $this->below));

        $targets = $this->targets();
        $this->for = isset($targets[$this->for]) ? $this->for : (string) (array_key_first($targets) ?? '');
        $this->scope = isset($targets[$this->scope]) ? $this->scope : 'all';
    }

    public function show(string $report): void
    {
        $this->report = in_array($report, self::REPORTS, true) ? $report : 'month';

        // Opening a section's month after looking at its year keeps the section.
        if ($this->report === 'month' && $this->scope !== 'all') {
            $this->for = $this->scope;
        }
    }

    /** Year: every section, or drill into one. */
    public function setScope(string $scope): void
    {
        $this->scope = isset($this->targets()[$scope]) ? $scope : 'all';

        if ($this->scope !== 'all') {
            $this->for = $this->scope;
        }
    }

    public function updatedScope(): void
    {
        $this->setScope($this->scope);
    }

    public function updatedFrom(): void
    {
        $this->from = $this->validDate($this->from) ?? now()->startOfMonth()->toDateString();
    }

    public function updatedTo(): void
    {
        $this->to = $this->validDate($this->to) ?? now()->toDateString();
    }

    /**
     * Every class-section with students this session, in class order.
     *
     * @return array<string, string>
     */
    /**
     * What the two class-section dropdowns offer, per property.
     *
     * @return array<string, string>
     */
    public function classSectionOptions(string $property): array
    {
        return match ($property) {
            'for' => $this->targets(),
            // The year report can also be read for every section at once.
            'scope' => ['all' => __('Every section')] + $this->targets(),
            default => [],
        };
    }

    public function targets(): array
    {
        $combos = Enrollment::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->select('school_class_id', 'section_id')
            ->distinct()
            ->get();

        $classes = SchoolClass::query()->whereIn('id', $combos->pluck('school_class_id'))->get()->keyBy('id');
        $sections = Section::query()->whereIn('id', $combos->pluck('section_id')->filter())->get()->keyBy('id');

        return $combos
            ->filter(fn ($c) => $classes->has($c->school_class_id))
            ->sortBy(fn ($c) => [$classes[$c->school_class_id]->sequence, $sections->get($c->section_id)?->name])
            ->mapWithKeys(fn ($c) => [
                $c->school_class_id.'-'.($c->section_id ?? 0) => $classes[$c->school_class_id]->name
                    .($c->section_id ? ' · '.$sections->get($c->section_id)?->name : ''),
            ])
            ->all();
    }

    /** @return array{0: ?SchoolClass, 1: ?Section} */
    private function classAndSection(string $key): array
    {
        [$classId, $sectionId] = array_map('intval', explode('-', $key.'-0'));

        return [SchoolClass::find($classId), $sectionId ? Section::find($sectionId) : null];
    }

    private function register(AttendanceService $attendance): array
    {
        [$year, $month] = $this->yearAndMonth();
        [$class, $section] = $this->classAndSection($this->for);

        return $class
            ? $attendance->studentRegister($class, $section, $year, $month)
            : ['days' => $attendance->monthDays($year, $month), 'rows' => []];
    }

    private function year(AttendanceService $attendance): array
    {
        if ($this->scope === 'all') {
            return $attendance->sectionYear();
        }

        [$class, $section] = $this->classAndSection($this->scope);

        return $class ? $attendance->studentYear($class, $section) : $attendance->sectionYear();
    }

    private function defaulters(AttendanceService $attendance)
    {
        return $attendance->studentTotals(Carbon::parse($this->from), Carbon::parse($this->to), $this->classId)
            ->filter(fn ($row) => $row['percent'] !== null && $row['percent'] < $this->below)
            ->sortBy('percent')
            ->values();
    }

    public function export(AttendanceService $attendance): StreamedResponse
    {
        return $this->csv(match ($this->report) {
            'year' => $this->yearCsv($this->year($attendance), $this->scope === 'all' ? __('every section') : ($this->targets()[$this->scope] ?? $this->scope)),
            'defaulters' => [
                'attendance-below-'.$this->below.'-'.$this->from.'-to-'.$this->to.'.csv',
                [__('Admission no'), __('Name'), __('Class'), __('Days marked'), __('Absent'), __('Attendance %')],
                $this->defaulters($attendance)->map(fn ($r) => [
                    $r['student']->admission_no, $r['student']->fullName(), $r['class'],
                    $r['marked'], $r['counts']['A'] ?? 0, $r['percent'],
                ])->all(),
            ],
            'summary' => [
                'attendance-summary-'.$this->from.'-to-'.$this->to.'.csv',
                [__('Class'), __('On roll'), __('Days marked'), __('Absences'), __('Attendance %')],
                $attendance->sectionTotals(Carbon::parse($this->from), Carbon::parse($this->to))->map(fn ($r) => [
                    $attendance->label($r['class'], $r['section']), $r['roll'], $r['days'], $r['absences'], $r['percent'],
                ])->all(),
            ],
            default => $this->monthCsv($this->register($attendance), $this->targets()[$this->for] ?? $this->for),
        });
    }

    private function validDate(string $value): ?string
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $value);

            return $parsed && $parsed->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    #[Layout('components.layouts.app')]
    public function render(AttendanceService $attendance)
    {
        $data = [
            'reportTabs' => [
                'month' => [__('Month report'), __('Month')],
                'year' => [__('Year summary'), __('Year')],
                'defaulters' => __('Below :n%', ['n' => $this->below]),
                'summary' => [__('Class summary'), __('Classes')],
            ],
            'targets' => $this->targets(),
        ];

        $data += match ($this->report) {
            'month' => $this->monthData($this->register($attendance), AttendanceStatus::forStudents()),
            'year' => $this->yearData($this->year($attendance)),
            'defaulters' => [
                'defaulters' => $this->defaulters($attendance),
                'classes' => SchoolClass::query()->ordered()->pluck('name', 'id')->all(),
            ],
            default => ['summary' => $attendance->sectionTotals(Carbon::parse($this->from), Carbon::parse($this->to))],
        };

        return view('livewire.reports.student-attendance', $data);
    }
}
