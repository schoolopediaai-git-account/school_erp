@props([
    // The number shown.
    'count',
    // The Livewire call that opens what is behind it, e.g. "show('answered', 12)".
    'click',
    // What a screen reader hears: "Show the 26 unanswered questions".
    'label',
])

{{--
    A count in a report that opens the records behind it. Zero has nothing
    behind it, so it stays plain text rather than a button that shows an
    empty list. Figures stay mono so a column of them still lines up.
--}}
@if ((int) $count > 0)
    <button
        type="button"
        wire:click.stop="{{ $click }}"
        aria-label="{{ $label }}"
        title="{{ $label }}"
        {{ $attributes->merge(['class' => 't-num cursor-pointer underline decoration-dotted underline-offset-4 transition-colors hover:text-copper-text hover:decoration-solid focus-visible:text-copper-text']) }}
    >{{ number_format((int) $count) }}</button>
@else
    <span {{ $attributes->merge(['class' => 't-num text-ink-muted']) }}>0</span>
@endif
