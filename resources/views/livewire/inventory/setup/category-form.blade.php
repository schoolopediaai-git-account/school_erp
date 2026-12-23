{{-- Inventory setup: add or edit a category (M19-19). --}}
<x-drawer wire:key="setup-drawer" close="closeDrawer" :label="$editingId ? __('Edit category') : __('Add category')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Category') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->name : __('Add category') }}</h2>
    </x-slot:header>

    <form wire:submit="saveCategory" id="category-form" class="flex flex-col gap-10">
        <x-fieldset :title="__('Category')" :columns="1">
            <x-form.field name="categoryForm.name" :label="__('Name')" :placeholder="__('Stationery, Uniform, Lab')" wire:model="categoryForm.name" required autofocus maxlength="100" />
            <x-form.checkbox name="categoryForm.is_active" :label="__('In use')" :helper="__('Switched off, it is no longer offered for new items.')" wire:model="categoryForm.is_active" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="category-form" wire:loading.attr="disabled" wire:target="saveCategory" dusk="save-category">
            <span wire:loading.remove wire:target="saveCategory">{{ __('Save category') }}</span>
            <span wire:loading wire:target="saveCategory">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        @if ($editingId)
            <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove" dusk="remove-category">{{ __('Remove') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
