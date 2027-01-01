{{-- One form for writing and for changing: the same rules apply either way,
     and two copies of a form drift. --}}
{{-- A form panel: amber, with its title inside like every card on the page. --}}
<x-card :lift="false" :title="$editingId ? __('Edit notice') : __('Write a notice')" tone="raised" accent="amber"
    wire:key="notice-form-{{ $editingId }}" aria-label="{{ __('Write a notice') }}">
    <div class="flex flex-col gap-5">
        <p class="-mt-2 text-sm text-ink-muted">{{ __('Nothing is shown to anybody until you publish it.') }}</p>

        <x-form.field
            name="form.title"
            wire:model="form.title"
            :label="__('Title')"
            :helper="__('The line everybody reads on their dashboard. Say the thing itself.')"
            required
        />

        <x-form.textarea
            name="form.body"
            wire:model="form.body"
            :label="__('The notice')"
            rows="4"
            :helper="__('Optional. The detail behind the title.')"
        />

        {{-- One link and one document, both optional - the circular itself, a
             form to fill in. Kept on the private disk; readers get a signed,
             short-lived address. --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <x-form.field
                name="form.link_url"
                type="url"
                inputmode="url"
                wire:model="form.link_url"
                :label="__('Link (optional)')"
                :placeholder="__('https://…')"
                :helper="__('A form, a video, a Drive folder — opens in a new tab.')"
            />

            <div class="flex min-w-0 flex-col gap-2" wire:key="notice-file">
                <span class="t-overline text-ink-muted">{{ __('Document (optional)') }}</span>

                {{-- The file already there, when changing a notice: kept unless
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
                    accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/jpeg,image/png,image/webp"
                    aria-label="{{ __('Notice document') }}"
                    aria-describedby="notice-attachment-helper"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                />
                <p id="notice-attachment-helper" class="font-mono text-sm tracking-[0.06em] text-ink-muted">
                    {{ $editing?->hasAttachment() ? __('Choosing a file replaces the one above.') : __('PDF, Word or a photo, up to 10 MB.') }}
                </p>
                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="attachment">{{ __('Reading file…') }}</p>
                @error('attachment')
                    <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror

                @if ($attachment && ! $errors->has('attachment'))
                    <x-form.pending-file :file="$attachment" />
                @endif
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <x-form.select
                name="form.kind"
                wire:model.live="form.kind"
                :label="__('Kind')"
                keyed
                :options="['NOTICE' => __('A notice'), 'EVENT' => __('An event — it has a date')]"
            />

            <x-form.date
                name="form.publish_on"
                wire:model="form.publish_on"
                :label="__('Show from')"
                range="any"
                :helper="__('Write today, show on Monday')"
                required
            />

            <x-form.date
                name="form.expires_on"
                wire:model="form.expires_on"
                :label="__('Take down on')"
                range="future"
                :min="$form['publish_on'] ?? null"
                :helper="__('Leave blank to keep it up')"
            />
        </div>

        {{-- Only an event has a when and a where, so only an event is asked. --}}
        @if (($form['kind'] ?? '') === 'EVENT')
            <div class="grid grid-cols-1 gap-4 border-t border-line-soft pt-5 sm:grid-cols-3">
                <x-form.date
                    name="form.event_on"
                    wire:model="form.event_on"
                    :label="__('It happens on')"
                    range="any"
                    :helper="__('This is what puts it under Coming up')"
                    required
                />

                <x-form.field
                    name="form.event_time"
                    wire:model="form.event_time"
                    :label="__('At')"
                    type="time"
                    :helper="__('Optional')"
                />

                <x-form.field
                    name="form.venue"
                    wire:model="form.venue"
                    :label="__('Where')"
                    :helper="__('Auditorium, primary wing, Hall A')"
                />
            </div>
        @endif

        @include('livewire.communication.partials.notice-recipients')

        <x-form.checkbox
            name="form.is_pinned"
            wire:model="form.is_pinned"
            :label="__('Pin it to the top of the board')"
            :helper="__('For the one thing everybody must see. Pin everything and nothing stands out.')"
        />

        <div class="flex flex-wrap gap-3">
            {{-- Held while a picked file is still uploading: saving then would
                 save the notice without it. --}}
            <x-button wire:click="saveAndPublish" wire:loading.attr="disabled" wire:target="saveAndPublish,save,attachment">{{ __('Save and publish') }}</x-button>
            <x-button variant="ghost" wire:click="save" wire:loading.attr="disabled" wire:target="saveAndPublish,save,attachment">{{ __('Save as a draft') }}</x-button>
            <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
        </div>
    </div>
</x-card>
