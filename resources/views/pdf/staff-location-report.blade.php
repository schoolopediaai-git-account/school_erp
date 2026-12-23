{{--
    Staff in / out (location) as a printable page - the report on Reports ->
    Staff in / out (location), as the filters leave it. Drawn from the same
    rows the screen shows (StaffLocationReportService). The In / out log is
    A4 on its side, the other two A4 upright. Download Excel on the print
    view reads these tables back (HtmlTableExcel).
--}}
@php use App\Services\StaffLocationReportService as R; @endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 10mm 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .school { text-align: center; }
        .school .name { font-size: 14px; font-weight: bold; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }
        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .period { text-align: center; font-size: 8px; color: #5f6770; margin-top: 3px; }
        .grid { margin-top: 10px; }
        .grid th { text-align: left; font-weight: bold; background: #faf8f5; padding: 3px; border: 1px solid #8b9096; }
        .grid td { padding: 3px; border: 1px solid #c9c4bc; vertical-align: top; }
        .grid .n { white-space: nowrap; }
        .grid .r { text-align: right; white-space: nowrap; }
        .grid .muted { color: #5f6770; }
        .grid .flag { color: #b42318; font-weight: bold; }
        .grid tfoot td { font-weight: bold; }
        .empty { margin-top: 14px; text-align: center; color: #5f6770; }
        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
@if (! empty($letterheadImage))
    @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => $filters['report'] === 'log' ? 277 : 190, 'max' => 30, 'alt' => $school?->name])
@else
    <div class="school">
        <div class="name">{{ $school?->name }}</div>
        @foreach ($letterhead as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ $title }}</div>
<div class="period">{{ $range }}@if ($filters['report'] === 'missing') · {{ $filters['group'] === 'month' ? __('Month by month') : __('Day by day') }}@endif</div>

@if (count($rows) === 0)
    <p class="empty">{{ __('Nothing to show for these dates.') }}</p>
@elseif ($filters['report'] === 'log')
    <table class="grid">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Staff') }}</th>
                <th>{{ __('Date') }}</th>
                <th>{{ __('Time') }}</th>
                <th>{{ __('In / out') }}</th>
                <th style="text-align: right">{{ __('Distance (m)') }}</th>
                <th>{{ __('Phone model') }}</th>
                <th>{{ __('OS') }}</th>
                <th>{{ __('App version') }}</th>
                <th>{{ __('IP address') }}</th>
                <th>{{ __('Sent late') }}</th>
                <th>{{ __('Result') }}</th>
                <th>{{ __('Note') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $event)
                @php $phones = $multi[R::dayKey($event)] ?? 0; @endphp
                <tr>
                    <td class="n muted">{{ $loop->iteration }}</td>
                    <td>{{ $event->staff?->fullName() ?? '—' }}@if ($event->staff?->employee_code) ({{ $event->staff->employee_code }})@endif</td>
                    <td class="n">{{ $event->event_time->format('d/m/Y') }}</td>
                    <td class="n">{{ $event->event_time->format('H:i') }}</td>
                    <td class="n">{{ R::kindLabel($event->kind) }}@if ($event->source === \App\Models\StaffLocationEvent::SOURCE_APP_OPEN) ({{ __('app opened') }})@endif</td>
                    <td class="r">{{ $event->distance_m ?? '' }}</td>
                    <td>{{ $event->device_model }}@if ($phones >= 2) <span class="flag">{{ __(':n phones this day', ['n' => $phones]) }}</span>@endif</td>
                    <td class="n">{{ $event->os_version }}</td>
                    <td class="n">{{ $event->app_version }}</td>
                    <td class="n">{{ $event->ip_address }}</td>
                    <td class="n">{{ $event->sent_late ? __('Yes, got :time', ['time' => $event->received_at?->format('d/m H:i')]) : __('No') }}</td>
                    <td>{{ R::resultLabel($event->result) }}@if ($event->reason) — {{ $event->reason }}@endif</td>
                    <td>{{ $event->note }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p class="foot">{{ __('Ins and outs: :n · Sent late: :late · Days with 2+ phones: :multi', ['n' => number_format($summary['events']), 'late' => number_format($summary['sent_late']), 'multi' => number_format($summary['multi_device_days'])]) }}</p>
@elseif ($filters['report'] === 'missing' && $filters['group'] === 'month')
    <table class="grid">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Staff') }}</th>
                <th>{{ __('Month') }}</th>
                <th style="text-align: right">{{ __('Days') }}</th>
                <th>{{ __('Dates') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td class="n muted">{{ $loop->iteration }}</td>
                    <td>{{ $row['staff'] }}@if ($row['code']) ({{ $row['code'] }})@endif</td>
                    <td class="n">{{ \Illuminate\Support\Carbon::parse($row['month'].'-01')->format('M Y') }}</td>
                    <td class="r">{{ $row['days'] }}</td>
                    <td>{{ $row['dates'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@elseif ($filters['report'] === 'missing')
    <table class="grid">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Staff') }}</th>
                <th>{{ __('Date') }}</th>
                <th>{{ __('Status') }}</th>
                <th>{{ __('Check-in') }}</th>
                <th>{{ __('Check-out (auto)') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td class="n muted">{{ $loop->iteration }}</td>
                    <td>{{ $row['staff'] }}@if ($row['code']) ({{ $row['code'] }})@endif</td>
                    <td class="n">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d/m/Y') }}</td>
                    <td class="n">{{ \App\Support\Attendance\AttendanceStatus::label($row['status']) }}</td>
                    <td class="n">{{ $row['check_in'] }}</td>
                    <td class="n">{{ $row['check_out'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@else
    <table class="grid">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Staff') }}</th>
                <th>{{ __('Date') }}</th>
                <th>{{ __('First in') }}</th>
                <th>{{ __('Last out') }}</th>
                <th style="text-align: right">{{ __('Times out') }}</th>
                <th style="text-align: right">{{ __('Minutes outside') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td class="n muted">{{ $loop->iteration }}</td>
                    <td>{{ $row['staff'] }}@if ($row['code']) ({{ $row['code'] }})@endif</td>
                    <td class="n">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d/m/Y') }}</td>
                    <td class="n">{{ $row['first_in'] }}</td>
                    <td class="n">{{ $row['last_out'] }}</td>
                    <td class="r">{{ $row['outs'] }}</td>
                    <td class="r">{{ $row['minutes'] }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="6">{{ __('Total minutes outside') }}</td>
                <td class="r">{{ $totalMinutes }}</td>
            </tr>
        </tfoot>
    </table>
@endif

<div class="foot">{{ __('Printed :when', ['when' => now()->format('d/m/Y H:i')]) }}</div>
</body>
</html>
