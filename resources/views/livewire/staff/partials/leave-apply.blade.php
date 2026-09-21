{{-- Applying on somebody's behalf: the office does this from a paper slip, so
     the fields run in the order the slip is filled in. --}}
{{-- A form panel: amber, with its title inside like every card on the page. --}}
<x-card :lift="false" :title="__('Apply for leave')" tone="raised" accent="amber" aria-label="{{ __('Apply for leave') }}">
    <div class="flex flex-col gap-5">
        <p class="-mt-2 text-sm text-ink-muted">{{ __('Sundays and holidays inside the dates are not counted.') }}</p>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-form.select
                name="form.staff_id"
                wire:model="form.staff_id"
                :label="__('Who')"
                :options="$people->mapWithKeys(fn ($p) => [$p->id => $p->fullName().' · '.$p->employee_code])->all()"
                :placeholder="__('Choose a person')"
                keyed
                required
            />

            <x-form.select
                name="form.leave_type_id"
                wire:model.live="form.leave_type_id"
                :label="__('Kind of leave')"
                :options="$activeTypes->mapWithKeys(fn ($t) => [$t->id => $t->name.($t->isUnlimited() ? '' : ' · '.rtrim(rtrim(number_format((float) $t->days_per_year, 1), '0'), '.').__(' a year'))])->all()"
                :placeholder="__('Choose a kind')"
                keyed
                required
            />

            <x-form.date
                name="form.from_date"
                wire:model.live="form.from_date"
                :label="__('First day')"
                :closed="$holidays"
                closed-sundays
                required
            />

            <x-form.date
                name="form.to_date"
                wire:model="form.to_date"
                :label="__('Last day')"
                :min="$form['from_date']"
                :closed="$holidays"
                closed-sundays
                required
            />
        </div>

        {{-- A half day is one day only, so it only offers itself when the
             dates are a single day. --}}
        @if ($form['from_date'] && $form['from_date'] === $form['to_date'])
            <x-form.select
                name="form.half_day"
                wire:model="form.half_day"
                :label="__('Half day')"
                :options="['' => __('No — the whole day'), 'FIRST' => __('First half'), 'SECOND' => __('Second half')]"
                :placeholder="__('No — the whole day')"
                keyed
                class="sm:max-w-xs"
            />
        @endif

        <x-form.textarea
            name="form.reason"
            wire:model="form.reason"
            :label="__('Reason')"
            rows="2"
            :helper="__('What the application says. Kept with the record.')"
        />

        <div class="flex flex-wrap gap-3">
            <x-button wire:click="apply" wire:loading.attr="disabled">{{ __('Send for approval') }}</x-button>
            <x-button variant="ghost" wire:click="closeApply">{{ __('Cancel') }}</x-button>
        </div>
    </div>
</x-card>
