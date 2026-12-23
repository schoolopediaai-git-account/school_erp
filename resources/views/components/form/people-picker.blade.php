@props([
    // Id prefix and the error key shown under the picker.
    'name',
    'label',
    // The screen property the search box binds to.
    'search',
    // What is typed now, so the picker knows whether a search has run.
    'term' => '',
    // list<{id, name, label}> - what the search found, already chosen ones left out.
    'results' => [],
    // How many the search found in all, when that is more than is listed.
    'total' => null,
    // The search stopped at a ceiling, so `total` is a floor: "50+".
    'more' => false,
    // list<{id, name, label}> - who is chosen.
    'chosen' => [],
    // Screen methods: add(id), remove(id), clear(), addAll().
    'add',
    'remove',
    'clear',
    'addAll' => null,
    // Whether the list below the box should show at all: a search of two
    // letters or more, or a filter (a class) that lists people by itself.
    'open' => false,
    'placeholder' => null,
    'helper' => null,
    // The noun for the chips' "Remove all" confirmation: "staff", "students".
    'noun' => '',
    // Chips shown before "+N more" folds the rest away.
    'fold' => 12,
    // Found on the left and chosen on the right, as two lists of the same
    // height - for a picker with the whole width of the page.
    'split' => false,
])

@php
    /*
     | A search box that adds people one by one, and the people it added as
     | removable chips.
     |
     | Built for the notice form's "Chosen people", where one notice can go
     | to a single member of staff or to a whole section of students. The
     | chosen list can therefore run to sixty or more, so past `fold` chips
     | the rest fold behind "+N more" instead of pushing the form off screen.
     |
     | Keyboard: Down from the box walks into the results, Up/Down move
     | between them, Enter adds, Escape goes back to the box. Every chip is
     | removed by its own button, which names the person for a screen reader.
     */
    $results = collect($results)->values();
    $chosen = collect($chosen)->values();
    $total ??= $results->count();
    $counted = $more ? $total.'+' : (string) $total;
    $typed = mb_strlen(trim((string) $term)) >= 2;
    // The label may open with the name the line already shows.
    $detailOf = function (array $person): string {
        $detail = (string) ($person['label'] ?? '');
        $detail = str_starts_with($detail, $person['name'].' · ') ? mb_substr($detail, mb_strlen($person['name'].' · ')) : $detail;

        return $detail === $person['name'] ? '' : $detail;
    };
@endphp

<div
    x-data="{
        all: false,
        step(from, by) {
            const items = [...$el.querySelectorAll('[data-pick]')];
            const at = items.indexOf(from) + by;
            if (at < 0) { $refs.box.focus(); return; }
            if (items[at]) items[at].focus();
        },
    }"
    {{ $attributes->merge(['class' => 'flex w-full flex-col gap-3']) }}
>
    <div class="flex items-baseline justify-between gap-3">
        <p class="t-overline text-ink-muted" id="{{ $name }}-label">{{ $label }}</p>
        @if ($chosen->isNotEmpty() && ! $split)
            <p class="t-num text-sm text-ink-muted">{{ trans_choice('{1}1 chosen|[2,*]:count chosen', $chosen->count(), ['count' => $chosen->count()]) }}</p>
        @endif
    </div>

    {{-- Filters that narrow the search (class and section), if any. --}}
    {{ $slot }}

    <div class="flex w-full flex-col gap-2">
        <label for="{{ $name }}-search" class="sr-only">{{ __('Search :what', ['what' => $label]) }}</label>
        <input
            id="{{ $name }}-search"
            type="text"
            inputmode="search"
            role="searchbox"
            x-ref="box"
            autocomplete="off"
            wire:model.live.debounce.350ms="{{ $search }}"
            placeholder="{{ $placeholder ?? __('Type two letters or more…') }}"
            x-on:keydown.down.prevent="step(null, 1)"
            x-on:keydown.enter.prevent="step(null, 1)"
            aria-describedby="{{ $name }}-helper"
            class="u-input"
        />
        <p id="{{ $name }}-helper" class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">
            {{ $helper ?? __('Type two letters or more, then pick from the list.') }}
        </p>
    </div>

    @if ($split)
        <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
    @endif

    @if ($open)
        <div class="flex min-w-0 flex-col border border-line-soft {{ $split ? 'max-h-[400px]' : '' }}" wire:loading.class="opacity-60" wire:target="{{ $search }}">
            @if ($results->isNotEmpty())
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line-soft bg-surface-sunk px-3 py-2 {{ $split ? 'min-h-14 shrink-0' : '' }}">
                    <p class="t-overline text-ink-muted">
                        @if ($more || $total > $results->count())
                            {{ __('Showing :shown of :total', ['shown' => $results->count(), 'total' => $counted]) }}
                        @else
                            {{ trans_choice('{1}1 found|[2,*]:count found', $total, ['count' => $total]) }}
                        @endif
                    </p>
                    @if ($addAll && $total > 1)
                        <x-button size="sm" variant="ghost" wire:click="{{ $addAll }}" wire:loading.attr="disabled" wire:target="{{ $addAll }}">
                            {{ __('Add all :count', ['count' => $counted]) }}
                        </x-button>
                    @endif
                </div>

                <ul class="flex flex-col overflow-y-auto {{ $split ? 'min-h-0 flex-1 overscroll-contain' : 'max-h-72' }}" role="list" aria-labelledby="{{ $name }}-label">
                    @foreach ($results as $person)
                        <li wire:key="{{ $name }}-found-{{ $person['id'] }}" class="shrink-0 border-b border-line-soft last:border-b-0">
                            <button
                                type="button"
                                data-pick
                                wire:click="{{ $add }}({{ (int) $person['id'] }})"
                                x-on:click="$refs.box.focus()"
                                x-on:keydown.down.prevent="step($el, 1)"
                                x-on:keydown.up.prevent="step($el, -1)"
                                x-on:keydown.escape.prevent="$refs.box.focus()"
                                class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                            >
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-medium text-ink">{{ $person['name'] }}</span>
                                    @php $detail = $detailOf($person); @endphp
                                    @if ($detail !== '')
                                        <span class="t-num block truncate text-sm text-ink-muted">{{ $detail }}</span>
                                    @endif
                                </span>
                                <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">+ {{ __('Add') }}</span>
                                <span class="sr-only">{{ __('Add :name', ['name' => $person['name']]) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @elseif ($typed)
                <p class="px-3 py-3 text-body text-ink-muted">{{ __('Nobody else matches “:term”.', ['term' => trim((string) $term)]) }}</p>
            @else
                <p class="px-3 py-3 text-body text-ink-muted">{{ __('Nobody left to add here.') }}</p>
            @endif
        </div>
    @elseif ($split)
        <p class="border border-line-soft px-3 py-4 text-body text-ink-muted">{{ __('Choose a filter or type a name to see students.') }}</p>
    @endif

    @if ($split)
        <div class="flex max-h-[400px] min-w-0 flex-col border border-line-soft">
            <div class="flex min-h-14 shrink-0 flex-wrap items-center justify-between gap-2 border-b border-line-soft bg-surface-sunk px-3 py-2">
                <p class="t-overline text-ink-muted">{{ trans_choice('{0}Nobody chosen yet|{1}1 chosen|[2,*]:count chosen', $chosen->count(), ['count' => $chosen->count()]) }}</p>
                @if ($chosen->isNotEmpty())
                    <x-button size="sm" variant="ghost-danger" wire:click="{{ $clear }}"
                        wire:confirm="{{ __('Take all :count chosen :noun off this notice?', ['count' => $chosen->count(), 'noun' => $noun]) }}">
                        {{ __('Remove all') }}
                    </x-button>
                @endif
            </div>
            @if ($chosen->isNotEmpty())
                <ul class="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain" role="list" aria-label="{{ __('Chosen :what', ['what' => $label]) }}">
                    @foreach ($chosen as $person)
                        @php $detail = $detailOf($person); @endphp
                        <li wire:key="{{ $name }}-chosen-{{ $person['id'] }}" class="flex shrink-0 items-center gap-3 border-b border-line-soft px-3 py-2.5 last:border-b-0">
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium text-ink">{{ $person['name'] }}</span>
                                @if ($detail !== '')
                                    <span class="t-num block truncate text-sm text-ink-muted">{{ $detail }}</span>
                                @endif
                            </span>
                            <button
                                type="button"
                                wire:click="{{ $remove }}({{ (int) $person['id'] }})"
                                class="flex h-8 w-8 shrink-0 items-center justify-center text-ink-muted transition-colors hover:bg-error-fill hover:text-error"
                                aria-label="{{ __('Remove :name', ['name' => $person['name']]) }}"
                            >&times;</button>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="px-3 py-3 text-body text-ink-muted">{{ __('Those you add are listed here.') }}</p>
            @endif
        </div>
        </div>
    @elseif ($chosen->isNotEmpty())
        <div class="flex flex-col gap-2">
            <ul class="flex flex-wrap gap-2" role="list" aria-label="{{ __('Chosen :what', ['what' => $label]) }}">
                @foreach ($chosen as $i => $person)
                    <li
                        wire:key="{{ $name }}-chip-{{ $person['id'] }}"
                        @if ($i >= $fold) x-show="all" x-cloak @endif
                        class="inline-flex max-w-full items-center border border-line bg-surface-sunk text-sm text-ink"
                        title="{{ $person['label'] ?? $person['name'] }}"
                    >
                        <span class="min-w-0 truncate py-1 pl-2.5">{{ $person['name'] }}</span>
                        <button
                            type="button"
                            wire:click="{{ $remove }}({{ (int) $person['id'] }})"
                            class="flex h-8 w-8 shrink-0 items-center justify-center text-ink-muted transition-colors hover:bg-error-fill hover:text-error"
                            aria-label="{{ __('Remove :name', ['name' => $person['name']]) }}"
                        >&times;</button>
                    </li>
                @endforeach
            </ul>

            <div class="flex flex-wrap items-center gap-3">
                @if ($chosen->count() > $fold)
                    <x-button size="sm" variant="ghost" x-on:click="all = ! all" x-bind:aria-expanded="all">
                        <span x-show="! all">{{ __('+:count more', ['count' => $chosen->count() - $fold]) }}</span>
                        <span x-show="all" x-cloak>{{ __('Show fewer') }}</span>
                    </x-button>
                @endif
                <x-button size="sm" variant="ghost-danger" wire:click="{{ $clear }}"
                    wire:confirm="{{ __('Take all :count chosen :noun off this notice?', ['count' => $chosen->count(), 'noun' => $noun]) }}">
                    {{ __('Remove all') }}
                </x-button>
            </div>
        </div>
    @endif

    @error($name)
        <p id="{{ $name }}-error" class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
