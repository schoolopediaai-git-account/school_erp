{{--
    The class at a glance (M12-08): each section's pass rate and average, and
    each subject's, read from rpt_exam_results - worked out when the result
    was made, not added up on every page load. It says how old it is, so a
    number that looks stale explains itself.

    Needs $summary (ExamReportService::summary) and $n (the number formatter).
    Closed by default: the tabulation below is what most people came for.
--}}
@php
    $pct = fn ($v) => $v === null ? '—' : $n($v).'%';
@endphp

<details class="group border border-line-soft bg-surface-raised" @if ($summary['sections']->isEmpty()) hidden @endif>
    <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 sm:px-5">
        <span class="t-overline text-ink-muted">{{ __('Class summary') }}</span>
        <span class="flex items-center gap-3 text-sm text-ink-muted">
            @if ($summary['refreshed_at'])
                <span class="hidden sm:inline">{{ __('Figures as of :time', ['time' => $summary['refreshed_at']->format('d/m/Y H:i')]) }}</span>
            @endif
            <span class="transition-transform group-open:rotate-180" aria-hidden="true">▾</span>
        </span>
    </summary>

    <div class="flex flex-col gap-5 border-t border-line-soft px-4 py-4 sm:px-5">
        @if ($summary['refreshed_at'])
            <p class="text-sm text-ink-muted sm:hidden">{{ __('Figures as of :time', ['time' => $summary['refreshed_at']->format('d/m/Y H:i')]) }}</p>
        @endif

        {{-- The class, then each section. --}}
        <table class="w-full border-collapse text-body" data-stack>
            <thead>
                <tr class="bg-surface-sunk text-left">
                    <th class="t-overline px-3 py-2 font-medium text-ink-muted"><span class="sr-only">{{ __('Who') }}</span></th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Appeared') }}</th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Passed') }}</th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Compartment') }}</th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Not passed') }}</th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Pass %') }}</th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Average') }}</th>
                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Highest') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($summary['sections'] as $row)
                    <tr class="border-b border-line-soft" wire:key="sum-sec-{{ $row->id }}">
                        <td class="px-3 py-2 font-medium text-ink" data-cell="identity">
                            {{ $row->section ? __('Section :s', ['s' => $row->section->name]) : __('Whole class') }}
                        </td>
                        <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Appeared') }}">{{ $row->appeared }}</td>
                        <td class="t-num px-3 py-2 text-success md:text-right" data-label="{{ __('Passed') }}">{{ $row->passed }}</td>
                        <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Compartment') }}">{{ $row->compartment ?: '—' }}</td>
                        <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Not passed') }}">{{ ($row->failed + $row->not_eligible) ?: '—' }}</td>
                        <td class="t-num px-3 py-2 font-medium md:text-right" data-label="{{ __('Pass %') }}">{{ $pct($row->passPercent()) }}</td>
                        <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Average') }}">{{ $pct($row->average_percent) }}</td>
                        <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Highest') }}">{{ $pct($row->highest_percent) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        {{-- Subject by subject, for the class or the section being looked at. --}}
        @if ($summary['subjects']->isNotEmpty())
            <table class="w-full border-collapse text-body" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Subject') }}</th>
                        <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Pass %') }}</th>
                        <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Average') }}</th>
                        <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Highest') }}</th>
                        <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Lowest') }}</th>
                        <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Absent') }}</th>
                        <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Grades') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($summary['subjects'] as $row)
                        <tr class="border-b border-line-soft" wire:key="sum-sub-{{ $row->id }}">
                            <td class="px-3 py-2 font-medium text-ink" data-cell="identity">{{ $row->subject?->name }} <x-subject-tag :subject="$row->subject" class="block" /></td>
                            <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Pass %') }}">{{ $pct($row->passPercent()) }}</td>
                            <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Average') }}">{{ $pct($row->average_percent) }}</td>
                            <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Highest') }}">{{ $pct($row->highest_percent) }}</td>
                            <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Lowest') }}">{{ $pct($row->lowest_percent) }}</td>
                            <td class="t-num px-3 py-2 md:text-right" data-label="{{ __('Absent') }}">{{ $row->absent ?: '—' }}</td>
                            <td class="px-3 py-2 text-sm text-ink-soft" data-label="{{ __('Grades') }}">
                                @if ($row->grades)
                                    <span class="flex flex-wrap gap-1.5">
                                        @foreach ($row->grades as $grade => $count)
                                            <span class="t-num bg-surface-sunk px-1.5 py-0.5">{{ $grade }}&nbsp;{{ $count }}</span>
                                        @endforeach
                                    </span>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</details>
