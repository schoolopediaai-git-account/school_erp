@props([
    // The Livewire method that empties the filters; null for a card without the button.
    'clear' => 'clearFilters',
    // One short line under the row in small muted words, e.g. what an empty date means.
    'hint' => null,
])

{{--
 | The filter card of every fee report (owner, 2026-12-15): one row of compact
 | fields that wraps when it is full. Each field sits in an
 | <x-filter-card.field>, so every report has the same widths. Below the row,
 | under a hairline, one line: the hint and any switch (the footer slot, e.g.
 | "Show cancelled receipts") on the left, Clear filters at its right end
 | (owner: not in the row of fields). On a phone every field takes the whole
 | width.
--}}
<x-card :lift="false" tone="raised" accent="copper" {{ $attributes->only(['dusk', 'id', 'class']) }}>
    <div class="flex flex-wrap items-end gap-x-5 gap-y-4" data-filter-row>
        {{ $slot }}
    </div>

    @if ($clear || filled($hint) || (isset($footer) && $footer->hasActualContent()))
        <div class="mt-4 flex flex-wrap items-center gap-x-6 gap-y-3 border-t border-line-soft pt-3" data-filter-foot>
            @isset($footer)
                {{ $footer }}
            @endisset
            @if (filled($hint))
                <p class="text-xs leading-snug text-ink-muted">{{ $hint }}</p>
            @endif
            @if ($clear)
                <div class="ml-auto">
                    <x-button wire:click="{{ $clear }}" variant="ghost" size="sm" dusk="clear-filters">{{ __('Clear filters') }}</x-button>
                </div>
            @endif
        </div>
    @endif
</x-card>
