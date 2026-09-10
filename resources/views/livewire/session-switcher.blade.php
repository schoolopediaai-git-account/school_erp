<div class="relative shrink-0" x-data="{ open: false }" @click.outside="open = false" @keydown.escape="open = false">
    <button
        type="button"
        @click="open = ! open"
        :aria-expanded="open"
        aria-haspopup="menu"
        @class([
            // whitespace-nowrap: at 360 the school name takes the room it
            // needs and this was wrapping "2026-27" onto two lines.
            't-label flex items-center gap-2 border px-3 py-1.5 whitespace-nowrap transition-colors',
            // Working off the default is a state worth seeing at a glance.
            'border-copper text-copper-text' => ! $followingDefault,
            'border-line-strong text-ink hover:bg-surface-sunk' => $followingDefault,
        ])
        title="{{ $followingDefault ? __('School default session') : __('You have chosen this session yourself') }}"
    >
        <span>{{ $active?->name ?? __('No session') }}</span>
        @unless ($followingDefault)
            <span class="h-1.5 w-1.5 shrink-0 bg-copper" aria-hidden="true"></span>
        @endunless
        <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0" aria-hidden="true">
            <path d="M1 1.5 6 6.5l5-5" />
        </svg>
    </button>

    <div
        x-show="open"
        x-cloak
        x-transition.opacity.duration.100ms
        role="menu"
        class="absolute top-full right-0 z-40 mt-2 w-72 border border-line-strong bg-surface-raised"
    >
        <p class="t-overline border-b border-line-soft px-4 py-3 text-ink-muted">{{ __('Academic session') }}</p>

        <ul class="max-h-72 overflow-y-auto py-1">
            @foreach ($sessions as $session)
                <li>
                    <button
                        type="button"
                        role="menuitem"
                        wire:click="switchTo({{ $session->id }})"
                        @class([
                            'flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left text-[15px] transition-colors',
                            'bg-copper text-ink-invert' => $active?->id === $session->id,
                            'text-ink-soft hover:bg-surface-sunk' => $active?->id !== $session->id,
                        ])
                    >
                        <span>
                            {{ $session->name }}
                            @if ($session->is_locked)
                                <span class="t-overline ml-2 opacity-70">{{ __('Locked') }}</span>
                            @endif
                        </span>
                        @if ($session->is_current)
                            <span class="t-overline shrink-0 opacity-70">{{ __('Default') }}</span>
                        @endif
                    </button>
                </li>
            @endforeach
        </ul>

        <div class="border-t border-line-soft px-4 py-3">
            @if ($followingDefault)
                <p class="text-xs leading-5 text-ink-muted">
                    {{ __('You are following the school default (:name). Choosing another session changes only your own view.', ['name' => $default?->name]) }}
                </p>
            @else
                <p class="text-xs leading-5 text-ink-muted">
                    {{ __('You chose this session yourself. The school default is :name.', ['name' => $default?->name]) }}
                </p>
                <button type="button" wire:click="followDefault" class="t-overline mt-2 text-copper-text hover:text-copper">
                    {{ __('Follow the school default') }}
                </button>
            @endif
        </div>
    </div>
</div>
