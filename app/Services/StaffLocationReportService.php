<?php

namespace App\Services;

use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffLocationEvent;
use App\Support\Content\Words;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * What the office reads of staff attendance by location
 * (staff-location-attendance-contract.md §5): one day's in / out list on the
 * staff register, and the three reports - In / out log, Missing check-out,
 * Time outside school. Screen, print view and Excel all read from here, so
 * they can never disagree. Read-only.
 *
 * Every range stays inside the session open in the top bar.
 */
class StaffLocationReportService
{
    public const REPORTS = ['log', 'missing', 'outside'];

    /** More lines than this go to Excel, not the print view. */
    public const PRINT_LIMIT = 3000;

    /**
     * The In / out log figures that narrow the log when clicked (owner,
     * 2026-12-13): not counted or refused, sent late, days with 2+ phones.
     * Labels are English source strings - pass them through __().
     */
    #[Words]
    public const LOG_CARDS = [
        'not_counted' => 'Not counted or refused',
        'sent_late' => 'Sent late',
        'phones' => 'Days with 2+ phones',
    ];

    public function __construct(private readonly SchoolContext $context) {}

    // ------------------------------------------------------------ one day

    /**
     * One staff member's in / out list for a day, every result, oldest first.
     *
     * @return Collection<int, StaffLocationEvent>
     */
    public function dayEvents(int $staffId, string $date): Collection
    {
        return StaffLocationEvent::query()
            ->with('notedBy:id,name')
            ->where('staff_id', $staffId)
            ->whereBetween('event_time', [$date.' 00:00:00', $date.' 23:59:59'])
            ->orderBy('event_time')->orderBy('id')
            ->get();
    }

    /**
     * How many ins and outs each staff member's app sent that day.
     *
     * @return array<int, int> staff id => count
     */
    public function eventCountsOn(string $date): array
    {
        return StaffLocationEvent::query()
            ->whereBetween('event_time', [$date.' 00:00:00', $date.' 23:59:59'])
            ->selectRaw('staff_id, COUNT(*) AS n')
            ->groupBy('staff_id')
            ->pluck('n', 'staff_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    // ------------------------------------------------------------ filters

    /**
     * The session open in the top bar, as two dates.
     *
     * @return array{0: string, 1: string}
     */
    public function sessionBounds(): array
    {
        $session = $this->context->session();

        return $session
            ? [$session->starts_on->toDateString(), $session->ends_on->toDateString()]
            : [today()->startOfYear()->toDateString(), today()->endOfYear()->toDateString()];
    }

    /**
     * This month up to today, inside the session.
     *
     * @return array{0: string, 1: string}
     */
    public function defaultRange(): array
    {
        [$start, $end] = $this->sessionBounds();
        $to = min(today()->toDateString(), $end);
        if ($to < $start) {
            $to = $end;
        }
        $from = max(Carbon::parse($to)->startOfMonth()->toDateString(), $start);

        return [$from, $to];
    }

    /**
     * The filters as the reports use them: dates real and inside the
     * session, from never after to.
     *
     * @param  array<string, mixed>  $input
     * @return array{report: string, from: string, to: string, staff_id: ?int, group: string}
     */
    public function normalise(array $input): array
    {
        [$start, $end] = $this->sessionBounds();
        [$defFrom, $defTo] = $this->defaultRange();

        $from = self::validDate((string) ($input['from'] ?? '')) ?? $defFrom;
        $to = self::validDate((string) ($input['to'] ?? '')) ?? $defTo;
        $from = min(max($from, $start), $end);
        $to = min(max($to, $start), $end);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $staff = (int) ($input['staff_id'] ?? 0);

        return [
            'report' => in_array($input['report'] ?? null, self::REPORTS, true) ? $input['report'] : 'log',
            'from' => $from,
            'to' => $to,
            'staff_id' => $staff > 0 ? $staff : null,
            'group' => ($input['group'] ?? '') === 'month' ? 'month' : 'day',
        ];
    }

    /**
     * Everybody on the staff list, left ones too: an old day can be theirs.
     *
     * @return array<int, string>
     */
    public function staffOptions(): array
    {
        return Staff::query()
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'employee_code'])
            ->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName().($s->employee_code ? ' ('.$s->employee_code.')' : '')])
            ->all();
    }

    /** @param array{from: string, to: string, staff_id: ?int} $filters */
    public function describe(array $filters): string
    {
        $text = Carbon::parse($filters['from'])->format('d/m/Y').' – '.Carbon::parse($filters['to'])->format('d/m/Y');
        if ($filters['staff_id']) {
            $text .= ' · '.($this->staffOptions()[$filters['staff_id']] ?? '');
        }

        return $text;
    }

    // ------------------------------------------------------------ In / out log

    /**
     * Every in and out the apps sent, any result.
     *
     * @param  array{from: string, to: string, staff_id: ?int}  $filters
     * @return Builder<StaffLocationEvent>
     */
    public function logQuery(array $filters): Builder
    {
        return StaffLocationEvent::query()
            ->with(['staff:id,first_name,middle_name,last_name,employee_code', 'user:id,name', 'notedBy:id,name'])
            ->whereBetween('event_time', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->when($filters['staff_id'], fn (Builder $q, int $id) => $q->where('staff_id', $id))
            ->orderBy('event_time')->orderBy('id');
    }

    /**
     * The log narrowed to what one figure counts (LOG_CARDS); '' or an
     * unknown key leaves it whole. logSummary() counts through the same
     * conditions, so a figure and its list can never disagree.
     *
     * @param  Builder<StaffLocationEvent>  $query
     * @param  array{from: string, to: string, staff_id: ?int}  $filters
     * @return Builder<StaffLocationEvent>
     */
    public function whereLogCard(Builder $query, string $card, array $filters): Builder
    {
        return match ($card) {
            'not_counted' => $query->whereIn('result', [StaffLocationEvent::RESULT_IGNORED, StaffLocationEvent::RESULT_REFUSED]),
            'sent_late' => $query->where('sent_late', true),
            'phones' => $this->onMultiDeviceDays($query, $filters),
            default => $query,
        };
    }

    /**
     * Every event of a login on a day it used two or more phones.
     *
     * @param  Builder<StaffLocationEvent>  $query
     * @param  array{from: string, to: string, staff_id: ?int}  $filters
     * @return Builder<StaffLocationEvent>
     */
    private function onMultiDeviceDays(Builder $query, array $filters): Builder
    {
        $days = array_keys($this->multiDeviceDays($filters));

        if ($days === []) {
            return $query->whereRaw('1 = 0');
        }

        // Login and day as one key, the same "user id|Y-m-d" multiDeviceDays()
        // gives; a handful of days, so a plain IN list is enough.
        return $query->where(function (Builder $q) use ($days) {
            foreach ($days as $key) {
                [$userId, $day] = explode('|', $key);
                $q->orWhere(fn (Builder $one) => $one->where('user_id', (int) $userId)
                    ->whereBetween('event_time', [$day.' 00:00:00', $day.' 23:59:59']));
            }
        });
    }

    /**
     * Days on which one login sent events from two or more phones
     * (plan 8.1 point 2), as "user id|Y-m-d" => number of phones.
     *
     * @param  array{from: string, to: string, staff_id: ?int}  $filters
     * @return array<string, int>
     */
    public function multiDeviceDays(array $filters): array
    {
        return StaffLocationEvent::query()
            ->whereBetween('event_time', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->when($filters['staff_id'], fn (Builder $q, int $id) => $q->where('staff_id', $id))
            ->whereNotNull('device_id')
            ->selectRaw('user_id, DATE(event_time) AS day, COUNT(DISTINCT device_id) AS phones')
            ->groupByRaw('user_id, DATE(event_time)')
            ->havingRaw('COUNT(DISTINCT device_id) >= 2')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->user_id.'|'.Carbon::parse($row->day)->toDateString() => (int) $row->phones])
            ->all();
    }

    /** The key multiDeviceDays() uses for an event. */
    public static function dayKey(StaffLocationEvent $event): string
    {
        return $event->user_id.'|'.$event->event_time->toDateString();
    }

    /**
     * @param  array{from: string, to: string, staff_id: ?int}  $filters
     * @return array{events: int, accepted: int, ignored: int, refused: int, sent_late: int, multi_device_days: int}
     */
    public function logSummary(array $filters): array
    {
        $base = StaffLocationEvent::query()
            ->whereBetween('event_time', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->when($filters['staff_id'], fn (Builder $q, int $id) => $q->where('staff_id', $id));

        $byResult = (clone $base)->selectRaw('result, COUNT(*) AS n')->groupBy('result')->pluck('n', 'result');

        return [
            'events' => (int) $byResult->sum(),
            'accepted' => (int) ($byResult[StaffLocationEvent::RESULT_ACCEPTED] ?? 0),
            'ignored' => (int) ($byResult[StaffLocationEvent::RESULT_IGNORED] ?? 0),
            'refused' => (int) ($byResult[StaffLocationEvent::RESULT_REFUSED] ?? 0),
            'sent_late' => $this->whereLogCard(clone $base, 'sent_late', $filters)->count(),
            'multi_device_days' => count($this->multiDeviceDays($filters)),
        ];
    }

    /** "Redmi Note 12 · Android 14 · app 1.40.0", or "—". */
    public static function phoneLabel(StaffLocationEvent $event): string
    {
        return collect([
            $event->device_model,
            $event->os_version,
            $event->app_version ? __('app :v', ['v' => $event->app_version]) : null,
        ])->filter()->implode(' · ') ?: '—';
    }

    public static function resultLabel(string $result): string
    {
        return match ($result) {
            StaffLocationEvent::RESULT_ACCEPTED => __('Counted'),
            StaffLocationEvent::RESULT_IGNORED => __('Not counted'),
            StaffLocationEvent::RESULT_REFUSED => __('Refused'),
            default => $result,
        };
    }

    public static function kindLabel(string $kind): string
    {
        return $kind === StaffLocationEvent::KIND_IN ? __('In') : __('Out');
    }

    // ------------------------------------------------------------ Missing check-out

    /**
     * Days closed by the auto check-out (the phone never sent an out).
     * By day: one row a day; by month: one row a person a month.
     *
     * @param  array{from: string, to: string, staff_id: ?int, group: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function missing(array $filters): array
    {
        $days = StaffAttendance::query()
            ->with('staff:id,first_name,middle_name,last_name,employee_code')
            ->where('check_out_auto', true)
            ->whereBetween('date', [$filters['from'], $filters['to']])
            ->when($filters['staff_id'], fn (Builder $q, int $id) => $q->where('staff_id', $id))
            ->orderBy('date')->orderBy('staff_id')
            ->get();

        if ($filters['group'] !== 'month') {
            return $days->map(fn (StaffAttendance $d) => [
                'date' => $d->date->toDateString(),
                'staff' => $d->staff?->fullName() ?? '—',
                'code' => $d->staff?->employee_code,
                'status' => $d->status,
                'check_in' => $d->checkIn(),
                'check_out' => $d->checkOut(),
            ])->values()->all();
        }

        return $days
            ->groupBy(fn (StaffAttendance $d) => $d->date->format('Y-m').'|'.$d->staff_id)
            ->map(function (Collection $group) {
                /** @var StaffAttendance $first */
                $first = $group->first();

                return [
                    'month' => $first->date->format('Y-m'),
                    'staff' => $first->staff?->fullName() ?? '—',
                    'code' => $first->staff?->employee_code,
                    'days' => $group->count(),
                    'dates' => $group->map(fn (StaffAttendance $d) => $d->date->format('d'))->implode(', '),
                ];
            })
            ->sortBy(fn (array $row) => $row['month'].'|'.$row['staff'])
            ->values()->all();
    }

    // ------------------------------------------------------------ Time outside

    /**
     * Minutes out between the first in and the last out, per person per
     * day, from the counted ins and outs. Days nobody went out and came back
     * are left out.
     *
     * @param  array{from: string, to: string, staff_id: ?int}  $filters
     * @return list<array{date: string, staff: string, code: ?string, first_in: string, last_out: ?string, outs: int, minutes: int}>
     */
    public function outside(array $filters): array
    {
        $rows = [];

        StaffLocationEvent::query()
            ->with('staff:id,first_name,middle_name,last_name,employee_code')
            ->where('result', StaffLocationEvent::RESULT_ACCEPTED)
            ->whereBetween('event_time', [$filters['from'].' 00:00:00', $filters['to'].' 23:59:59'])
            ->when($filters['staff_id'], fn (Builder $q, int $id) => $q->where('staff_id', $id))
            ->orderBy('staff_id')->orderBy('event_time')->orderBy('id')
            ->get()
            ->groupBy(fn (StaffLocationEvent $e) => $e->staff_id.'|'.$e->event_time->toDateString())
            ->each(function (Collection $events) use (&$rows) {
                $row = self::timeOutside($events->values());
                if ($row !== null) {
                    $rows[] = $row;
                }
            });

        usort($rows, fn (array $a, array $b) => [$a['date'], $a['staff']] <=> [$b['date'], $b['staff']]);

        return $rows;
    }

    /**
     * One day's figures: an out followed by an in counts the minutes between;
     * an out with no in after it is the day's end, not time outside.
     *
     * @param  Collection<int, StaffLocationEvent>  $events  one person, one day, oldest first
     * @return array{date: string, staff: string, code: ?string, first_in: string, last_out: ?string, outs: int, minutes: int}|null
     */
    public static function timeOutside(Collection $events): ?array
    {
        $firstIn = $events->first(fn (StaffLocationEvent $e) => $e->kind === StaffLocationEvent::KIND_IN);
        if ($firstIn === null) {
            return null;
        }

        $seconds = 0;
        $outs = 0;
        $outAt = null;
        $lastOut = null;

        foreach ($events as $event) {
            if ($event->event_time->lt($firstIn->event_time)) {
                continue;
            }
            if ($event->kind === StaffLocationEvent::KIND_OUT) {
                $outAt ??= $event->event_time;
                $lastOut = $event->event_time;
            } elseif ($outAt !== null) {
                $seconds += $outAt->diffInSeconds($event->event_time);
                $outs++;
                $outAt = null;
            }
        }

        if ($outs === 0) {
            return null;
        }

        return [
            'date' => $firstIn->event_time->toDateString(),
            'staff' => $firstIn->staff?->fullName() ?? '—',
            'code' => $firstIn->staff?->employee_code,
            'first_in' => $firstIn->event_time->format('H:i'),
            'last_out' => $lastOut?->format('H:i'),
            'outs' => $outs,
            'minutes' => (int) round($seconds / 60),
        ];
    }

    /** "1 h 25 min", "40 min". */
    public static function minutesLabel(int $minutes): string
    {
        return $minutes >= 60
            ? __(':h h :m min', ['h' => intdiv($minutes, 60), 'm' => $minutes % 60])
            : __(':m min', ['m' => $minutes]);
    }

    private static function validDate(string $value): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
