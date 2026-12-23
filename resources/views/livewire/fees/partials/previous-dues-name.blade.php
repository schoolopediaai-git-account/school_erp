{{--
 | The first cell of a fee row: the head and the instalment - or, for a line
 | of previous year fees (owner 2026-10-24), "Previous year pending fees
 | (2025-26)" with its note - or, for a transport line (owner 2026-11-16),
 | the months it is for. Needs $line (FeeCalculationService::sheet),
 | $previous (AddsPreviousYearDues::previousDuesView) and, where there are
 | transport lines, $transport (AssignsTransportFees::transportView).
--}}
@php
    $prev = $previous['lines'][(int) $line['demand']->id] ?? null;
    // A transport line (owner 2026-11-16): the year's total as one line,
    // with "₹800.00 a month × 12 months" under it in place of an instalment.
    $ride = isset($transport) ? ($transport['lines'][(int) $line['demand']->id] ?? null) : null;
@endphp
@if ($prev !== null)
    <span dusk="previous-dues-line-{{ $line['demand']->id }}">{{ $prev['label'] ?? __('Previous year pending fees (:year)', ['year' => $prev['for_year']]) }}</span>
    @if (filled($prev['note'] ?? null))
        <span class="block text-sm font-normal text-ink-soft">{{ $prev['note'] }}</span>
    @endif
@elseif ($ride !== null)
    <span dusk="transport-line-{{ $line['demand']->id }}">{{ $line['head'] }}</span>
    <span class="block text-sm font-normal text-ink-soft">{{ $ride['detail'] !== '' ? $ride['detail'] : __('For the year') }}</span>
@else
    {{ $line['head'] }}
    <span class="t-overline block text-ink-muted">{{ $line['label'] }}</span>
@endif
