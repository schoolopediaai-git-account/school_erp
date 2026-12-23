{{-- One library: nothing to switch, and nothing drawn. --}}
<div class="contents">
    @if ($libraries->count() > 1)
        <div class="relative shrink-0" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
            <button
                type="button"
                @click="open = ! open"
                :aria-expanded="open"
                aria-haspopup="menu"
                class="t-label flex h-12 items-center gap-2 border border-copper px-3 whitespace-nowrap text-copper-text transition-colors hover:bg-surface-tint"
                dusk="library-switcher"
            >
                <span class="text-ink-muted">{{ __('Library') }}:</span>
                <span>{{ $current?->name }}</span>
                <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0" aria-hidden="true">
                    <path d="M1 1.5 6 6.5l5-5" />
                </svg>
            </button>

            <div
                x-show="open"
                x-cloak
                x-transition.opacity.duration.100ms
                role="menu"
                class="absolute top-full right-0 z-40 mt-2 w-64 max-w-[calc(100vw-2rem)] border border-line-strong bg-surface-raised"
            >
                <p class="t-overline border-b border-line-soft px-4 py-3 text-ink-muted">{{ __('Choose a library') }}</p>

                <ul class="max-h-72 overflow-y-auto py-1">
                    @foreach ($libraries as $library)
                        <li wire:key="library-switch-{{ $library->id }}">
                            <button
                                type="button"
                                role="menuitem"
                                wire:click="switchTo({{ $library->id }})"
                                wire:loading.attr="disabled"
                                @class([
                                    'flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left text-body transition-colors',
                                    'bg-copper text-ink-invert' => $current?->id === $library->id,
                                    'text-ink-soft hover:bg-surface-sunk' => $current?->id !== $library->id,
                                ])
                            >
                                <span>{{ $library->name }}</span>
                                <span class="t-num shrink-0 text-sm opacity-70">{{ $library->code }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
