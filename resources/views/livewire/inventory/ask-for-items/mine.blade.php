{{--
 | What I asked for (AskForItems), newest first: one card per request, each
 | with its status in words (never colour alone), what was asked and what
 | was given, and the store's reason when it said no. Phone-first: cards,
 | not a table.
--}}
@php
    $tone = [
        'waiting' => 'bg-surface-sunk text-ink-muted',
        'part_given' => 'bg-warning-fill text-warning',
        'given' => 'bg-success-fill text-success',
        'refused' => 'bg-error-fill text-error',
        'cancelled' => 'bg-surface-sunk text-ink-muted',
    ];
@endphp

<x-card :title="__('What I asked for')" tone="raised" accent="stone" :lift="false">
    @if ($mine === [])
        <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ __('Nothing yet') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">
                {{ $on ? __('You have not asked for anything yet. Tap “Ask for items” to start.') : __('Requests you make will show here.') }}
            </p>
        </div>
    @else
        <ul class="flex flex-col gap-4" role="list" dusk="ask-mine">
            @foreach ($mine as $row)
                <li wire:key="ask-mine-{{ $row['id'] }}" class="flex flex-col gap-3 border border-line-soft bg-surface-raised px-4 py-4 sm:px-5">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="t-num font-medium text-ink">{{ $row['number'] }}</p>
                            <p class="t-overline text-ink-muted">
                                {{ $row['date']?->copy()->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y') }} · {{ $row['for'] }}
                                @if ($row['needed_by'])
                                    · {{ __('Needed by :date', ['date' => $row['needed_by']->format('d/m/Y')]) }}
                                @endif
                            </p>
                        </div>
                        <span class="t-overline px-2 py-1 whitespace-nowrap {{ $tone[$row['status']] ?? $tone['waiting'] }}">{{ $row['status_label'] }}</span>
                    </div>

                    <ul class="flex flex-col gap-1 text-body text-ink-soft" role="list">
                        @foreach ($row['lines'] as $line)
                            <li class="flex flex-wrap justify-between gap-x-4">
                                <span class="min-w-0">{{ $line['label'] }}</span>
                                <span class="t-num whitespace-nowrap">
                                    {{ $line['asked'] }}
                                    @if ($line['given'] !== null && $row['status'] !== 'given')
                                        <span class="text-ink-muted">· {{ __('given :qty', ['qty' => $line['given']]) }}</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>

                    @if ($row['note'])
                        <p class="text-body text-ink-muted">{{ __('Your note: :note', ['note' => $row['note']]) }}</p>
                    @endif

                    @if ($row['refused_reason'])
                        <p class="border-l-[3px] border-l-error bg-error-fill px-3 py-2 text-body text-error">{{ __('Store said: :reason', ['reason' => $row['refused_reason']]) }}</p>
                    @endif

                    @if ($row['can_cancel'])
                        <div>
                            <x-button size="sm" variant="ghost" wire:click="askCancel({{ $row['id'] }})" dusk="ask-cancel-{{ $row['id'] }}">{{ __('Cancel request') }}</x-button>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-card>
