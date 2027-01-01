{{-- One form for setting and for changing homework: the same rules apply
     either way (HomeworkService::save), and two copies of a form drift. --}}
<x-drawer wire:key="homework-drawer" close="closePanel" :label="$editingId ? __('Edit homework') : __('Assign homework')">
    <x-slot:header>
        <div class="flex w-full items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="t-overline text-ink-muted">{{ $editingId ? __('Edit homework') : __('Assign homework') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">
                    {{ $editingId && $editing ? $editing->title : __('New homework') }}
                </h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('The class’s parents see it on the app as soon as it is saved.') }}</p>
            </div>
            <x-button @click="$dispatch('guide-start', { id: 'homework-list-form' })" variant="ghost" size="sm" class="shrink-0" dusk="show-me-how-form">{{ __('Show me how') }}</x-button>
        </div>
    </x-slot:header>

    <x-guide id="homework-list-form" :steps="$formGuide ?? []" :only="true" />

    <form wire:submit.prevent="save" class="flex flex-col gap-8" novalidate>
        <x-fieldset :title="__('Who it is for')" :columns="2" data-guide="hw-who">
            {{-- Class, then its section: two lists, never one combined. --}}
            <x-form.select
                name="form.school_class_id"
                :label="__('Class')"
                :options="$classes"
                keyed
                required
                :placeholder="__('Select class')"
                wire:model.live="form.school_class_id"
            />

            <x-form.select
                name="form.section_id"
                :label="__('Section')"
                :options="$formSections"
                keyed
                required
                :placeholder="empty($form['school_class_id']) ? __('Select section') : __('Select section')"
                :disabled="empty($form['school_class_id'])"
                wire:model.live="form.section_id"
            />

            <div class="sm:col-span-2">
                <x-form.select
                    name="form.subject_id"
                    :label="__('Subject')"
                    :options="$formSubjects"
                    keyed
                    :placeholder="__('No particular subject')"
                    :disabled="empty($form['school_class_id'])"
                    :helper="__('The subjects you may set homework for in this section.')"
                    wire:model="form.subject_id"
                />
            </div>
        </x-fieldset>

        <x-fieldset :title="__('The homework')" :columns="1" data-guide="hw-what">
            <x-form.field
                name="form.title"
                :label="__('Title')"
                required
                maxlength="160"
                :helper="__('What a parent reads first — “Chapter 4, exercise 2”, not “Homework”.')"
                wire:model="form.title"
            />

            <x-form.textarea
                name="form.description"
                :label="__('Please write homework details')"
                rows="4"
                :helper="__('Optional. The questions, the pages, what to bring.')"
                wire:model="form.description"
            />

            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <x-form.date
                    name="form.assigned_on"
                    :label="__('Set on')"
                    range="recent"
                    required
                    wire:model.live="form.assigned_on"
                />

                <x-form.date
                    name="form.due_on"
                    :label="__('Due on')"
                    range="any"
                    :min="($form['assigned_on'] ?? '') ?: null"
                    :helper="__('Optional')"
                    wire:model="form.due_on"
                />
            </div>
        </x-fieldset>

        <x-fieldset :title="__('Material')" :columns="1" :note="__('A file, a link, both, or neither.')" data-guide="hw-material">
            <x-form.field
                name="form.link_url"
                type="url"
                inputmode="url"
                :label="__('Link')"
                :placeholder="__('https://…')"
                :helper="__('A video, a worksheet online — opens in a new tab.')"
                wire:model="form.link_url"
            />

            <div class="flex flex-col gap-2" wire:key="homework-file">
                <span class="t-overline text-ink-muted">{{ __('File') }}</span>

                {{-- The file already there, when changing homework: kept unless
                     it is replaced or taken off - and only on Save. --}}
                @if ($editing?->hasAttachment() && ! $attachment)
                    <div @class([
                        'flex flex-wrap items-center gap-3 border px-3 py-2',
                        'border-line' => empty($form['remove_attachment']),
                        'border-error bg-error-fill' => ! empty($form['remove_attachment']),
                    ])>
                        <span @class(['min-w-0 flex-1 truncate text-body', 'text-ink' => empty($form['remove_attachment']), 'text-error line-through' => ! empty($form['remove_attachment'])])>
                            {{ $editing->attachment_name }}
                            <span class="t-num text-sm text-ink-muted no-underline">· {{ $editing->attachmentLabel() }}</span>
                        </span>
                        @if (empty($form['remove_attachment']))
                            <button type="button" wire:click="toggleRemoveAttachment" class="t-label text-sm text-error hover:underline">{{ __('Remove file') }}</button>
                        @else
                            <span class="t-label text-sm text-error">{{ __('Removed on save') }}</span>
                            <button type="button" wire:click="toggleRemoveAttachment" class="t-label text-sm text-ink-soft hover:underline">{{ __('Keep it') }}</button>
                        @endif
                    </div>
                @endif

                <input
                    type="file"
                    wire:model="attachment"
                    accept=".pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                    aria-label="{{ __('Homework file') }}"
                    aria-describedby="attachment-helper"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                />
                <p id="attachment-helper" class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ $editing?->hasAttachment() ? __('Choosing a file replaces the one above.') : __('PDF or Word, up to 10 MB.') }}
                </p>
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="attachment">{{ __('Reading file…') }}</p>
                @error('attachment')
                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror

                @if ($attachment && ! $errors->has('attachment'))
                    <x-form.pending-file :file="$attachment" />
                @endif
            </div>
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save,attachment" data-guide="hw-save">
            <span wire:loading.remove wire:target="save">{{ $editingId ? __('Save changes') : __('Assign homework') }}</span>
            <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closePanel">{{ __('Cancel') }}</x-button>
        @if ($editingId && $canRemove)
            <div class="ml-auto">
                <x-button variant="ghost-danger" wire:click="confirmRemove({{ $editingId }})" data-guide="hw-remove"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M2.5 4.5h11M6 4.5V3h4v1.5M4 4.5l.7 9h6.6l.7-9"/></svg> {{ __('Remove homework') }}</x-button>
            </div>
        @endif
    </x-slot:footer>
</x-drawer>
