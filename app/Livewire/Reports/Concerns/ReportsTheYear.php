<?php

namespace App\Livewire\Reports\Concerns;

use App\Support\Attendance\AttendanceStatus;
use App\Support\Context\SchoolContext;

/**
 * The year summary, shared by the student and the staff report screens: the
 * session's months (April to March, the financial year) across, people or
 * sections down. Uses the order from ReportsTheMonth, so "lowest first"
 * means the same on both.
 */
trait ReportsTheYear
{
    /**
     * What the year views read from AttendanceService::studentYear(),
     * sectionYear() or staffYear().
     */
    protected function yearData(array $year): array
    {
        $rows = collect($year['rows']);
        $months = $year['months'];
        $first = $months[0]['start'] ?? null;
        $last = $months !== [] ? end($months)['end'] : null;

        return [
            'year' => $year,
            'yearRows' => $this->ordered($rows, 'year.percent')->values(),
            'yearName' => app(SchoolContext::class)->session()?->name,
            'yearSpan' => $first && $last ? $first->translatedFormat('F Y').' – '.$last->translatedFormat('F Y') : '',
            'yearAverage' => $year['total']['percent'],
            'yearWorking' => array_sum(array_column($months, 'working')),
            'yearAbsences' => $year['total']['absent'],
            'yearLowCount' => $rows->filter(fn ($r) => AttendanceStatus::isLow($r['year']['percent']))->count(),
            'yearAbsentCount' => $rows->filter(fn ($r) => $r['year']['absent'] > 0)->count(),
            'yearCardLinks' => [
                // The year's average is made of its rows: lowest first puts
                // the ones pulling it down on top.
                'average' => $this->reportLink(['report' => 'year', 'sort' => 'lowest']),
                // Working days are days: the calendar of the latest month
                // under way, Sundays and holidays greyed with their reason.
                'working' => $this->reportLink(['report' => 'month', 'month' => $this->latestMonth($months), 'view' => 'calendar']),
                'absences' => $this->reportLink(['report' => 'year', 'absent' => 1]),
                'low' => $this->reportLink(['report' => 'year', 'low' => 1]),
            ],
        ];
    }

    /**
     * The session's latest month that has begun - this month in the current
     * session, March in a closed one.
     *
     * @param  list<array<string, mixed>>  $months
     */
    private function latestMonth(array $months): string
    {
        $begun = array_values(array_filter($months, fn ($m) => ! $m['future']));

        return $begun !== [] ? end($begun)['key'] : now()->format('Y-m');
    }

    /** The year as CSV lines: [file name, heading, lines]. */
    protected function yearCsv(array $year, string $name): array
    {
        $session = app(SchoolContext::class)->session()?->name ?? now()->format('Y');

        return [
            'attendance-year-'.str($name)->slug().'-'.str($session)->slug().'.csv',
            array_merge(
                [__('Roll'), __('Code'), __('Name')],
                array_map(fn ($m) => $m['start']->translatedFormat('M Y').' %', $year['months']),
                [__('Year %'), __('Days marked'), __('Absent')],
            ),
            array_map(fn ($row) => array_merge(
                [$row['roll'], $row['code'], $row['name']],
                array_map(fn ($m) => $row['months'][$m['key']]['percent'] ?? '', $year['months']),
                [$row['year']['percent'], $row['year']['marked'], $row['year']['absent']],
            ), $year['rows']),
        ];
    }
}
