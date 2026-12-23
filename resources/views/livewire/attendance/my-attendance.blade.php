{{--
 | Staff -> My attendance (MyAttendance): the login's own month, read only.
 | The month bar and five figures, then one row a day: status, in, out, the
 | Early in / Early out / Late out badges, and how the day was marked
 | (face, location, register...). Below 768 each day is a card.
--}}
@php
    $tones = [
        'P' => 'border-success text-success', 'OD' => 'border-success text-success',
        'L' => 'border-warning text-warning', 'H' => 'border-warning text-warning',
        'LV' => 'border-line-strong text-ink-soft', 'PL' => 'border-line-strong text-ink-soft',
        'A' => 'border-error text-error',
    ];
@endphp
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('My attendance')"
        :subtitle="__('Your own attendance, day by day: when you came in, when you left, and how it was marked. To change a day, ask the office.')"
    />

    @if (! $staff)
        <div class="border-l-[3px] border-l-warning bg-surface-sunk px-5 py-4" data-no-staff>
            <p class="text-body font-medium text-ink">{{ __('This account is not linked to a staff record.') }}</p>
            <p class="mt-1 text-sm text-ink-muted">{{ __('Ask the office to link your login to your staff record.') }}</p>
        </div>
    @else
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:gap-x-(--gutter)">
            {{-- Month bar --}}
            <x-card :lift="false" tone="raised" class="lg:col-span-12">
                <div class="flex flex-wrap items-center gap-3">
                    <x-button variant="ghost" size="sm" wire:click="previous" :disabled="$shown->lte($first)" aria-label="{{ __('Previous month') }}" dusk="my-att-prev">‹</x-button>
                    <p class="min-w-[9rem] text-center text-lead text-ink" data-month>{{ $shown->format('F Y') }}</p>
                    <x-button variant="ghost" size="sm" wire:click="next" :disabled="$shown->gte($last)" aria-label="{{ __('Next month') }}" dusk="my-att-next">›</x-button>
                    <div class="ml-auto w-full sm:w-44">
                        <label for="my-att-month" class="sr-only">{{ __('Month') }}</label>
                        <input id="my-att-month" type="month" class="u-input" wire:model.live="month" min="{{ $first->format('Y-m') }}" max="{{ $last->format('Y-m') }}">
                    </div>
                </div>
            </x-card>

            {{-- Figures --}}
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:col-span-12 lg:grid-cols-5">
                @foreach ($cards as $i => $card)
                    <x-stat :accent="$card['accent']" :index="$i" :label="$card['label']" :value="$card['value']" :note="$card['note']" />
                @endforeach
            </div>

            {{-- Days --}}
            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0 lg:col-span-12" dusk="my-att-days">
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1">
                        <thead>
                            <tr class="border-b border-line bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Date') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Status') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('In') }}</th>
                                <th class="t-overline px-2.5 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Out') }}</th>
                                <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted md:px-6">{{ __('Marked by') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($data['days'] as $day)
                                @php
                                    $date = \Carbon\CarbonImmutable::parse($day['date']);
                                    $future = $date->isFuture() && ! $date->isToday();
                                @endphp
                                <tr wire:key="day-{{ $day['date'] }}" class="u-row border-b border-line-soft align-top last:border-0 {{ $day['closed'] && ! $day['status'] ? 'bg-surface-sunk/50' : '' }}" data-day="{{ $day['date'] }}">
                                    <td class="px-4 py-3 whitespace-nowrap md:px-6" data-cell="identity"><div>
                                        <span class="t-num block font-medium text-ink">{{ $date->format('d/m/Y') }}</span>
                                        <span class="text-sm text-ink-muted">{{ $date->format('l') }}</span></div>
                                    </td>
                                    <td class="px-2.5 py-3" data-label="{{ __('Status') }}"><div>
                                        @if ($day['status'])
                                            <span class="t-overline inline-block border px-1.5 py-0.5 {{ $tones[$day['status']] ?? 'border-line-strong text-ink-soft' }}">{{ $day['status_label'] }}</span>
                                        @elseif ($day['closed'])
                                            <span class="text-sm text-ink-muted">{{ $day['closed'] }}</span>
                                        @elseif ($future)
                                            <span class="text-sm text-ink-muted">—</span>
                                        @else
                                            <span class="text-sm text-ink-muted">{{ __('Not marked') }}</span>
                                        @endif
                                        @if ($day['early_in'] || $day['early_out'] || $day['late_out'])
                                            <span class="mt-1 flex flex-wrap gap-1">
                                                @if ($day['early_in'])<span class="rounded-full border border-copper px-2 text-sm text-copper-text">{{ __('Early in') }}</span>@endif
                                                @if ($day['early_out'])<span class="rounded-full border border-copper px-2 text-sm text-copper-text">{{ __('Early out') }}</span>@endif
                                                @if ($day['late_out'])<span class="rounded-full border border-copper px-2 text-sm text-copper-text">{{ __('Late out') }}</span>@endif
                                            </span>
                                        @endif</div>
                                    </td>
                                    <td class="t-num px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('In') }}">{{ $day['check_in'] ?? '—' }}</td>
                                    <td class="px-2.5 py-3 whitespace-nowrap text-ink" data-label="{{ __('Out') }}"><div>
                                        <span class="t-num">{{ $day['check_out'] ?? '—' }}</span>
                                        @if ($day['check_out'] && $day['check_out_auto'])
                                            <span class="block text-sm text-ink-muted">{{ __('Closed at school end') }}</span>
                                        @endif</div>
                                    </td>
                                    <td class="px-4 py-3 text-sm text-ink-soft md:px-6" data-label="{{ __('Marked by') }}">{{ $day['source'] ? ($sources[$day['source']] ?? $day['source']) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-card>
        </div>
    @endif
</div>
