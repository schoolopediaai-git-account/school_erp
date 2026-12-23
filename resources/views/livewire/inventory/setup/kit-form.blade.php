{{--
 | Inventory setup: add or edit a set (M19-25) - only with inventory.settings.
 | Name, class (optional), the fee head it is paid through (optional, §5.9),
 | and its items: an item and how many - no size; the size is chosen when it
 | is sold or handed over.
--}}
@php
    $typedKit = mb_strlen(trim($kitItemSearch)) >= 2;
@endphp

<x-drawer wire:key="setup-drawer" close="closeDrawer" :label="$editingId ? __('Edit set') : __('Add set')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Set') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->name : __('Add set') }}</h2>
    </x-slot:header>

    <form wire:submit="saveKit" id="kit-form" class="flex flex-col gap-10">
        <x-fieldset :title="__('Set')" :columns="2">
            <x-form.field name="kitForm.name" :label="__('Name')" :placeholder="__('Class 5 uniform set')" wire:model="kitForm.name" required autofocus maxlength="120" />
            <x-form.select name="kitForm.class_id" :label="__('Class')" :options="$classOptions" keyed :placeholder="__('Every class')" :helper="__('Offered first when selling to a student of this class.')" wire:model="kitForm.class_id" />
            <div class="sm:col-span-2">
                <x-form.select name="kitForm.fee_head_id" :label="__('Paid through fee head (optional)')" :options="$feeHeadOptions" keyed :placeholder="__('None — sold at the counter')" wire:model.live="kitForm.fee_head_id" />
                <p class="pt-2 text-sm leading-6 text-ink-muted">
                    {{ ($kitForm['fee_head_id'] ?? '') !== ''
                        ? __('When a student pays this fee at Collect fees, they appear on “Still to give” for this set. The store then hands the items over there — no money is asked again.')
                        : __('Leave empty if the set is only sold at the counter. Choose the fee (such as “Uniform + Books”) if parents pay for it with the fees: once that fee is paid, the student appears on “Still to give”.') }}
                </p>
            </div>
            <div class="sm:col-span-2">
                <x-form.textarea name="kitForm.notes" :label="__('Notes')" rows="2" wire:model="kitForm.notes" />
            </div>
            <x-form.checkbox name="kitForm.is_active" :label="__('In use')" :helper="__('Switched off, it is no longer offered on Sell.')" wire:model="kitForm.is_active" />
        </x-fieldset>

        <x-fieldset :title="__('Items in the set')" :columns="1" :note="__('How many of each - no size. The size is chosen when it is sold or handed over.')">
            <div
                class="flex flex-col gap-5"
                x-data
                x-on:kit-line-added.window="setTimeout(() => document.getElementById('kitLines.' + $event.detail.index + '.qty')?.focus(), 60)"
            >
                @if ($kitLines !== [])
                    <ol class="flex flex-col border-t border-line-soft" aria-label="{{ __('Items in the set') }}">
                        @foreach ($kitLines as $i => $line)
                            <li wire:key="kit-line-{{ $line['item_id'] }}" class="grid grid-cols-2 gap-x-5 gap-y-3 border-b border-line-soft py-4 sm:grid-cols-12 sm:items-start">
                                <div class="col-span-2 min-w-0 sm:col-span-6">
                                    <p class="t-overline text-ink-muted">{{ __('Item') }} {{ $i + 1 }}</p>
                                    <p class="pt-1 font-medium text-ink">{{ $line['name'] }}</p>
                                    @error("kitLines.{$i}.item_id")
                                        <p class="pt-2 font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                                    @enderror
                                </div>
                                <div class="col-span-1 sm:col-span-3">
                                    <x-form.field name="kitLines.{{ $i }}.qty" :label="__('How many (:unit)', ['unit' => $line['unit']])" inputmode="decimal" autocomplete="off" wire:model="kitLines.{{ $i }}.qty" class="t-num" required />
                                </div>
                                <div class="col-span-1 flex justify-end sm:col-span-3 sm:pt-6">
                                    <x-button size="sm" variant="ghost-danger" wire:click="removeKitItem({{ $i }})" aria-label="{{ __('Take :item off', ['item' => $line['name']]) }}">{{ __('Remove') }}</x-button>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @else
                    <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">{{ __('No items yet. Search for the first one below.') }}</p>
                @endif

                @error('kitLines')
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror

                <div class="flex flex-col gap-3">
                    <label for="kit-item-search" class="t-overline text-ink-muted">{{ $kitLines === [] ? __('Add an item') : __('Add another item') }}</label>
                    <input
                        id="kit-item-search"
                        type="text"
                        inputmode="search"
                        role="searchbox"
                        autocomplete="off"
                        wire:model.live.debounce.300ms="kitItemSearch"
                        placeholder="{{ __('Type two letters of the name or code…') }}"
                        x-on:keydown.enter.prevent="$el.parentElement.querySelector('[data-kit-match]')?.click()"
                        x-on:keydown.down.prevent="$el.parentElement.querySelector('[data-kit-match]')?.focus()"
                        class="u-input"
                        dusk="kit-item-search"
                    />
                    @if ($typedKit)
                        <div class="border border-line-soft" wire:loading.class="opacity-60" wire:target="kitItemSearch">
                            @if ($kitMatches !== [])
                                <ul class="flex max-h-72 flex-col overflow-y-auto" role="list">
                                    @foreach ($kitMatches as $match)
                                        <li wire:key="kit-match-{{ $match['id'] }}" class="border-b border-line-soft last:border-b-0">
                                            <button
                                                type="button"
                                                data-kit-match
                                                wire:click="addKitItem({{ $match['id'] }})"
                                                x-on:keydown.down.prevent="$el.closest('li').nextElementSibling?.querySelector('button')?.focus()"
                                                x-on:keydown.up.prevent="($el.closest('li').previousElementSibling?.querySelector('button') ?? document.getElementById('kit-item-search')).focus()"
                                                class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                                            >
                                                <span class="min-w-0 flex-1 truncate font-medium text-ink">{{ $match['name'] }}</span>
                                                <span class="t-num shrink-0 text-sm text-ink-muted">{{ $match['unit'] }}</span>
                                                <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">+ {{ __('Add') }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="px-3 py-3 text-body text-ink-muted">{{ __('No item matches “:term”. Add it on the Items tab first.', ['term' => trim($kitItemSearch)]) }}</p>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="kit-form" wire:loading.attr="disabled" wire:target="saveKit" dusk="save-kit">
            <span wire:loading.remove wire:target="saveKit">{{ __('Save set') }}</span>
            <span wire:loading wire:target="saveKit">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        @if ($editingId)
            <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove" dusk="remove-kit">{{ __('Remove') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
