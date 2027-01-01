@props([
    // The key the screen sorts on (`sortOn('roll')`).
    'column',
    'label',
    // The screen's current sort key and direction.
    'sort' => '',
    'dir' => 'asc',
    'align' => 'left',
])

@php
    /*
     | A column heading that sorts the table. Every sortable heading carries a
     | faint up-and-down pair, so a clerk can tell at a glance which columns
     | sort; the one in use shows a single solid arrow for its direction.
     | aria-sort says the same to a screen reader.
     */
    $active = $sort === $column;
    $next = $active && $dir === 'asc' ? __('descending') : __('ascending');
@endphp

<th {{ $attributes->merge(['class' => 't-overline font-medium']) }}
    @if ($active) aria-sort="{{ $dir === 'asc' ? 'ascending' : 'descending' }}" @endif
>
    {{-- Anything given (a tick box for the whole page) sits before the label. --}}
    @if ($slot->isNotEmpty())
        <span class="inline-flex items-center gap-3">{{ $slot }}
    @endif
    <button
        type="button"
        wire:click="sortOn('{{ $column }}')"
        @class([
            'group inline-flex items-center gap-1.5 capitalize tracking-[inherit] transition-opacity hover:opacity-100',
            'flex-row-reverse' => $align === 'right',
            'opacity-100' => $active,
            'opacity-90' => ! $active,
        ])
        title="{{ __('Sort by :column, :direction', ['column' => $label, 'direction' => $next]) }}"
    >
        <span>{{ $label }}</span>
        <svg viewBox="0 0 10 14" fill="currentColor" class="h-3 w-2.5 shrink-0" aria-hidden="true">
            @if ($active)
                @if ($dir === 'asc')
                    <path d="M5 1 9.5 7h-9z" />
                @else
                    <path d="M5 13 .5 7h9z" />
                @endif
            @else
                <path d="M5 1 8.5 5.5h-7zM5 13 1.5 8.5h7z" class="opacity-45 transition-opacity group-hover:opacity-80" />
            @endif
        </svg>
    </button>
    @if ($slot->isNotEmpty())
        </span>
    @endif
</th>
