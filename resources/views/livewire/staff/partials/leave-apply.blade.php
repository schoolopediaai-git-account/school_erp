{{-- Applying on somebody's behalf: the office does this from a paper slip, so
     the fields run in the order the slip is filled in. --}}
{{-- A form panel: amber, with its title inside like every card on the page. --}}
<x-card :lift="false" :title="__('Apply for leave')" tone="raised" accent="amber" aria-label="{{ __('Apply for leave') }}" data-guide="leave-apply-form">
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

            <div class="flex flex-col gap-2">
                <x-form.select
                    name="form.leave_type_id"
                    wire:model.live="form.leave_type_id"
                    :label="__('Kind of leave')"
                    :options="$activeTypes->mapWithKeys(fn ($t) => [$t->id => $t->name.($t->isUnlimited() ? '' : ' · '.rtrim(rtrim(number_format((float) $t->days_per_year, 1), '0'), '.').__(' a year'))])->all()"
                    :placeholder="__('Choose a kind')"
                    keyed
                    required
                />
                {{-- The same link the school lists have under their dropdowns. --}}
                <button type="button" wire:click="openQuickType" dusk="leave-quick-type"
                    class="t-label self-start text-sm text-copper-text transition-colors duration-200 hover:text-copper">
                    + {{ __('Add a kind') }}
                </button>
            </div>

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

        {{-- One optional photo or PDF - a doctor's note. Only for somebody
             with "Attach a document to their own leave"; the app-wide size
             guard stops a too-big file in the browser, and LeaveService
             checks the kind and size again on Send. --}}
        @if ($canAttach)
            <div class="flex min-w-0 flex-col gap-2 sm:max-w-xl" wire:key="leave-file">
                <span class="t-overline text-ink-muted">{{ __('Document (optional)') }}</span>

                <input
                    type="file"
                    wire:model="attachment"
                    accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf"
                    aria-label="{{ __('Leave document') }}"
                    aria-describedby="leave-attachment-helper"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                    dusk="leave-attachment"
                />
                <p id="leave-attachment-helper" class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ __('A photo or a PDF, like a doctor’s note.') }}
                    {{ collect($attachmentLimits)->map(fn ($l) => __(':kind up to :max', ['kind' => $l['label'], 'max' => $l['max_label']]))->join(', ') }}.
                </p>
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="attachment">{{ __('Reading file…') }}</p>
                @error('attachment')
                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror

                @if ($attachment && ! $errors->has('attachment'))
                    <x-form.pending-file :file="$attachment" />
                    <button type="button" wire:click="removeAttachment" class="t-label self-start text-sm text-error hover:underline">{{ __('Remove file') }}</button>
                @endif
            </div>
        @endif

        <div class="flex flex-wrap gap-3">
            <x-button wire:click="apply" wire:loading.attr="disabled" wire:target="apply,attachment">{{ __('Send for approval') }}</x-button>
            <x-button variant="ghost" wire:click="closeApply">{{ __('Cancel') }}</x-button>
        </div>
    </div>

    @if ($quickOpen)
        @include('livewire.staff.partials.leave-quick-type')
    @endif
</x-card>
