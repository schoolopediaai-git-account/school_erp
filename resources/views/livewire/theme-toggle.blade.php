<div x-data="{ mode: @js($mode) }" x-on:appearance-saved.window="if ($event.detail.mode) mode = $event.detail.mode">
    @if ($menu)
        {{-- A row of the account menu: below lg the top bar keeps only the account. --}}
        <button
            type="button"
            x-on:click="mode = mode === 'dark' ? 'light' : 'dark'; document.documentElement.dataset.mode = mode; $wire.save(mode)"
            class="flex w-full items-center justify-between gap-3 border-b border-line px-4 py-3 text-left text-body text-ink transition-colors hover:bg-surface-tint"
            role="menuitem"
            :aria-pressed="(mode === 'dark').toString()"
        >
            <span x-text="mode === 'dark' ? @js(__('Light mode')) : @js(__('Dark mode'))">{{ $mode === 'dark' ? __('Light mode') : __('Dark mode') }}</span>
            <svg x-show="mode !== 'dark'" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 text-ink-muted" aria-hidden="true">
                <path d="M15.5 12.5A6.5 6.5 0 0 1 7.5 4.5a6.5 6.5 0 1 0 8 8z" />
            </svg>
            <svg x-show="mode === 'dark'" x-cloak viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 text-ink-muted" aria-hidden="true">
                <circle cx="10" cy="10" r="3.25" />
                <path d="M10 2.5v2M10 15.5v2M2.5 10h2M15.5 10h2M4.7 4.7l1.4 1.4M13.9 13.9l1.4 1.4M15.3 4.7l-1.4 1.4M6.1 13.9l-1.4 1.4" />
            </svg>
        </button>
    @else
    <button
        type="button"
        x-on:click="mode = mode === 'dark' ? 'light' : 'dark'; document.documentElement.dataset.mode = mode; $wire.save(mode)"
        class="grid h-9 w-9 place-items-center border border-line text-ink-muted transition-colors hover:bg-surface-sunk hover:text-ink"
        title="{{ __('Light or dark') }}"
        :title="mode === 'dark' ? @js(__('Switch to light mode')) : @js(__('Switch to dark mode'))"
        :aria-label="mode === 'dark' ? @js(__('Switch to light mode')) : @js(__('Switch to dark mode'))"
        :aria-pressed="(mode === 'dark').toString()"
    >
        {{-- Moon while light: the button says where it goes. --}}
        <svg x-show="mode !== 'dark'" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5" aria-hidden="true">
            <path d="M15.5 12.5A6.5 6.5 0 0 1 7.5 4.5a6.5 6.5 0 1 0 8 8z" />
        </svg>
        <svg x-show="mode === 'dark'" x-cloak viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5" aria-hidden="true">
            <circle cx="10" cy="10" r="3.25" />
            <path d="M10 2.5v2M10 15.5v2M2.5 10h2M15.5 10h2M4.7 4.7l1.4 1.4M13.9 13.9l1.4 1.4M15.3 4.7l-1.4 1.4M6.1 13.9l-1.4 1.4" />
        </svg>
    </button>
    @endif
</div>
