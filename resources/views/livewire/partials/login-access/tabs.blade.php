{{-- The tabs of a Login access page (staff and parents alike). --}}
@if (count($tabs) > 1)
    {{-- Buttons, not links: the tab is state on this screen and in the URL. --}}
    <nav class="-mb-px -mt-4 flex overflow-x-auto border-b border-line [scrollbar-width:none]" data-guide="tabs" aria-label="{{ __('What to show') }}">
        @foreach (array_intersect_key([
            'sign-in' => __('Sign-in'),
            'pages' => __('Pages'),
            'sessions' => __('Signed in'),
        ], array_flip($tabs)) as $key => $label)
            <button
                type="button"
                wire:click="show('{{ $key }}')"
                aria-pressed="{{ $tab === $key ? 'true' : 'false' }}"
                @class([
                    't-label u-sheen u-sheen-light flex shrink-0 items-center gap-2 border-b-[3px] px-3 py-3 whitespace-nowrap transition-colors duration-200 sm:px-4',
                    'border-b-copper text-ink' => $tab === $key,
                    'border-b-transparent text-ink-muted hover:bg-surface-tint hover:text-ink' => $tab !== $key,
                ])
            >
                {{ $label }}
                @if ($key === 'pages' && count($overrides ?? []) > 0)
                    <span class="t-num bg-amber-fill px-1.5 text-sm text-copper-text">{{ count($overrides) }}</span>
                @endif
            </button>
        @endforeach
    </nav>
@endif
