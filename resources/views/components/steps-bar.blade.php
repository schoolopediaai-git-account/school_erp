@props([
    // Each step: label, caption, and how to reach it - an href (a page of its
    // own), or an action (a Livewire call on this page, e.g. "goToStep(2)").
    // Neither: drawn, but not open yet.
    'steps',
    'passed' => [],
    'current',
    // What a screen reader calls the bar.
    'label' => null,
])

@php
    /*
     | Steps laid across the top of the page: the same badges, ticks and
     | progress bar as the admission form's stepper (x-form.steps), which runs
     | down the side instead. Across the top leaves the page's own content the
     | full width - exam setup, fee setup.
     |
     | A step is a link to its page, or a button calling the page's own
     | action. One not open yet is drawn, but neither.
     */
    $total = count($steps);
    $passed = array_map('intval', $passed);

    $state = collect($steps)->map(fn (array $item, int $index) => [
        'number' => $index + 1,
        'label' => $item['label'],
        'caption' => $item['caption'] ?? '',
        'href' => $item['href'] ?? null,
        'action' => $item['action'] ?? null,
        'isCurrent' => $index + 1 === $current,
        'isDone' => in_array($index + 1, $passed, true) && $index + 1 !== $current,
        'isPassed' => in_array($index + 1, $passed, true),
    ]);

    $now = $state->firstWhere('isCurrent') ?? $state->first();
    $done = count($passed);
    $percent = (int) round($done / max(1, $total) * 100);
@endphp

<nav {{ $attributes->merge(['class' => 'u-hover-shadow border border-line-soft border-t-[3px] border-t-copper bg-surface-raised']) }} aria-label="{{ $label ?? __('Steps') }}">
    <div class="flex flex-col gap-3 border-b border-line-soft px-4 py-4 sm:px-5">
        <div class="flex items-baseline justify-between gap-3">
            <p class="t-overline text-ink sm:hidden">{{ __('Step :number of :total', ['number' => $now['number'], 'total' => $total]) }}</p>
            <p class="t-overline hidden text-ink sm:block">{{ __('Progress') }}</p>
            <p class="t-num text-sm text-ink-muted">{{ __(':done/:total done', ['done' => $done, 'total' => $total]) }}</p>
        </div>
        <div class="h-1.5 w-full bg-surface-sunk" role="img" aria-label="{{ __(':percent% done', ['percent' => $percent]) }}">
            <div class="u-grow-x h-full bg-copper" style="width: {{ $percent }}%"></div>
        </div>
    </div>

    <ol class="grid" style="grid-template-columns: repeat({{ max(1, $total) }}, minmax(0, 1fr))">
        @foreach ($state as $item)
            @php
                $upcoming = ! $item['isCurrent'] && ! $item['isDone'];
                $open = ($item['href'] || $item['action']) && ! $item['isCurrent'];
                $tag = ! $open ? 'span' : ($item['href'] ? 'a' : 'button');
            @endphp
            <li @class(['relative min-w-0', 'border-l border-line-soft' => ! $loop->first])>
                <{{ $tag }}
                    @if ($tag === 'a') href="{{ $item['href'] }}" wire:navigate @endif
                    @if ($tag === 'button') type="button" wire:click="{{ $item['action'] }}" @endif
                    @if ($item['isCurrent']) aria-current="step" @endif
                    @if (! $item['href'] && ! $item['action'] && ! $item['isCurrent']) aria-disabled="true" @endif
                    title="{{ $item['label'] }}"
                    @class([
                        'group flex h-full w-full flex-col items-center gap-2 border-b-[3px] px-2 py-3 text-center transition-colors sm:flex-row sm:items-start sm:gap-3.5 sm:px-5 sm:py-3.5 sm:text-left',
                        'border-b-copper bg-surface-tint' => $item['isCurrent'],
                        'border-b-copper/40 hover:bg-surface-alt' => $item['isDone'] && ! $item['isCurrent'],
                        'border-b-transparent hover:bg-surface-alt' => $upcoming && ($item['href'] || $item['action']),
                        'border-b-transparent cursor-not-allowed opacity-60' => $upcoming && ! $item['href'] && ! $item['action'],
                    ])
                >
                    <span @class([
                        'grid h-7 w-7 shrink-0 place-items-center border transition-colors',
                        'border-copper bg-copper text-ink-invert' => $item['isCurrent'],
                        'border-copper bg-surface-raised text-copper-text' => $item['isDone'],
                        'border-line-strong bg-surface-raised text-ink-muted group-hover:border-copper group-hover:text-copper-text' => $upcoming,
                    ])>
                        @if ($item['isDone'])
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="square" class="h-3.5 w-3.5" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7"/></svg>
                        @else
                            <span class="t-num text-sm font-medium">{{ $item['number'] }}</span>
                        @endif
                    </span>

                    <span class="min-w-0 sm:pt-0.5">
                        <span @class([
                            'block text-sm leading-5 sm:text-body',
                            'font-medium text-ink' => $item['isCurrent'],
                            'text-ink' => $item['isDone'],
                            'text-ink-soft group-hover:text-ink' => $upcoming,
                        ])>{{ $item['label'] }}</span>
                        @if ($item['caption'])
                            <span class="mt-0.5 hidden text-sm leading-5 text-ink-muted sm:block">{{ $item['caption'] }}</span>
                        @endif
                    </span>
                </{{ $tag }}>
            </li>
        @endforeach
    </ol>
</nav>
