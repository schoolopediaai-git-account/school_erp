{{-- Quick edit: the details the register shows on the row - number, name,
     birth date, RTE, class, board, roll, father and mother - changed without opening
     the full form (owner, 2026-10-10). Everything else stays on Edit. --}}
<x-drawer wire:key="student-quick-edit" close="closeQuickEdit" :label="__('Quick edit - :name', ['name' => $student->fullName()])">
    <x-slot:header>
        <div class="flex items-center gap-4">
            <x-student-photo :student="$student" size="md" />
            <div class="min-w-0 flex-1">
                <p class="t-overline text-ink-muted">{{ __('Quick edit') }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $student->fullName() }}</h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('For everything else, open the full form.') }}</p>
            </div>
            <x-button @click="$dispatch('guide-start', { id: 'students-list-quick-edit' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-quick-edit">{{ __('Show me how') }}</x-button>
        </div>
    </x-slot:header>

    <x-guide id="students-list-quick-edit" :steps="$quickGuide ?? []" :only="true" />

    <form wire:submit.prevent="saveQuickEdit" class="flex flex-col gap-10" novalidate>
        <x-fieldset :title="__('Student')" :note="__('Write the name exactly as on the birth certificate.')" :columns="3" data-guide="quick-student">
            <x-form.field
                name="quick.admission_no"
                :label="__('Admission no')"
                :helper="__('Change it only to correct a mistake.')"
                required
                autocomplete="off"
                maxlength="30"
                wire:model="quick.admission_no"
            />
            <x-form.field name="quick.first_name" :label="__('First name')" required wire:model="quick.first_name" />
            <x-form.field name="quick.middle_name" :label="__('Middle name')" wire:model="quick.middle_name" />
            <x-form.field name="quick.last_name" :label="__('Last name')" required wire:model="quick.last_name" />
            <x-form.date name="quick.dob" :value="$quick['dob'] ?? ''" :label="__('Date of birth')" range="lifetime" required wire:model="quick.dob" />
            <div class="flex items-end pb-1">
                <x-form.checkbox name="quick.is_rte" :label="__('Admission under RTE :percent% quota', ['percent' => \App\Models\School::currentRteQuotaText()])" wire:model="quick.is_rte" />
            </div>
        </x-fieldset>

        <x-fieldset :title="__('Class and board')" :note="__('This session\'s class, section and roll number.')" :columns="2" data-guide="quick-class">
            <x-form.select
                name="quick.school_class_id"
                :label="__('Class')"
                :options="$classes"
                keyed
                required
                wire:model.live="quick.school_class_id"
            />
            {{-- Only the sections this class runs; a new class clears it. --}}
            <x-form.select
                name="quick.section_id"
                :label="__('Section')"
                :options="$quickSections"
                keyed
                :placeholder="empty($quick['school_class_id']) ? __('Pick a class first') : __('No section')"
                :disabled="empty($quick['school_class_id'])"
                :helper="! empty($quick['school_class_id']) && empty($quickSections) ? __('This class has no sections yet. Give it sections in Settings.') : null"
                wire:model="quick.section_id"
            />
            {{-- The boards the school offers, as on the full form. --}}
            <x-form.select
                name="quick.board_code"
                :label="__('Board')"
                :options="$quickBoards"
                keyed
                required
                wire:model="quick.board_code"
            />
            <x-form.field name="quick.roll_no" :label="__('Roll no')" maxlength="10" wire:model="quick.roll_no" />
        </x-fieldset>

        <x-fieldset :title="__('Parents')" :note="__('Changing a parent here changes them for every brother and sister.')" :columns="2" data-guide="quick-parents">
            <x-form.field name="quick.father_name" :label="__('Father\'s name')" required wire:model="quick.father_name" />
            <x-form.phone name="quick.father_mobile" :label="__('Father\'s mobile')" required wire:model="quick.father_mobile" />
            <x-form.field name="quick.mother_name" :label="__('Mother\'s name')" required wire:model="quick.mother_name" />
            <x-form.phone name="quick.mother_mobile" :label="__('Mother\'s mobile')" wire:model="quick.mother_mobile" />
        </x-fieldset>

        {{-- Enter in any field saves, as the Save button does. --}}
        <button type="submit" class="sr-only" tabindex="-1">{{ __('Save') }}</button>
    </form>

    <x-slot:footer>
        <x-button wire:click="saveQuickEdit" wire:loading.attr="disabled" wire:target="saveQuickEdit" data-guide="quick-save">
            <span wire:loading.remove wire:target="saveQuickEdit">{{ __('Save') }}</span>
            <span wire:loading wire:target="saveQuickEdit">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeQuickEdit">{{ __('Cancel') }}</x-button>
        @can('students.view:edit')
            <div class="ml-auto self-center">
                <a href="{{ route('students.edit', $student) }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4 hover:text-copper" data-guide="quick-full">{{ __('Open full form') }}</a>
            </div>
        @endcan
    </x-slot:footer>
</x-drawer>
