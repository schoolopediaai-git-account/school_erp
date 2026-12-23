{{--
 | The requests (Requests): waiting ones soonest-needed first, or the done
 | ones newest first. One row per request; a card per row on a phone
 | (data-stack). Status always in words.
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

<x-card :title="$show === 'done' ? __('Done') : __('Waiting for the store')" tone="raised" accent="copper" :lift="false" class="min-w-0">
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
        <p class="text-lead text-ink">{{ trans_choice('{0}No requests|{1}1 request|[2,*]:count requests', $rows->total(), ['count' => number_format($rows->total())]) }}</p>
        <div class="w-32"><x-rows-per-page /></div>
    </div>

    @if ($rows->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ $show === 'done' ? __('Nothing yet') : __('All clear') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">
                {{ $show === 'done'
                    ? __('Requests that were given, refused or cancelled will show here.')
                    : __('Nobody is waiting for anything. When a teacher asks for items, it shows here.') }}
            </p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="1" dusk="requests-table">
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Number') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Asked by') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Items') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Needed by') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Status') }}</th>
                        <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="request-{{ $row['id'] }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top" data-cell="identity">
                                <span class="t-num block font-medium text-ink">{{ $row['number'] }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['date']?->copy()->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y') }}</span>
                            </td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('Asked by') }}">
                                <span class="block text-ink">{{ $row['asker'] ?: '—' }}</span>
                                @if ($row['department'])
                                    <span class="t-overline block text-ink-muted">{{ $row['department'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Items') }}">
                                <ul class="flex flex-col gap-0.5" role="list">
                                    @foreach ($row['lines'] as $line)
                                        <li>
                                            {{ $line['label'] }} × <span class="t-num">{{ $line['asked'] }}</span>
                                            @if ($line['any_given'] && $row['status'] !== 'given')
                                                <span class="t-num text-ink-muted">· {{ __('given :qty', ['qty' => $line['given']]) }}</span>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($row['note'])
                                    <p class="pt-1 text-sm text-ink-muted">{{ __('Note: :note', ['note' => $row['note']]) }}</p>
                                @endif
                                @if ($row['refused_reason'])
                                    <p class="pt-1 text-sm text-error">{{ __('Refused: :reason', ['reason' => $row['refused_reason']]) }}</p>
                                @endif
                            </td>
                            <td class="t-num px-4 py-3 align-top whitespace-nowrap" data-label="{{ __('Needed by') }}">
                                @if ($row['needed_by'])
                                    <span @class(['text-error font-medium' => $row['late'], 'text-ink-soft' => ! $row['late']])>{{ $row['needed_by']->format('d/m/Y') }}</span>
                                    @if ($row['late'])
                                        <span class="t-overline block text-error">{{ __('Late') }}</span>
                                    @endif
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('Status') }}">
                                <span class="t-overline inline-block px-2 py-1 whitespace-nowrap {{ $tone[$row['status']] ?? $tone['waiting'] }}">{{ $row['status_label'] }}</span>
                            </td>
                            <td class="px-6 py-3 text-right align-top whitespace-nowrap" data-cell="actions">
                                @if ($row['open'])
                                    <div class="flex flex-wrap justify-end gap-2">
                                        <x-button size="sm" wire:click="give({{ $row['id'] }})" wire:loading.attr="disabled" wire:target="give({{ $row['id'] }})" dusk="request-give-{{ $row['id'] }}">{{ __('Give') }}</x-button>
                                        <x-button size="sm" variant="ghost-danger" wire:click="askRefuse({{ $row['id'] }})" dusk="request-refuse-{{ $row['id'] }}">{{ __('Refuse') }}</x-button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($rows->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $rows->onEachSide(0)->links() }}</div>
        @endif
    @endif
</x-card>
