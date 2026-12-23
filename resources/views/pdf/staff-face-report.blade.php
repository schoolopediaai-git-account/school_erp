{{--
    Staff face attendance log as a printable page - the tab on Reports ->
    Staff face attendance log, as the filters leave it. Drawn from the same
    rows the screen shows (StaffFaceReportService). Scans are A4 on its side,
    QR refused A4 upright. Photos are not printed. Download Excel on the print
    view reads these tables back (HtmlTableExcel): every cell bordered, the
    school's name centred above.
--}}
@php use App\Services\StaffFaceReportService as R; @endphp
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
        .summary { margin-top: 6px; text-align: center; font-size: 8px; }
        .grid { margin-top: 10px; }
        .grid th { text-align: left; font-weight: bold; background: #faf8f5; padding: 3px; border: 1px solid #8b9096; }
        .grid td { padding: 3px; border: 1px solid #c9c4bc; vertical-align: top; }
        .grid .n { white-space: nowrap; }
        .grid .r { text-align: right; white-space: nowrap; }
        .grid .muted { color: #5f6770; }
        .empty { margin-top: 14px; text-align: center; color: #5f6770; }
        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
@if (! empty($letterheadImage))
    @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => $filters['report'] === 'scans' ? 277 : 190, 'max' => 30, 'alt' => $school?->name])
@else
    <div class="school">
        <div class="name">{{ $school?->name }}</div>
        @foreach ($letterhead as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ $title }}</div>
<div class="period">{{ $range }}</div>

@if ($filters['report'] === 'scans' && $summary)
    <div class="summary">
        {{ __('Face scans') }}: {{ number_format($summary['scans']) }} ·
        {{ __('Marked') }}: {{ number_format($summary['accepted']) }} ·
        {{ __('Not counted') }}: {{ number_format($summary['ignored']) }} ·
        {{ __('Refused') }}: {{ number_format($summary['refused']) }}
    </div>
@endif

@if (count($rows) === 0)
    <p class="empty">{{ __('Nothing to show for these dates.') }}</p>
@elseif ($filters['report'] === 'scans')
    <table class="grid">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Date') }}</th>
                <th>{{ __('Time') }}</th>
                <th>{{ __('Staff') }}</th>
                <th>{{ __('Face ID') }}</th>
                <th>{{ __('Check-in or out') }}</th>
                <th>{{ __('Result') }}</th>
                <th>{{ __('Reason') }}</th>
                <th style="text-align: right">{{ __('Score') }}</th>
                <th style="text-align: right">{{ __('Next score') }}</th>
                <th style="text-align: right">{{ __('Real face') }}</th>
                <th>{{ __('Live check') }}</th>
                <th>{{ __('Taken by') }}</th>
                <th>{{ __('Phone') }}</th>
                <th>{{ __('IP address') }}</th>
                <th style="text-align: right">{{ __('Distance (m)') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $scan)
                <tr>
                    <td class="n muted">{{ $loop->iteration }}</td>
                    <td class="n">{{ $scan->scanned_at->format('d/m/Y') }}</td>
                    <td class="n">{{ $scan->scanned_at->format('H:i') }}</td>
                    <td>@if ($scan->staff){{ $scan->staff->fullName() }}@if ($scan->staff->employee_code) ({{ $scan->staff->employee_code }})@endif @else{{ __('Not recognised') }}@endif</td>
                    <td class="n">{{ $scan->profile?->face_id }}</td>
                    <td class="n">{{ R::kindLabel($scan->kind) }}</td>
                    <td class="n">{{ R::resultLabel($scan->result) }}</td>
                    <td>{{ $scan->reason }}</td>
                    <td class="r">{{ $scan->score !== null ? R::score($scan->score) : '' }}</td>
                    <td class="r">{{ $scan->second_score !== null ? R::score($scan->second_score) : '' }}</td>
                    <td class="r">{{ $scan->spoof_score !== null ? R::score($scan->spoof_score) : '' }}</td>
                    <td class="n">{{ $scan->live_check ? __('Yes') : __('No') }}</td>
                    <td>{{ $scan->user?->name }}</td>
                    <td>{{ R::deviceLabel($scan->user_agent) }}</td>
                    <td class="n">{{ $scan->ip_address }}</td>
                    <td class="r">{{ $scan->distance_m ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@else
    <table class="grid">
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Date') }}</th>
                <th>{{ __('Time') }}</th>
                <th>{{ __('Person') }}</th>
                <th>{{ __('Why refused') }}</th>
                <th>{{ __('Phone') }}</th>
                <th>{{ __('IP address') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $attempt)
                <tr>
                    <td class="n muted">{{ $loop->iteration }}</td>
                    <td class="n">{{ $attempt->created_at?->format('d/m/Y') }}</td>
                    <td class="n">{{ $attempt->created_at?->format('H:i') }}</td>
                    <td>{{ $attempt->user?->name ?? __('Not logged in') }}</td>
                    <td>{{ $attempt->reason }}</td>
                    <td>{{ R::deviceLabel($attempt->user_agent) }}</td>
                    <td class="n">{{ $attempt->ip_address }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<div class="foot">{{ __('Printed :when', ['when' => now()->format('d/m/Y H:i')]) }}</div>
</body>
</html>
