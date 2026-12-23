{{-- One editor for adding and changing: the same rules apply either way, and
     two copies of a form drift. --}}
{{-- It sits edge to edge inside the Kinds of leave card, so its padding
     matches the card's rows (px-6). --}}
<div class="flex flex-col gap-5 border-y border-line bg-surface-tint px-6 py-5" wire:key="type-form-{{ $typeId }}" data-guide="leave-type-form">
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <x-form.field
            name="typeForm.code"
            wire:model="typeForm.code"
            :label="__('Short code')"
            :helper="__('CL, SL, EL — used on the register')"
            required
        />

        <x-form.field
            name="typeForm.name"
            wire:model="typeForm.name"
            :label="__('Name')"
            :helper="__('Casual leave, Sick leave')"
            required
        />

        <x-form.field
            name="typeForm.days_per_year"
            wire:model="typeForm.days_per_year"
            :label="__('Days a year')"
            type="number"
            :helper="__('Leave blank for no limit')"
        />

        <x-form.field
            name="typeForm.document_after_days"
            wire:model="typeForm.document_after_days"
            :label="__('Papers after')"
            type="number"
            :helper="__('Days in one go before a certificate is asked for')"
        />
    </div>

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <x-form.checkbox name="typeForm.is_paid" wire:model="typeForm.is_paid" :label="__('Paid leave')" />
        <x-form.checkbox name="typeForm.half_day_allowed" wire:model="typeForm.half_day_allowed" :label="__('Can be taken as a half day')" />
        <x-form.checkbox name="typeForm.carries_forward" wire:model="typeForm.carries_forward" :label="__('Unused days carry to next year')" />
        <x-form.checkbox name="typeForm.is_active" wire:model="typeForm.is_active" :label="__('Still given')" />
    </div>

    <x-form.field
        name="typeForm.note"
        wire:model="typeForm.note"
        :label="__('Note')"
        :helper="__('Anything the office should remember about this kind of leave')"
    />

    <div class="flex flex-wrap gap-3">
        <x-button wire:click="saveType">{{ __('Save') }}</x-button>
        <x-button variant="ghost" wire:click="closeType">{{ __('Cancel') }}</x-button>
    </div>
</div>
