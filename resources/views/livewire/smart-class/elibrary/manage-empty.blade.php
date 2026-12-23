{{--
 | An empty folder (or a note) on Manage E-library: what it is, what to do
 | next, and the button that does it.
 |
 | $title      the short heading
 | $body       one or two plain sentences
 | $primary    [Livewire method, words] for the main button, or null
 | $secondary  [Livewire method, words] for a second, quieter button, or null
--}}
<div class="flex flex-col items-start gap-3 px-4 py-10 sm:px-8" dusk="elibrary-empty">
    <svg viewBox="0 0 20 20" class="size-10 text-line-strong" aria-hidden="true">
        <path fill="currentColor" opacity=".7" d="M2 4h6l2 2h8v10H2z" /><path fill="currentColor" d="M2 8h16v8H2z" />
    </svg>
    <p class="t-overline text-ink-muted">{{ $title }}</p>
    <p class="text-body text-ink-soft">{{ $body }}</p>
    @if (! empty($primary) || ! empty($secondary))
        <div class="flex flex-wrap gap-3 pt-2">
            @if (! empty($primary))
                <x-button wire:click="{{ $primary[0] }}" dusk="empty-primary">{{ $primary[1] }}</x-button>
            @endif
            @if (! empty($secondary))
                <x-button variant="ghost" wire:click="{{ $secondary[0] }}" dusk="empty-secondary">{{ $secondary[1] }}</x-button>
            @endif
        </div>
    @endif
</div>
