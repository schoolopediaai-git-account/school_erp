{{-- Inventory setup: add or edit a unit - a plain one, or a pack of one (M19-19). --}}
@php
    $baseId = (string) ($unitForm['base_unit_id'] ?? '');
    $baseCode = $baseId !== '' ? (string) ($baseCodes[(int) $baseId] ?? '') : '';
    $packCode = trim((string) ($unitForm['code'] ?? '')) ?: __('pack');
    $factor = trim((string) ($unitForm['factor'] ?? ''));
@endphp

<x-drawer wire:key="setup-drawer" close="closeDrawer" :label="$editingId ? __('Edit unit') : __('Add unit')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Unit') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->code.' · '.$editing->name : __('Add unit') }}</h2>
    </x-slot:header>

    <form wire:submit="saveUnit" id="unit-form" class="flex flex-col gap-10">
        <x-fieldset :title="__('Unit')" :columns="2">
            <x-form.field name="unitForm.code" :label="__('Short name')" :placeholder="__('pcs, box, kg')" :helper="__('What is shown beside a quantity: 10 pcs.')" wire:model.live.debounce.400ms="unitForm.code" required autofocus maxlength="12" />
            <x-form.field name="unitForm.name" :label="__('Full name')" :placeholder="__('Pieces, Box of 10, Kilogram')" wire:model="unitForm.name" required maxlength="60" />
        </x-fieldset>

        <x-fieldset :title="__('Is it a pack of another unit?')" :note="__('A box of 10 pcs, a dozen of 12 pcs. Leave it as a plain unit for pcs, kg, litre.')" :columns="2">
            <x-form.select name="unitForm.base_unit_id" :label="__('Counted in')" :options="$baseOptions" keyed :placeholder="__('No — a plain unit')" wire:model.live="unitForm.base_unit_id" />
            @if ($baseId !== '')
                <x-form.field name="unitForm.factor" :label="__('How many in one :pack', ['pack' => $packCode])" inputmode="decimal" :placeholder="__('10')" wire:model.live.debounce.400ms="unitForm.factor" required />
                <p class="t-num border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink sm:col-span-2" role="status">
                    {{ $factor !== '' && is_numeric($factor)
                        ? __('1 :pack = :factor :base', ['pack' => $packCode, 'factor' => $factor, 'base' => $baseCode])
                        : __('1 :pack = how many :base?', ['pack' => $packCode, 'base' => $baseCode]) }}
                </p>
            @endif
        </x-fieldset>

        <x-fieldset :title="__('More')" :columns="1">
            <x-form.checkbox name="unitForm.allows_fraction" :label="__('Can be counted in parts')" :helper="__('Like 1.5 kg or 0.5 litre. Leave off for pcs and boxes.')" wire:model="unitForm.allows_fraction" />
            <x-form.checkbox name="unitForm.is_active" :label="__('In use')" :helper="__('Switched off, it is no longer offered for new items.')" wire:model="unitForm.is_active" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="unit-form" wire:loading.attr="disabled" wire:target="saveUnit" dusk="save-unit">
            <span wire:loading.remove wire:target="saveUnit">{{ __('Save unit') }}</span>
            <span wire:loading wire:target="saveUnit">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeDrawer">{{ __('Cancel') }}</x-button>
        @if ($editingId)
            <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove" dusk="remove-unit">{{ __('Remove') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>
