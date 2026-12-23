{{-- Inventory setup: add or edit an item, with its sizes (M19-19). --}}
<x-drawer wire:key="setup-drawer" close="closeDrawer" :label="$editingId ? __('Edit item') : __('Add item')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Item') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->name : __('Add item') }}</h2>
    </x-slot:header>

    <form wire:submit="saveItem" id="item-form" class="flex flex-col gap-10">
        <x-fieldset :title="__('The item')" :note="__('Only the name and the unit are needed. Everything else can be filled in later.')" :columns="2">
            <x-form.field name="itemForm.name" :label="__('Name')" :placeholder="__('Copy 100 pages, School shirt, Chalk')" wire:model="itemForm.name" required autofocus maxlength="150" />
            <x-form.select name="itemForm.unit_id" :label="__('Counted in')" :options="$unitOptions" keyed required :helper="__('Boxes and dozens can still be typed on Stock in.')" wire:model="itemForm.unit_id" />
            <x-form.select name="itemForm.category_id" :label="__('Category')" :options="$categoryOptions" keyed :placeholder="__('No category')" wire:model="itemForm.category_id" />
            <x-form.field name="itemForm.code" :label="__('Code')" :helper="__('Your own short code, if you use one — it can be searched too.')" wire:model="itemForm.code" maxlength="30" />
        </x-fieldset>

        <x-fieldset :title="__('Sizes')" :note="__('For uniforms, shoes and the like: one item with many sizes. Stock is counted size by size. Leave empty when the item has no sizes.')" :columns="1">
            <div class="flex flex-col gap-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="w-full sm:max-w-xs">
                        <x-form.field
                            name="newSize"
                            :label="__('Add a size')"
                            :placeholder="__('28, or 26, 28, 30')"
                            :helper="__('Type one or many with commas, then press Enter.')"
                            wire:model="newSize"
                            wire:keydown.enter.prevent="addSize"
                            maxlength="200"
                            autocomplete="off"
                        />
                    </div>
                    <x-button size="sm" variant="ghost" wire:click="addSize" wire:loading.attr="disabled" wire:target="addSize" dusk="add-size">{{ __('Add size') }}</x-button>
                </div>

                @if ($sizes === [])
                    <p class="text-body text-ink-muted">{{ __('No sizes — stock is counted for the item as a whole.') }}</p>
                @else
                    <ul class="flex flex-wrap items-center gap-2" aria-label="{{ __('Sizes') }}">
                        @foreach ($sizes as $i => $size)
                            @php $stocked = in_array(mb_strtolower($size), $stockedSizes, true); @endphp
                            <li wire:key="size-{{ $i }}-{{ $size }}" class="t-label inline-flex items-center gap-2 rounded-full border border-copper bg-surface-tint py-1 pr-1 pl-3 text-copper-text">
                                <span class="t-num">{{ $size }}</span>
                                @if ($stocked)
                                    <span class="px-2 text-ink-muted" title="{{ __('In stock — cannot be taken off') }}">{{ __('In stock') }}</span>
                                @else
                                    <button type="button" class="flex h-6 w-6 items-center justify-center rounded-full hover:bg-copper hover:text-ink-invert" wire:click="removeSize({{ $i }})" aria-label="{{ __('Remove size :size', ['size' => $size]) }}">×</button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @error('sizes')
                    <p class="font-mono text-sm leading-5 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
                @error('sizes.*')
                    <p class="font-mono text-sm leading-5 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </x-fieldset>

        <x-fieldset :title="__('Rates and reminder')" :columns="3">
            <x-form.money name="itemForm.purchase_rate" :label="__('Buying rate')" :helper="__('Filled in from Stock in. The stock’s value uses the average rate.')" wire:model="itemForm.purchase_rate" placeholder="" />
            <x-form.money name="itemForm.sale_rate" :label="__('Selling rate')" :helper="__('Only if the school sells it to students.')" wire:model="itemForm.sale_rate" placeholder="" />
            <x-form.field name="itemForm.reorder_level" :label="__('Remind me below')" inputmode="decimal" :helper="__('Shown as low stock when it falls under this, such as 10.')" wire:model="itemForm.reorder_level" />
        </x-fieldset>

        <x-fieldset :title="__('More')" :columns="1">
            <x-form.checkbox name="itemForm.is_returnable" :label="__('It comes back after use')" :helper="__('Like a microscope or a cricket bat. Leave off for things used up, like chalk.')" wire:model="itemForm.is_returnable" />
            <x-form.checkbox name="itemForm.is_active" :label="__('In use')" :helper="__('Switched off, it stops showing on new entries but keeps its stock and history.')" wire:model="itemForm.is_active" />
            <x-form.textarea name="itemForm.notes" :label="__('Notes')" rows="2" wire:model="itemForm.notes" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="item-form" wire:loading.attr="disabled" wire:target="saveItem" dusk="save-item">
            <span wire:loading.remove wire:target="saveItem">{{ $editingId ? __('Save changes') : __('Save item') }}</span>
            <span wire:loading wire:target="saveItem">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        @if ($editingId)
            <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove" dusk="remove-item">{{ __('Remove') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
