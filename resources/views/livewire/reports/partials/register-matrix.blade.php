{{-- The month sheet is one white card: the key, then the matrix running to
     the card's edges. Amber: the controls card above is copper. --}}
<x-card tone="raised" accent="amber">
    {{-- The key, so a letter in a cell never has to be guessed. --}}
    <div class="flex flex-wrap gap-2" aria-label="{{ __('Key') }}">
        @foreach ($codes as $code)
            <span class="t-overline border px-2 py-1 {{ \App\Support\Attendance\AttendanceStatus::chipClasses($code) }}">{{ $code }} · {{ \App\Support\Attendance\AttendanceStatus::label($code) }}</span>
        @endforeach
        <span class="t-overline border border-line bg-surface-sunk px-2 py-1 text-ink-muted">– · {{ __('Sunday or holiday') }}</span>
    </div>

    @if ($register['rows'] === [])
        <div class="mt-4 flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
            <p class="t-overline text-ink-muted">{{ __('Nobody on this register') }}</p>
            <p class="max-w-prose text-body leading-6 text-ink-soft">{{ __('Choose a class and section with students on the roll, or the staff.') }}</p>
        </div>
    @else
        {{-- Matrix screen: scrolls sideways at every width, the name column
             stays put (ADR-018). --}}
        <div class="-mx-6 mt-4 -mb-6 overflow-x-auto" wire:loading.class="opacity-60">
            <table class="w-full border-collapse text-sm">
                <thead>
                    <tr class="bg-surface-sunk">
                        <th class="t-overline sticky left-0 z-10 min-w-56 border-r border-line bg-surface-sunk px-6 py-2 text-left font-medium text-ink-muted">{{ __('Name') }}</th>
                        @foreach ($register['days'] as $day)
                            {{-- A closed day is data-closed: the heading's deeper brand shade (app.css). --}}
                            <th
                                class="px-0 py-2 text-center font-normal"
                                @if ($day['closed']) data-closed @endif
                                title="{{ $day['date']->translatedFormat('D, j M') }}{{ $day['closed'] ? ' — '.$day['closed'] : '' }}"
                            >
                                <span class="t-num block text-sm text-ink">{{ $day['date']->format('j') }}</span>
                                <span class="t-overline block text-sm text-ink-muted">{{ mb_substr($day['date']->translatedFormat('D'), 0, 2) }}</span>
                            </th>
                        @endforeach
                        @foreach ($codes as $code)
                            <th class="t-overline border-l border-line px-2 py-2 text-center font-medium text-ink-muted">{{ $code }}</th>
                        @endforeach
                        <th class="t-overline border-l border-line px-6 py-2 text-right font-medium text-ink-muted">%</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($register['rows'] as $row)
                        @php $low = \App\Support\Attendance\AttendanceStatus::isLow($row['percent']); @endphp
                        <tr wire:key="reg-{{ $row['id'] }}" class="u-row border-b border-line-soft last:border-0">
                            <th scope="row" class="sticky left-0 z-10 min-w-56 border-r border-line bg-surface-raised px-6 py-2 text-left font-normal">
                                <span class="block truncate font-medium text-ink">
                                    @if ($row['roll'])<span class="t-num mr-1 text-sm text-ink-muted">{{ $row['roll'] }}.</span>@endif
                                    {{ $row['name'] }}
                                </span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['code'] }}</span>
                            </th>
                            @foreach ($register['days'] as $day)
                                @php $mark = $row['marks'][$day['date']->toDateString()] ?? null; @endphp
                                <td @class(['h-10 min-w-8 px-0.5 text-center', 'bg-line-soft' => $day['closed']])>
                                    @if ($day['closed'])
                                        <span class="text-line-strong" aria-label="{{ $day['closed'] }}">–</span>
                                    @elseif ($mark)
                                        <span
                                            class="t-label inline-flex h-6 min-w-6 items-center justify-center border px-0.5 text-sm {{ \App\Support\Attendance\AttendanceStatus::chipClasses($mark) }}"
                                            title="{{ \App\Support\Attendance\AttendanceStatus::label($mark) }}"
                                        >{{ $mark }}</span>
                                    @endif
                                </td>
                            @endforeach
                            @foreach ($codes as $code)
                                <td class="t-num border-l border-line-soft px-2 text-center text-ink-soft">{{ $row['counts'][$code] ?? 0 }}</td>
                            @endforeach
                            <td class="border-l border-line-soft px-6 text-right whitespace-nowrap">
                                @if ($row['percent'] !== null)
                                    <span @class(['t-num font-medium', 'text-ink' => ! $low, 'text-error' => $low])>{{ number_format($row['percent'], 1) }}</span>
                                    @if ($low)
                                        <span class="t-overline ml-1 bg-error-fill px-1 text-error">{{ __('Low') }}</span>
                                    @endif
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
