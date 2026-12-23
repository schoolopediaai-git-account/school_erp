{{--
 | Visitor in / Edit visit (VisitorBook). The must-fill boxes first, mobile
 | on top so a returning visitor's name fills itself; then whom they meet -
 | with the class, section and child only when the visitor type works as
 | Parent; then the ID, the photo and a note. Enter saves.
--}}
<x-drawer wire:key="visitor-drawer" close="close" :label="$editing ? __('Edit visit') : __('Visitor in')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Visitor book') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? __('Edit visit of :name', ['name' => $editing->name]) : __('Visitor in') }}</h2>
        <div class="mt-3">
            <x-button @click="$dispatch('guide-start', { id: 'visitor-form' })" variant="ghost" size="sm" dusk="show-me-how-visitor-form">{{ __('Show me how') }}</x-button>
        </div>
    </x-slot:header>

    <x-guide id="visitor-form" :steps="$formGuide" :only="true" />

    <form
        id="visitor-form"
        wire:submit="save"
        class="flex flex-col gap-10"
        {{-- The drawer puts focus on its X; at the gate the first thing typed is the mobile. --}}
        x-init="setTimeout(() => { if (! {{ $editing ? 'true' : 'false' }}) document.getElementById('form.mobile')?.focus() }, 350)"
    >
        <x-fieldset :title="__('Who came')" :columns="2" data-guide="visitor-form-main">
            <div class="flex flex-col gap-1">
                <x-form.phone name="form.mobile" :label="__('Mobile')" wire:model.live.debounce.400ms="form.mobile" dusk="visitor-mobile" />
                @if ($returning !== '')
                    <p class="font-mono text-sm tracking-[0.06em] text-copper-text" dusk="visitor-returning">{{ $returning }}</p>
                @endif
            </div>
            <x-form.field name="form.name" :label="__('Name')" wire:model="form.name" required autocomplete="off" dusk="visitor-name" />
            <x-form.field name="form.people_count" type="number" :label="__('How many people')" wire:model="form.people_count" min="1" max="500" inputmode="numeric" required />
            <x-form.select name="form.visitor_type" :label="__('Visitor type')" :options="$visitorTypes" keyed :placeholder="__('Pick one')" lookup="visitor_type" wire:model.live="form.visitor_type" required dusk="visitor-type" />
            <x-form.select name="form.purpose" :label="__('Why they came')" :options="$purposes" keyed :placeholder="__('Pick one')" lookup="visit_purpose" wire:model.live="form.purpose" required />
            <x-form.date name="form.visited_on" :value="$form['visited_on'] ?? null" :label="__('Date')" range="past" wire:model="form.visited_on" required />
            <div class="grid grid-cols-2 gap-6">
                <x-form.field name="form.in_time" type="time" :label="__('In time')" wire:model="form.in_time" required />
                @if ($editing)
                    <x-form.field name="form.out_time" type="time" :label="__('Out time')" wire:model="form.out_time" :helper="__('Empty = still inside.')" />
                @endif
            </div>
        </x-fieldset>

        @if ($formIsAdmission && $editing && $canEnquire)
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3">
                <p class="text-body text-ink">{{ __('This visitor came about admission. Write it as an enquiry so the school can follow up.') }}</p>
                <x-button variant="ghost" size="sm" :href="route('admissions.enquiries', ['visitor' => $editing->id])" wire:navigate>{{ __('Make an enquiry') }}</x-button>
            </div>
        @elseif ($formIsAdmission && $canEnquire)
            <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink">
                {{ __('Came about admission? After you save, press Make an enquiry on their row to write it as an enquiry.') }}
            </p>
        @endif

        <x-fieldset :title="__('Whom they meet')" :columns="2" data-guide="visitor-form-meet">
            <div class="sm:col-span-2">
                <x-form.select name="form.meet_staff_id" :label="__('Staff member')" :options="$staff" :placeholder="__('Nobody in particular')" wire:model="form.meet_staff_id" />
            </div>
            {{-- Only a parent brings a child: for any other visitor type the
                 three boxes are not shown, and the server keeps no child. --}}
            @if ($formIsParent)
                <x-form.select name="form.class_id" :label="__('Class')" :options="$classes" :placeholder="__('Pick a class')" wire:model.live="form.class_id" :required="! $editing" dusk="visitor-class" />
                <x-form.select
                    name="form.section_id"
                    :label="__('Section')"
                    :options="$sections"
                    keyed
                    :placeholder="($form['class_id'] ?? '') !== '' ? __('Pick a section') : __('Pick a class first')"
                    :disabled="($form['class_id'] ?? '') === ''"
                    :required="! $editing"
                    wire:model.live="form.section_id"
                    dusk="visitor-section"
                />
                <div class="sm:col-span-2">
                    <x-form.select
                        name="form.student_id"
                        :label="__('Child')"
                        :options="$students"
                        :placeholder="($form['section_id'] ?? '') !== '' ? (count($students) > 0 ? __('Pick the child') : __('No students in this section')) : __('Pick a section first')"
                        :disabled="($form['section_id'] ?? '') === '' && ($form['student_id'] ?? '') === ''"
                        required
                        wire:model="form.student_id"
                        dusk="visitor-child"
                    />
                </div>
            @endif
        </x-fieldset>

        <x-fieldset :title="__('ID, photo and note')" :columns="2" data-guide="visitor-form-id">
            <x-form.field
                name="form.id_proof"
                :label="__('ID number (optional)')"
                wire:model="form.id_proof"
                autocomplete="off"
                :helper="$editing && $editing->id_proof_last4
                    ? __('Kept now: XXXX:last. Leave empty to keep it.', ['last' => $editing->id_proof_last4])
                    : __('Only the last 4 digits are kept, never the full number.')"
            />

            <div class="flex min-w-0 flex-col gap-2" wire:key="visitor-photo">
                <span class="t-overline text-ink-muted">{{ __('Photo (optional)') }}</span>
                @if ($photo && ! $errors->has('photo'))
                    <x-form.pending-file :file="$photo" />
                    <div>
                        <button type="button" wire:click="dropPhoto" class="t-label text-sm text-error hover:underline">{{ __('Remove photo') }}</button>
                    </div>
                @else
                    @if ($editing && $editing->hasPhoto())
                        <div class="flex items-center gap-4">
                            <img src="{{ $editing->photoUrl() }}" alt="{{ __('Photo of :name', ['name' => $editing->name]) }}" class="h-20 w-20 border border-line object-cover">
                            @if ($canEdit)
                                <button type="button" wire:click="removeSavedPhoto" class="t-label text-sm text-error hover:underline">{{ __('Take photo off') }}</button>
                            @endif
                        </div>
                    @endif
                    <div class="flex flex-wrap items-center gap-3">
                        {{-- "Take photo" carries `capture`, so a phone opens its camera
                             straight away; capture also hides the gallery on Android,
                             so "Choose file" is the same input without it. --}}
                        <label for="visitor-photo-camera" class="u-btn u-btn-light t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text">
                            {{ __('Take photo') }}
                        </label>
                        <input id="visitor-photo-camera" type="file" accept="image/*" capture="environment" class="sr-only" wire:model="photo" dusk="visitor-photo-camera" />

                        <label for="visitor-photo-file" class="u-btn u-btn-light t-label inline-flex h-9 cursor-pointer items-center border border-line-strong px-3 text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text">
                            {{ __('Choose file') }}
                        </label>
                        <input id="visitor-photo-file" type="file" accept="image/*" class="sr-only" wire:model="photo" dusk="visitor-photo-file" />
                    </div>
                    <p class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('The visitor or their ID card. JPG, PNG or WebP, up to 10 MB.') }}</p>
                @endif
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="photo">{{ __('Reading photo…') }}</p>
                @error('photo')
                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="sm:col-span-2">
                <x-form.textarea name="form.note" :label="__('Note (optional)')" rows="2" wire:model="form.note" />
            </div>
        </x-fieldset>

        {{-- Enter in any box saves. --}}
        <button type="submit" class="sr-only" tabindex="-1">{{ __('Save') }}</button>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="visitor-form" wire:loading.attr="disabled" wire:target="save,photo" dusk="visitor-save">
            <span wire:loading.remove wire:target="save">{{ $editing ? __('Save') : __('Save — visitor is in') }}</span>
            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
        @if ($editing && $canDelete)
            <div class="ml-auto">
                <x-button variant="ghost-danger" wire:click="confirmRemove({{ $editing->id }})" dusk="visitor-remove">{{ __('Remove') }}</x-button>
            </div>
        @endif
    </x-slot:footer>
</x-drawer>
