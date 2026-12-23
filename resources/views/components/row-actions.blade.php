@props([
    /*
     | One entry per action, in the order they should read. Each is
     |   label    what the item says
     |   click    a wire:click expression, or
     |   href     a link (wire:navigate unless navigate => false; target
     |            => '_blank' opens it in a new tab)
     |   danger   deletes or removes - shown last in the error colour
     |   confirm  a wire:confirm question, for a click (asked in the app's
     |            own box; red with a Remove button when danger is set)
     |   active   this row is the one being edited right now
     |   can      the ability it needs (`students.view:edit`) - left out,
     |            not greyed, for somebody without it (Settings -> Permissions)
     |   dusk     a dusk hook for the item, for the browser tests
     | A false/null entry is skipped, so a condition can sit inline.
     | Nothing left to offer, nothing is drawn.
     */
    'actions' => [],
    'label' => null,
    // A menu even for one item, so every row of a list carries the same
    // Actions trigger (Fee setup -> Who pays what). Off by default.
    'menu' => false,
    // The trigger is a square "⋯" button (label = what a screen reader
    // hears), for lists that look like a file explorer (Manage E-library).
    'dots' => false,
])

@php
    // Removing comes last, after a rule.
    $actions = collect($actions)
        ->filter()
        ->filter(fn ($a) => empty($a['can']) || \Illuminate\Support\Facades\Gate::allows($a['can']))
        ->sortBy(fn ($a) => ! empty($a['danger']))
        ->values();
    $label ??= __('Actions');
    $active = $actions->contains(fn ($a) => ! empty($a['active']));
    $wire = fn (array $a) => new \Illuminate\View\ComponentAttributeBag(array_filter([
        'href' => $a['href'] ?? null,
        'wire:navigate' => isset($a['href']) && ($a['navigate'] ?? true) ? true : null,
        'target' => $a['target'] ?? null,
        'rel' => isset($a['target']) ? 'noopener' : null,
        'wire:click' => $a['click'] ?? null,
        'wire:confirm' => $a['confirm'] ?? null,
        'data-confirm-danger' => isset($a['confirm']) && ! empty($a['danger']) ? true : null,
        'data-confirm-label' => isset($a['confirm']) && ! empty($a['danger']) ? $a['label'] : null,
        'dusk' => $a['dusk'] ?? null,
    ], fn ($v) => $v !== null));
@endphp

{{-- One action is just its button; a menu of one is a click wasted. --}}
@if ($actions->count() === 1 && ! $menu)
    @php
        $only = $actions->first();
        $attributes = $attributes->merge($wire($only)->getAttributes());
    @endphp
    <x-button
        :variant="! empty($only['danger']) ? 'ghost-danger' : 'ghost'"
        size="sm"
        :href="$only['href'] ?? null"
        :active="isset($only['active']) ? (bool) $only['active'] : null"
        {{ $attributes->except('href') }}
    >{{ $only['label'] }}</x-button>
@elseif ($actions->count() > 1 || ($menu && $actions->isNotEmpty()))
    <div
        x-data="rowActions"
        class="relative inline-flex"
        @keydown.escape.window="close(true)"
        @click.window="outside($event)"
        @scroll.window="close()"
        @resize.window="close()"
        {{ $attributes }}
    >
        <button
            type="button"
            x-ref="trigger"
            @click="toggle()"
            @keydown.arrow-down.prevent="show()"
            aria-haspopup="menu"
            :aria-expanded="open"
            @if ($dots)
                aria-label="{{ $label }}"
                class="inline-flex size-9 shrink-0 items-center justify-center text-ink-muted transition-colors duration-150 hover:bg-surface-tint hover:text-copper-text focus-visible:bg-surface-tint"
                :class="open && 'bg-surface-tint text-copper-text'"
            @else
                @class([
                    'u-btn t-label inline-flex h-9 items-center justify-center gap-2 border px-3',
                    'u-btn-brand border-copper bg-copper text-ink-invert hover:border-copper-deep hover:bg-copper-deep' => $active,
                    'u-btn-light border-line-strong bg-transparent text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text' => ! $active,
                ])
            @endif
        >
            @if ($dots)
                <svg viewBox="0 0 20 20" fill="currentColor" class="size-5" aria-hidden="true">
                    <circle cx="4" cy="10" r="1.75" /><circle cx="10" cy="10" r="1.75" /><circle cx="16" cy="10" r="1.75" />
                </svg>
            @else
                {{ $label }}
                <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 transition-transform duration-150" :class="open && 'rotate-180'" aria-hidden="true">
                    <path d="M1 1.5 6 6.5l5-5" />
                </svg>
            @endif
        </button>

        {{-- On <body>: the table's scroll wrapper would clip it anywhere else. --}}
        <template x-teleport="body">
            <div
                x-ref="menu"
                x-show="open"
                x-cloak
                x-transition.opacity.duration.100ms
                :style="style"
                role="menu"
                aria-label="{{ $label }}"
                @keydown.escape.stop="close(true)"
                @keydown.arrow-down.prevent="move(1)"
                @keydown.arrow-up.prevent="move(-1)"
                @keydown.tab="close()"
                class="fixed z-50 flex min-w-[11rem] flex-col border border-line-strong bg-surface-raised py-1 text-left"
            >
                @foreach ($actions as $action)
                    @if (! empty($action['danger']) && ! $loop->first && empty($actions[$loop->index - 1]['danger']))
                        <span class="my-1 border-t border-line-soft" role="separator"></span>
                    @endif

                    @php
                        $itemClass = 't-label flex w-full items-center gap-2 px-4 py-2.5 text-left text-sm whitespace-nowrap transition-colors duration-150 focus:outline-none '
                            . (! empty($action['danger'])
                                ? 'text-error hover:bg-error-fill focus:bg-error-fill'
                                : (! empty($action['active'])
                                    ? 'bg-surface-tint text-copper-text hover:bg-surface-tint focus:bg-surface-tint'
                                    : 'text-ink hover:bg-surface-tint hover:text-copper-text focus:bg-surface-tint focus:text-copper-text'));
                    @endphp

                    @if (isset($action['href']))
                        <a role="menuitem" tabindex="-1" @click="close()" {{ $wire($action)->merge(['class' => $itemClass]) }}>{{ $action['label'] }}</a>
                    @else
                        <button type="button" role="menuitem" tabindex="-1" @click="close()"
                            @if (! empty($action['active'])) aria-current="true" @endif
                            {{ $wire($action)->merge(['class' => $itemClass]) }}>{{ $action['label'] }}</button>
                    @endif
                @endforeach
            </div>
        </template>
    </div>
@endif
