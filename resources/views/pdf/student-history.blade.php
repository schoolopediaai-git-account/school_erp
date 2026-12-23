{{--
    Student history on paper (owner, 2026-12-06): who the student is, the
    summary, then each year newest first - class and what happened, results,
    attendance, fees with receipts, certificates. A4 portrait. Every table is
    bordered so "Download Excel" on the print view gives bordered sheets.
    Data from StudentHistoryController::print() / StudentHistoryService.
--}}
@php
    use App\Support\Fees\Money;

    $summary = $history['summary'];
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Student history') }} - {{ $student->fullName() }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 13px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 6px; padding: 3px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }

        .grid { margin-top: 6px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 3px 5px; vertical-align: top; }
        .grid th { background: #f1ede8; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; }
        .grid .k { width: 22%; background: #f7f4f0; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; color: #5f6770; }
        .grid tr { page-break-inside: avoid; }

        .year { margin-top: 10px; page-break-inside: avoid; }
        .year h2 { margin: 0; padding: 3px 5px; background: #3a2a20; color: #ffffff; font-size: 10px; }
        .year h3 { margin: 6px 0 0; font-size: 8px; text-transform: uppercase; letter-spacing: .06em; color: #5f6770; }
        .none { margin-top: 3px; color: #5f6770; }

        .foot { margin-top: 8px; font-size: 6.5px; color: #8b9096; }
    </style>
</head>
<body>
    @if (! empty($letterheadImage))
        @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 190, 'max' => 30, 'alt' => $school?->name])
    @else
        <div class="school">
            <div class="name">{{ $school?->name }}</div>
            @foreach ($letterhead as $line)
                <div class="line">{{ $line }}</div>
            @endforeach
        </div>
    @endif

    <div class="band">{{ __('Student history') }}</div>

    <table class="grid">
        <tr>
            <td class="k">{{ __('Student') }}</td>
            <td><strong>{{ $student->fullName() }}</strong>@if ($student->is_rte) ({{ __('RTE') }})@endif</td>
            <td class="k">{{ __('Adm. no') }}</td>
            <td>{{ $student->admission_no }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Parent ID') }}</td>
            <td>{{ $student->family?->code ?? '—' }}</td>
            <td class="k">{{ __('Status') }}</td>
            <td>{{ $summary['status'] ?? '—' }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Joined') }}</td>
            <td>{{ $summary['admitted_on']?->format('d/m/Y') ?? '—' }}@if ($summary['admission_class']) {{ __('in :class', ['class' => $summary['admission_class']]) }}@endif</td>
            <td class="k">{{ __('Class now') }}</td>
            <td>{{ $summary['current_class'] ?? '—' }}@if ($summary['current_session']) ({{ $summary['current_session'] }})@endif</td>
        </tr>
        <tr>
            <td class="k">{{ __('Years in school') }}</td>
            <td>{{ $summary['years'] }}@if ($summary['first_year']) ({{ __('since :year', ['year' => $summary['first_year']]) }})@endif</td>
            <td class="k">{{ __('Fees still due') }}</td>
            <td>{{ Money::rupees($summary['due']) }}</td>
        </tr>
    </table>

    @forelse ($history['years'] as $year)
        <div class="year">
            <h2>
                {{ $year['session']?->name ?? '—' }} · {{ $year['class'] }}@if ($year['section']) / {{ $year['section'] }}@endif
                · {{ __('Roll no') }} {{ $year['roll_no'] ?: '—' }}
                @if ($year['change']) · {{ $year['change'] }}@endif
                · {{ $year['outcome']['label'] }}
            </h2>

            <h3>{{ __('Results') }}</h3>
            @if ($year['results']->isEmpty())
                <div class="none">{{ __('No result made this year.') }}</div>
            @else
                <table class="grid">
                    <thead>
                        <tr>
                            <th>{{ __('Result') }}</th>
                            <th class="n">{{ __('Marks') }}</th>
                            <th class="n">%</th>
                            <th>{{ __('Grade') }}</th>
                            <th>{{ __('Outcome') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($year['results'] as $result)
                            <tr>
                                <td>{{ $result->setup?->title() ?? '—' }}</td>
                                <td class="n">{{ $num($result->obtained) }} / {{ $num($result->max) }}</td>
                                <td class="n">{{ $result->percent !== null ? number_format((float) $result->percent, 2) : '—' }}</td>
                                <td>{{ $result->grade ?: '—' }}</td>
                                <td>{{ \App\Models\Result::statusLabels()[$result->status] ?? $result->status }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            <h3>{{ __('Attendance') }}</h3>
            @if ($year['attendance'] === null)
                <div class="none">{{ __('No attendance marked this year.') }}</div>
            @else
                <table class="grid">
                    <tr>
                        <th>{{ __('Days marked') }}</th>
                        <th>{{ __('Present') }}</th>
                        <th>{{ __('Absent') }}</th>
                        <th>%</th>
                    </tr>
                    <tr>
                        <td class="n">{{ $year['attendance']['days'] }}</td>
                        <td class="n">{{ $num($year['attendance']['present']) }}</td>
                        <td class="n">{{ $year['attendance']['absent'] }}</td>
                        <td class="n">{{ number_format((float) $year['attendance']['percent'], 1) }}</td>
                    </tr>
                </table>
            @endif

            @php $f = $year['fees']; @endphp
            <h3>{{ __('Fees') }}</h3>
            <table class="grid">
                <tr>
                    <th class="n">{{ __('Fees') }}</th>
                    <th class="n">{{ __('From previous year') }}</th>
                    <th class="n">{{ __('Late fee') }}</th>
                    <th class="n">{{ __('Concession') }}</th>
                    <th class="n">{{ __('Waive off') }}</th>
                    <th class="n">{{ __('Payable') }}</th>
                    <th class="n">{{ __('TC / RTE') }}</th>
                    <th class="n">{{ __('Paid') }}</th>
                    <th class="n">{{ __('Moved to next year') }}</th>
                    <th class="n">{{ __('Still due') }}</th>
                </tr>
                <tr>
                    <td class="n">{{ Money::group($f['billed']) }}</td>
                    <td class="n">{{ Money::group($f['carried_in_total']) }}</td>
                    <td class="n">{{ Money::group($f['fine']) }}</td>
                    <td class="n">{{ Money::group($f['concession']) }}</td>
                    <td class="n">{{ Money::group($f['waiver']) }}</td>
                    <td class="n"><strong>{{ Money::group($f['payable']) }}</strong></td>
                    <td class="n">{{ Money::group($f['tc'] + $f['rte']) }}</td>
                    <td class="n">{{ Money::group($f['paid']) }}</td>
                    <td class="n">{{ Money::group($f['carried_out']) }}</td>
                    <td class="n"><strong>{{ Money::group($f['balance']) }}</strong></td>
                </tr>
            </table>
            <p class="none">{{ __('Payable') }}: {{ \App\Services\FeeStandingFigures::note('payable') }}</p>
            @if ($f['receipts']->isNotEmpty())
                <table class="grid">
                    <thead>
                        <tr>
                            <th>{{ __('Receipt') }}</th>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('Mode') }}</th>
                            <th class="n">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($f['receipts'] as $receipt)
                            <tr>
                                <td>{{ $receipt->receipt_no }}@if ($receipt->isCancelled()) ({{ __('Cancelled') }})@endif</td>
                                <td>{{ $receipt->receipt_date?->format('d/m/Y') }}</td>
                                <td>{{ $receipt->mode?->name ?? '—' }}</td>
                                <td class="n">{{ Money::group((float) $receipt->total_amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            <h3>{{ __('Certificates') }}</h3>
            @if ($year['tcs']->isEmpty() && $year['certificates']->isEmpty())
                <div class="none">{{ __('No certificate issued this year.') }}</div>
            @else
                <table class="grid">
                    <thead>
                        <tr>
                            <th>{{ __('Certificate') }}</th>
                            <th>{{ __('Number') }}</th>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($year['tcs'] as $tc)
                            <tr>
                                <td>{{ __('Transfer certificate') }}</td>
                                <td>{{ $tc->number }}</td>
                                <td>{{ $tc->issue_date?->format('d/m/Y') }}</td>
                                <td>{{ $tc->isCancelled() ? __('Cancelled') : __('Issued') }}</td>
                            </tr>
                        @endforeach
                        @foreach ($year['certificates'] as $cc)
                            <tr>
                                <td>{{ __('Character certificate') }}</td>
                                <td>{{ $cc->number }}</td>
                                <td>{{ $cc->issue_date?->format('d/m/Y') }}</td>
                                <td>{{ $cc->isCancelled() ? __('Cancelled') : __('Issued') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    @empty
        <div class="none">{{ __('This student is not in any class in any year yet.') }}</div>
    @endforelse

    <div class="foot">{{ __('Printed :at', ['at' => now()->format('d/m/Y H:i')]) }}</div>
</body>
</html>
