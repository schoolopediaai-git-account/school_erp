{{--
 | The lines of a Stock in / Stock out form (EditsStockLines). Included from
 | the form's own view: @include('livewire.inventory.partials.stock-lines').
 |
 | One search box adds items: type two letters of a name or code, Down or
 | Enter walks into the matches, Enter adds one. The cursor then goes to the
 | new line's quantity; Enter moves quantity -> rate -> back to the search
 | box for the next item. Not found: "+ New item" makes it right here.
 |
 | Stock in shows the rate (filled from the last purchase), each line's
 | amount and the total. Stock out shows no money - only how many, against
 | what the store has, in red when it is more.
 |
 | Sale (Sell to a student) does both: how many against the store, and the
 | sale price - read-only unless the component lets it be typed - with the
 | amounts and the total. A kit's line that still needs its size is marked
 | in red with "Choose the size" until one is picked. No "+ New item" there.
--}}
@php
    $mode = $this->stockLineMode();
    $matches = $this->stockLineMatches();
    $problems = $this->stockLineProblems();
    $typed = mb_strlen(trim($itemSearch)) >= 2;
    $trim = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
    $quickUnits = $quickAdding ? $this->stockLineBaseUnits() : [];
    $dueBack = $this->stockLineShowsDueBack();
    $money = $this->stockLineShowsMoney();
    $rateEditable = $this->stockLineRateIsEditable();
    $offersQuickItem = $this->stockLineOffersQuickItem();
@endphp

<div
    class="flex flex-col gap-6"
    x-data="{
        next(el) {
            const fields = [...$root.querySelectorAll('[data-enter]')];
            const at = fields.indexOf(el);
            (fields[at + 1] ?? $refs.itemSearch).focus();
        },
        step(from, by) {
            const items = [...$root.querySelectorAll('[data-match]')];
            const at = items.indexOf(from) + by;
            if (at < 0) { $refs.itemSearch.focus(); return; }
            if (items[at]) items[at].focus();
        },
    }"
    x-on:stock-line-added.window="setTimeout(() => document.getElementById('lines.' + $event.detail.index + '.qty')?.focus(), 60)"
>
    {{-- The lines --}}
    @if ($lines !== [])
        <ol class="flex flex-col border-t border-line-soft" aria-label="{{ __('Items on this entry') }}">
            @foreach ($lines as $i => $line)
                @php $needsSize = empty($line['item_variant_id']); @endphp
                <li wire:key="stock-line-{{ $line['key'] }}" @class([
                    'grid grid-cols-2 gap-x-5 gap-y-4 border-b border-line-soft py-5 sm:grid-cols-12 sm:items-start',
                    'border-l-[3px] border-l-error pl-4' => $needsSize,
                ]) @if ($needsSize) data-needs-size @endif>
                    <div class="col-span-2 min-w-0 sm:col-span-4">
                        <p class="t-overline text-ink-muted">{{ __('Item') }} {{ $i + 1 }}</p>
                        <p class="pt-1 font-medium text-ink">{{ ($line['sizes'] ?? []) !== [] ? ($line['name'] ?? $line['label']) : $line['label'] }}</p>
                        <p class="t-num pt-1 text-sm text-ink-muted">
                            @if ($line['code']){{ $line['code'] }} · @endif
                            @if ($needsSize)
                                {{ __('Choose the size to see the stock') }}
                            @else
                                {{ __('In stock: :qty :unit', ['qty' => $trim($line['in_stock']), 'unit' => $line['base_unit']]) }}
                            @endif
                        </p>
                        @if (($line['sizes'] ?? []) !== [])
                            <div class="pt-3 sm:max-w-48">
                                <x-form.select name="lines.{{ $i }}.item_variant_id" :label="__('Size')" :options="$line['sizes']" :keyed="true" :placeholder="__('Choose the size')" :required="$needsSize" wire:model.live="lines.{{ $i }}.item_variant_id" />
                                @if ($needsSize && ! $errors->has("lines.{$i}.item_variant_id"))
                                    <p class="pt-2 font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ __('Choose the size.') }}</p>
                                @endif
                                @error("lines.{$i}.item_variant_id")
                                    <p class="pt-2 font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                        @endif
                    </div>

                    <div class="col-span-1 sm:col-span-2">
                        <x-form.field
                            name="lines.{{ $i }}.qty"
                            :label="__('How many')"
                            inputmode="decimal"
                            autocomplete="off"
                            data-enter
                            x-on:keydown.enter.prevent="next($el)"
                            wire:model.live.debounce.400ms="lines.{{ $i }}.qty"
                            class="t-num"
                            required
                        />
                        @if (isset($problems[$i]) && ! $errors->has("lines.{$i}.qty"))
                            <p class="pt-2 font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $problems[$i] }}</p>
                        @endif
                    </div>

                    <div class="col-span-1 sm:col-span-2">
                        @if (count($line['units']) > 1)
                            <x-form.select name="lines.{{ $i }}.unit_id" :label="__('Unit')" :options="$line['units']" :keyed="true" wire:model.live="lines.{{ $i }}.unit_id" />
                        @else
                            <p class="t-overline text-ink-muted">{{ __('Unit') }}</p>
                            <p class="t-num pt-3 text-ink">{{ $line['base_unit'] }}</p>
                        @endif
                    </div>

                    @if ($money)
                        <div class="col-span-1 sm:col-span-2">
                            @if ($rateEditable)
                                <x-form.money
                                    name="lines.{{ $i }}.rate"
                                    :label="$mode === 'sale' ? __('Price') : __('Rate')"
                                    data-enter
                                    x-on:keydown.enter.prevent="next($el)"
                                    wire:model.live.debounce.400ms="lines.{{ $i }}.rate"
                                />
                            @else
                                <p class="t-overline text-ink-muted">{{ __('Price') }}</p>
                                @if ((string) $line['rate'] !== '')
                                    <p class="t-num pt-3 text-ink">{{ \App\Support\Fees\Money::rupees((float) $line['rate']) }}</p>
                                @elseif ($needsSize)
                                    <p class="t-num pt-3 text-ink-muted">—</p>
                                @else
                                    <p class="pt-3 font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ __('No price set') }}</p>
                                @endif
                                @error("lines.{$i}.rate")
                                    <p class="pt-2 font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                @enderror
                            @endif
                        </div>
                        <div class="col-span-1 sm:col-span-1">
                            <p class="t-overline text-ink-muted">{{ __('Amount') }}</p>
                            <p class="t-num pt-3 text-ink">{{ \App\Support\Fees\Money::rupees((float) $this->stockLineAmount($i)) }}</p>
                        </div>
                    @elseif ($line['returnable'] && $dueBack)
                        <div class="col-span-2 sm:col-span-3">
                            <x-form.date name="lines.{{ $i }}.due_back_date" range="future" :value="$line['due_back_date']" :label="__('Back by')" wire:model="lines.{{ $i }}.due_back_date" />
                        </div>
                    @endif

                    <div @class(['col-span-2 flex sm:justify-end sm:pt-6', 'sm:col-span-1' => $money || ($line['returnable'] && $dueBack), 'sm:col-span-4' => ! $money && ! ($line['returnable'] && $dueBack)])>
                        <x-button size="sm" variant="ghost-danger" wire:click="removeLine({{ $i }})" wire:loading.attr="disabled" wire:target="removeLine({{ $i }})" aria-label="{{ __('Take :item off', ['item' => $line['label']]) }}">
                            {{ __('Remove') }}
                        </x-button>
                    </div>
                </li>
            @endforeach
        </ol>
    @else
        <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">{{ __('No items yet. Search for the first one below.') }}</p>
    @endif

    @error('lines')
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
    @enderror

    {{-- Adding an item --}}
    <div class="flex flex-col gap-3">
        <label for="stock-item-search" class="t-overline text-ink-muted">{{ $lines === [] ? __('Add an item') : __('Add another item') }}</label>
        <input
            id="stock-item-search"
            type="text"
            inputmode="search"
            role="searchbox"
            autocomplete="off"
            x-ref="itemSearch"
            wire:model.live.debounce.300ms="itemSearch"
            placeholder="{{ __('Type two letters of the name or code…') }}"
            x-on:keydown.down.prevent="step(null, 1)"
            x-on:keydown.enter.prevent="$root.querySelector('[data-match]')?.click()"
            class="u-input"
            dusk="stock-item-search"
        />

        @if ($typed && ! $quickAdding)
            <div class="flex flex-col border border-line-soft" wire:loading.class="opacity-60" wire:target="itemSearch">
                @if ($matches !== [])
                    <ul class="flex max-h-72 flex-col overflow-y-auto" role="list">
                        @foreach ($matches as $match)
                            <li wire:key="stock-match-{{ $match['id'] }}" class="border-b border-line-soft last:border-b-0">
                                <button
                                    type="button"
                                    data-match
                                    wire:click="pickItem({{ $match['id'] }})"
                                    x-on:keydown.down.prevent="step($el, 1)"
                                    x-on:keydown.up.prevent="step($el, -1)"
                                    x-on:keydown.escape.prevent="$refs.itemSearch.focus()"
                                    class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                                >
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-medium text-ink">{{ $match['name'] }}</span>
                                        <span class="t-num block truncate text-sm text-ink-muted">{{ $match['label'] }}</span>
                                    </span>
                                    <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">+ {{ __('Add') }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="px-3 py-3 text-body text-ink-muted">{{ __('No item matches “:term”.', ['term' => trim($itemSearch)]) }}</p>
                @endif
                @if ($offersQuickItem)
                    <div class="border-t border-line-soft bg-surface-sunk px-3 py-2">
                        <x-button size="sm" variant="ghost" wire:click="startQuickItem" wire:loading.attr="disabled" wire:target="startQuickItem" dusk="stock-quick-item">
                            + {{ __('New item “:name”', ['name' => \Illuminate\Support\Str::limit(trim($itemSearch), 40)]) }}
                        </x-button>
                    </div>
                @endif
            </div>
        @endif

        @if ($quickAdding && $offersQuickItem)
            {{-- The smallest item there is: a name, a unit, a rate (§2.3). --}}
            <div class="flex flex-col gap-5 border border-line bg-surface-sunk px-4 py-5" role="group" aria-label="{{ __('New item') }}">
                <p class="t-overline text-ink-muted">{{ __('New item') }}</p>
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-3">
                    <x-form.field name="quickItem.name" :label="__('Name')" wire:model="quickItem.name" required />
                    <x-form.select name="quickItem.unit_id" :label="__('Counted in')" :options="$quickUnits" :keyed="true" wire:model="quickItem.unit_id" required />
                    @if ($mode === 'in')
                        <x-form.money name="quickItem.rate" :label="__('Rate')" wire:model="quickItem.rate" />
                    @endif
                </div>
                <div class="flex flex-wrap gap-3">
                    <x-button size="sm" wire:click="saveQuickItem" wire:loading.attr="disabled" wire:target="saveQuickItem" dusk="stock-quick-save">{{ __('Add item') }}</x-button>
                    <x-button size="sm" variant="ghost" wire:click="cancelQuickItem">{{ __('Cancel') }}</x-button>
                </div>
            </div>
        @endif
    </div>

    @if ($money && $lines !== [])
        <div class="flex items-baseline justify-end gap-3 border-t border-line pt-4">
            <p class="t-overline text-ink-muted">{{ __('Total') }}</p>
            <p class="t-num text-xl font-medium text-ink" aria-live="polite">{{ \App\Support\Fees\Money::rupees((float) $this->stockLinesTotal()) }}</p>
        </div>
    @endif
</div>
