{{--
 | The pencil in the top bar (M22-08). Nothing at all unless this is the super
 | admin - an editor nobody else can use should not be a button nobody else can
 | press.
--}}
{{-- Skipped by the editor itself: the button that turns the mode off must
     stay a button while the mode is on. --}}
<div data-text-edit-skip>
    @if ($allowed && $menu)
        {{-- A row of the account menu: below lg the top bar keeps only the account. --}}
        <button
            type="button"
            wire:click="toggle"
            class="flex w-full items-center justify-between gap-3 border-b border-line px-4 py-3 text-left text-body transition-colors hover:bg-surface-tint {{ $on ? 'text-copper-text' : 'text-ink' }}"
            role="menuitem"
            aria-pressed="{{ $on ? 'true' : 'false' }}"
        >
            {{ $on ? __('Stop editing the wording') : __('Edit the wording on this screen') }}
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="square" class="h-4 w-4 text-ink-muted" aria-hidden="true">
                <path d="M13.5 3.5l3 3M4 16h3l9-9-3-3-9 9v3z" />
            </svg>
        </button>
    @elseif ($allowed)
        <button
            type="button"
            wire:click="toggle"
            class="grid h-9 w-9 place-items-center border transition-colors {{ $on
                ? 'border-copper bg-copper text-ink-invert'
                : 'border-line text-ink-muted hover:bg-surface-sunk hover:text-ink' }}"
            title="{{ $on ? __('Stop editing the wording') : __('Edit the wording on this screen') }}"
            aria-label="{{ $on ? __('Stop editing the wording') : __('Edit the wording on this screen') }}"
            aria-pressed="{{ $on ? 'true' : 'false' }}"
            dusk="text-edit-toggle"
        >
            {{-- A pencil. --}}
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="square" class="h-5 w-5" aria-hidden="true">
                <path d="M13.5 3.5l3 3M4 16h3l9-9-3-3-9 9v3z" />
            </svg>
        </button>
    @endif
</div>
