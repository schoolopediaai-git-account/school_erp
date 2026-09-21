{{-- One form for writing and for changing: the same rules apply either way,
     and two copies of a form drift. --}}
{{-- A form panel: amber, with its title inside like every card on the page. --}}
<x-card :lift="false" :title="$editingId ? __('Change this notice') : __('Write a notice')" tone="raised" accent="amber"
    wire:key="notice-form-{{ $editingId }}" aria-label="{{ __('Write a notice') }}">
    <div class="flex flex-col gap-5">
        <p class="-mt-2 text-sm text-ink-muted">{{ __('Nothing is shown to anybody until you put it up.') }}</p>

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

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <x-form.select
                name="form.kind"
                wire:model.live="form.kind"
                :label="__('Kind')"
                keyed
                :options="['NOTICE' => __('A notice'), 'EVENT' => __('An event — it has a date')]"
            />

            <x-form.select
                name="form.audience"
                wire:model="form.audience"
                :label="__('Who it is for')"
                keyed
                :options="[
                    'ALL' => __('Everybody with a login'),
                    'TEACHING' => __('Teaching staff'),
                    'OFFICE' => __('Office staff'),
                    'HEADS' => __('Heads only'),
                ]"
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

        <x-form.checkbox
            name="form.is_pinned"
            wire:model="form.is_pinned"
            :label="__('Pin it to the top of the board')"
            :helper="__('For the one thing everybody must see. Pin everything and nothing stands out.')"
        />

        <div class="flex flex-wrap gap-3">
            <x-button wire:click="saveAndPublish" wire:loading.attr="disabled">{{ __('Put it up') }}</x-button>
            <x-button variant="ghost" wire:click="save">{{ __('Save as a draft') }}</x-button>
            <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
        </div>
    </div>
</x-card>
