{{-- A parent phoned or walked in: the desk writes the appointment in itself,
     and it is confirmed straight away (appointments-plan.md §5.3). The
     student is picked Class, then Section, then the name - never one list. --}}
<x-drawer wire:key="appointment-drawer" close="closePanel" :label="__('Add appointment')">
    <x-slot:header>
        <div class="min-w-0">
            <p class="t-overline text-ink-muted">{{ __('Add appointment') }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('A parent who phoned or came in') }}</h2>
        </div>
    </x-slot:header>

    <form wire:submit.prevent="saveDesk" class="flex flex-col gap-8" novalidate>
        <x-fieldset :title="__('Student')" :columns="1">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <x-form.select name="pickClass" :label="__('Class')" :options="$classes" keyed :placeholder="__('Choose the class')" wire:model.live="pickClass" dusk="desk-class" />
                <x-form.select name="pickSection" :label="__('Section')" :options="$pickSections" keyed
                    :placeholder="$pickClass !== '' ? __('All sections') : __('Choose the class first')" :disabled="$pickClass === ''" wire:model.live="pickSection" dusk="desk-section" />
                <div class="sm:col-span-2">
                    <x-form.select name="form.student_id" :label="__('Student')" :options="$pickStudents" keyed required
                        :placeholder="$pickClass !== '' ? __('Choose the student') : __('Choose the class first')" :disabled="$pickClass === ''" wire:model="form.student_id" dusk="desk-student" />
                </div>
            </div>
        </x-fieldset>

        <x-fieldset :title="__('The meeting')" :columns="2">
            <x-form.select name="form.meet_with" :label="__('Meet with')" :options="$meetWithOptions" keyed required lookup="appointment_with" :placeholder="__('Choose')" wire:model="form.meet_with" />
            <x-form.select name="form.slot" :label="__('Time slot')" :options="$slotOptions" keyed lookup="appointment_slot" :placeholder="__('Not chosen')" :helper="__('Optional. Fills the time below.')" wire:model.live="form.slot" />
            <x-form.date name="form.confirmed_on" :value="$form['confirmed_on'] ?? null" :label="__('Date')" range="future" required wire:model="form.confirmed_on" />
            <x-form.field name="form.confirmed_time" type="time" :label="__('Time')" required wire:model="form.confirmed_time" />
            <div class="sm:col-span-2">
                <x-form.select name="form.meet_staff_id" :label="__('Who will meet')" :options="$staff" keyed :placeholder="__('Not chosen')" :helper="__('Optional. They get a push on their phone and see it on their dashboard.')" wire:model="form.meet_staff_id" />
            </div>
            <div class="sm:col-span-2">
                <x-form.textarea name="form.reason" :label="__('Why they want to meet')" rows="3" maxlength="500" required wire:model="form.reason" />
            </div>
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button wire:click="saveDesk" wire:loading.attr="disabled" wire:target="saveDesk" dusk="desk-save">
            <span wire:loading.remove wire:target="saveDesk">{{ __('Save and confirm') }}</span>
            <span wire:loading wire:target="saveDesk">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
