{{-- Inventory setup: add or edit a store (M19-19). --}}
<x-drawer wire:key="setup-drawer" close="closeDrawer" :label="$editingId ? __('Edit store') : __('Add store')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Store') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->name : __('Add store') }}</h2>
    </x-slot:header>

    <form wire:submit="saveStore" id="store-form" class="flex flex-col gap-10">
        <x-fieldset :title="__('Store')" :columns="2">
            <x-form.field name="storeForm.name" :label="__('Name')" :placeholder="__('Main store, Lab room')" wire:model="storeForm.name" required autofocus maxlength="100" />
            <x-form.select name="storeForm.incharge_staff_id" :label="__('In charge')" :options="$staffOptions" keyed :placeholder="__('Nobody yet')" :helper="__('The member of staff who looks after it.')" wire:model="storeForm.incharge_staff_id" />
            <div class="sm:col-span-2">
                <x-form.textarea name="storeForm.notes" :label="__('Notes')" rows="2" :helper="__('Where it is, who has the key.')" wire:model="storeForm.notes" />
            </div>
            <x-form.checkbox name="storeForm.is_active" :label="__('In use')" :helper="__('Switched off, it is no longer offered on new entries.')" wire:model="storeForm.is_active" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="store-form" wire:loading.attr="disabled" wire:target="saveStore" dusk="save-store">
            <span wire:loading.remove wire:target="saveStore">{{ __('Save store') }}</span>
            <span wire:loading wire:target="saveStore">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        @if ($editingId)
            <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove" dusk="remove-store">{{ __('Remove') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
