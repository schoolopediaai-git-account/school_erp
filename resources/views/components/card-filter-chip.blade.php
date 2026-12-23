{{--
 | The label over a list that a picked tile has narrowed (PicksACard): the
 | tile's name on a copper band and a "Show all" link that clears it. Put it
 | at the head of the list the tiles narrow, so the reader always knows what
 | the list below is showing.
--}}
@props([
    // The picked tile's name, e.g. "Late fee". Null: nothing is shown.
    'label' => null,
])

@if ($label)
    <p {{ $attributes->merge(['class' => 'flex flex-wrap items-center gap-2']) }}>
        <span class="t-overline bg-copper px-2 py-1 text-ink-invert">{{ __('Showing: :card', ['card' => $label]) }}</span>
        <button type="button" wire:click="clearCard" class="t-label text-sm text-copper-text underline underline-offset-4" dusk="card-clear">{{ __('Show all') }}</button>
    </p>
@endif
