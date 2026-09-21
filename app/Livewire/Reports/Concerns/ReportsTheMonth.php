<?php

namespace App\Livewire\Reports\Concerns;

use App\Support\Attendance\AttendanceStatus;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use Throwable;

/**
 * The month report, shared by the student and the staff report screens: the
 * month in the URL, three ways to read it (people, calendar, sheet), an
 * order, and what the view needs from a register.
 */
trait ReportsTheMonth
{
    /**
     * people (a card each, phone first), calendar (the group's month, day by
     * day) or sheet (the register matrix, for a wide screen).
     */
    public const MONTH_VIEWS = ['people', 'calendar', 'sheet'];

    public const SORTS = ['roll', 'name', 'lowest'];

    #[Url(as: 'month')]
    public string $month = '';

    #[Url(as: 'view')]
    public string $view = 'people';

    #[Url(as: 'sort')]
    public string $sort = 'roll';

    protected function settleMonth(): void
    {
        $this->month = $this->validMonth($this->month) ?? now()->format('Y-m');
        $this->view = in_array($this->view, self::MONTH_VIEWS, true) ? $this->view : 'people';
        $this->sort = in_array($this->sort, self::SORTS, true) ? $this->sort : 'roll';
    }

    public function setView(string $view): void
    {
        $this->view = in_array($view, self::MONTH_VIEWS, true) ? $view : 'people';
    }

    public function shiftMonth(int $by): void
    {
        $this->month = Carbon::createFromFormat('Y-m-d', $this->month.'-01')->addMonths($by)->format('Y-m');
    }

    /** @return array{0: int, 1: int} */
    protected function yearAndMonth(): array
    {
        return array_map('intval', explode('-', $this->month));
    }

    /**
     * What the month views read from a register: the people in the order
     * asked for, the calendar, and the four headline numbers.
     *
     * @param  list<string>  $codes
     */
    protected function monthData(array $register, array $codes): array
    {
        $rows = collect($register['rows']);
        $marked = $rows->sum('marked');

        return [
            'register' => $register,
            'people' => $this->ordered($rows, 'percent')->values(),
            'calendar' => $this->calendar($register, $codes),
            'monthLabel' => Carbon::createFromFormat('Y-m-d', $this->month.'-01')->translatedFormat('F Y'),
            'isCurrentMonth' => $this->month === now()->format('Y-m'),
            'codes' => $codes,
            'average' => $marked > 0 ? round($rows->sum('attended') / $marked * 100, 1) : null,
            'absences' => $rows->sum(fn ($r) => $r['counts'][AttendanceStatus::ABSENT] ?? 0),
            'lowCount' => $rows->filter(fn ($r) => AttendanceStatus::isLow($r['percent']))->count(),
            'workingDays' => collect($register['days'])->filter(fn ($d) => ! $d['closed'] && ! $d['future'])->count(),
        ];
    }

    /**
     * Rows in the order asked for. Roll order is the order they came in;
     * lowest first puts the ones to call home about at the top.
     */
    protected function ordered($rows, string $percentKey)
    {
        return match ($this->sort) {
            'name' => $rows->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE),
            'lowest' => $rows->sortBy(fn ($r) => data_get($r, $percentKey) ?? 101),
            default => $rows,
        };
    }

    /** The register as CSV lines: [file name, heading, lines]. */
    protected function monthCsv(array $register, string $name): array
    {
        return [
            'attendance-'.str($name)->slug().'-'.$this->month.'.csv',
            array_merge(
                [__('Roll'), __('Code'), __('Name')],
                array_map(fn ($d) => $d['date']->format('d'), $register['days']),
                AttendanceStatus::forStaff(),
                [__('Days marked'), __('Attendance %')],
            ),
            array_map(fn ($row) => array_merge(
                [$row['roll'], $row['code'], $row['name']],
                array_map(fn ($d) => $d['closed'] ? '-' : ($row['marks'][$d['date']->toDateString()] ?? ''), $register['days']),
                array_map(fn ($code) => $row['counts'][$code] ?? 0, AttendanceStatus::forStaff()),
                [$row['marked'], $row['percent']],
            ), $register['rows']),
        ];
    }

    /**
     * The group's month as a calendar: Monday-first weeks, and for each day
     * its share present and who was not - what the calendar view paints and
     * what a tap on a day lists.
     *
     * @param  list<string>  $codes
     * @return array{blanks: int, days: list<array<string, mixed>>}
     */
    protected function calendar(array $register, array $codes): array
    {
        $days = [];

        foreach ($register['days'] as $day) {
            $key = $day['date']->toDateString();
            $counts = array_fill_keys($codes, 0);
            $names = array_fill_keys(array_diff($codes, [AttendanceStatus::PRESENT]), []);

            foreach ($register['rows'] as $row) {
                $code = $row['marks'][$key] ?? null;

                if ($code === null) {
                    continue;
                }

                $counts[$code] = ($counts[$code] ?? 0) + 1;

                if ($code !== AttendanceStatus::PRESENT) {
                    $names[$code][] = $row['name'];
                }
            }

            $marked = array_sum($counts);
            $attended = 0.0;

            foreach ($counts as $code => $n) {
                $attended += $n * AttendanceStatus::weight($code);
            }

            $days[] = [
                'day' => (int) $day['date']->format('j'),
                'label' => $day['date']->translatedFormat('l, j F'),
                'closed' => $day['closed'],
                'future' => $day['future'],
                'today' => $day['date']->isToday(),
                'marked' => $marked,
                'counts' => $counts,
                'names' => $names,
                'percent' => AttendanceStatus::percent($attended, $marked),
            ];
        }

        $first = $register['days'][0]['date'] ?? now()->startOfMonth();

        return ['blanks' => ($first->dayOfWeekIso - 1), 'days' => $days];
    }

    protected function validMonth(string $value): ?string
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m', $value);

            return $parsed && $parsed->format('Y-m') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
