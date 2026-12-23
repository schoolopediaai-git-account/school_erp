{{-- One form for a new complaint and for changing one: the same rules apply
     either way (ComplaintService::save). --}}
@use('App\Models\FrontDesk\Complaint')
@php
    $kind = $form['complainant_type'] ?? Complaint::PARENT;
    $picked = ! empty($form['complainant_id']);
@endphp
<x-drawer wire:key="complaint-drawer" close="closePanel" :label="$editingId ? __('Edit complaint') : __('New complaint')">
    <x-slot:header>
        <div class="flex w-full items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="t-overline text-ink-muted">{{ $editingId ? __('Edit complaint') : __('New complaint') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">
                    {{ $editingId && $editing ? $editing->complainant_name : __('Write down a complaint') }}
                </h2>
            </div>
            <x-button @click="$dispatch('guide-start', { id: 'frontdesk-complaints-form' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-form">{{ __('Show me how') }}</x-button>
        </div>
    </x-slot:header>

    <x-guide id="frontdesk-complaints-form" :steps="$formGuide" :only="true" />

    <form wire:submit.prevent="save" class="flex flex-col gap-8" novalidate>
        <x-fieldset :title="__('Who complained')" :columns="1" data-guide="complaint-who">
            <x-form.radio-group name="form.complainant_type" :label="__('They are a')" :options="$complainantKinds" required wire:model.live="form.complainant_type" />

            @if ($kind === Complaint::PARENT)
                @if ($picked)
                    <div class="flex flex-wrap items-center gap-3 border border-line px-3 py-2" wire:key="parent-picked">
                        <span class="min-w-0 flex-1 text-body text-ink">{{ $form['complainant_name'] }}</span>
                        <button type="button" wire:click="unpickParent" class="t-label text-sm text-ink-soft hover:underline">{{ __('Change') }}</button>
                    </div>
                @else
                    <div class="flex flex-col gap-2" wire:key="parent-search">
                        <x-form.field name="parentSearch" :label="__('Find the parent')" :placeholder="__('Name or mobile')" required autocomplete="off" wire:model.live.debounce.300ms="parentSearch" />
                        <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="parentSearch">{{ __('Searching…') }}</p>
                        @if (mb_strlen(trim($parentSearch)) >= 2)
                            @if ($parentResults === [])
                                <p class="text-sm text-ink-muted">{{ __('No parent found. Check the spelling, or choose Someone else and type the name.') }}</p>
                            @else
                                <ul class="flex flex-col border border-line" role="listbox" aria-label="{{ __('Parents found') }}">
                                    @foreach ($parentResults as $result)
                                        <li wire:key="parent-{{ $result['id'] }}" class="border-b border-line-soft last:border-0">
                                            <button type="button" wire:click="pickParent({{ $result['id'] }})" class="flex w-full flex-col items-start px-3 py-2 text-left transition-colors hover:bg-surface-tint focus-visible:bg-surface-tint focus-visible:outline-none" role="option">
                                                <span class="text-body text-ink">{{ $result['name'] }}</span>
                                                <span class="text-sm text-ink-muted">{{ $result['label'] }}</span>
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        @endif
                        @error('form.complainant_id')
                            <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                @endif
            @elseif ($kind === Complaint::STUDENT)
                {{-- Class, then its section, then the student: never one combined list. --}}
                <div class="grid grid-cols-1 gap-6 sm:grid-cols-2" wire:key="student-pick">
                    <x-form.select name="pickClass" :label="__('Class')" :options="$classes" keyed :placeholder="__('Choose the class')" wire:model.live="pickClass" />
                    <x-form.select name="pickSection" :label="__('Section')" :options="$pickSections" keyed
                        :placeholder="$pickClass ? __('Choose the section') : __('Pick a class first')" :disabled="! $pickClass" wire:model.live="pickSection" />
                    <div class="sm:col-span-2">
                        <x-form.select name="form.complainant_id" :label="__('Student')" :options="$pickStudents" keyed required
                            :placeholder="$pickSection ? __('Choose the student') : __('Pick a section first')" :disabled="! $pickSection" wire:model.live="form.complainant_id" />
                    </div>
                </div>
            @elseif ($kind === Complaint::STAFF)
                <x-form.select name="form.complainant_id" :label="__('Staff member')" :options="$staff" keyed required :placeholder="__('Choose the staff member')" wire:model.live="form.complainant_id" wire:key="staff-pick" />
            @else
                <x-form.field name="form.complainant_name" :label="__('Name')" required maxlength="120" wire:model="form.complainant_name" wire:key="other-name" />
            @endif

            <x-form.phone name="form.mobile" :label="__('Mobile')" :helper="$kind === Complaint::OTHER ? __('Optional') : __('Filled in from their record. You can change it.')" wire:model="form.mobile" />
        </x-fieldset>

        <x-fieldset :title="__('The complaint')" :columns="2" data-guide="complaint-what">
            <x-form.select name="form.type" :label="__('Type')" :options="$types" keyed required lookup="complaint_type" :placeholder="__('What is it about?')" wire:model="form.type" />
            <x-form.select name="form.source" :label="__('Came in by')" :options="$sources" keyed lookup="complaint_source" :placeholder="__('Not given')" wire:model="form.source" />
            <div class="sm:col-span-2">
                <x-form.textarea name="form.description" :label="__('What is the complaint?')" rows="4" required :helper="__('Write it in their words.')" wire:model="form.description" />
            </div>
            <x-form.date name="form.complained_on" :label="__('Date')" range="recent" required wire:model="form.complained_on" />
        </x-fieldset>

        <x-fieldset :title="__('Who should look into it')" :columns="1" data-guide="complaint-assign">
            <x-form.select name="form.assigned_staff_id" :label="__('Give to')" :options="$staff" keyed :placeholder="__('Nobody yet')"
                :helper="__('They get a message in their bell and on their phone, and see it on their dashboard.')" wire:model="form.assigned_staff_id" />
        </x-fieldset>

        <x-fieldset :title="__('Photo or file')" :columns="1" :note="__('Optional.')" data-guide="complaint-file">
            @if ($editing && $editing->files->isNotEmpty())
                <ul class="flex flex-col gap-1">
                    @foreach ($editing->files as $kept)
                        <li class="text-sm text-ink-soft" wire:key="kept-file-{{ $kept->id }}">{{ $kept->attachment_name }} <span class="t-num text-ink-muted">· {{ $kept->label() }}</span></li>
                    @endforeach
                </ul>
            @endif
            <div class="flex flex-col gap-2" wire:key="complaint-file">
                <input
                    type="file"
                    wire:model="file"
                    accept=".pdf,.doc,.docx,image/jpeg,image/png,image/webp,application/pdf"
                    aria-label="{{ __('Photo or file') }}"
                    aria-describedby="complaint-file-helper"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:uppercase"
                />
                <p id="complaint-file-helper" class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('A photo, PDF or Word file, up to 10 MB.') }}</p>
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="file">{{ __('Reading file…') }}</p>
                @error('file')
                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
                @if ($file && ! $errors->has('file'))
                    <x-form.pending-file :file="$file" />
                @endif
            </div>
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save,file" data-guide="complaint-save" dusk="complaint-save">
            <span wire:loading.remove wire:target="save">{{ $editingId ? __('Save changes') : __('Save complaint') }}</span>
            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
        @if ($editingId && $canRemove)
            <div class="ml-auto">
                <x-button variant="ghost-danger" wire:click="confirmRemove({{ $editingId }})"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove complaint') }}</x-button>
            </div>
        @endif
    </x-slot:footer>
</x-drawer>
