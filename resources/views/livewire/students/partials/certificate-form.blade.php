{{--
    The character certificate form, the same for a new certificate and for
    changing an issued one: conduct, the two dates, the wording, the last line,
    and the preview beside them. Needs $conducts, $tokens and $preview.
--}}
<div class="flex flex-col gap-6">
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-3" data-guide="cc-n-fields">
        <x-form.select name="conduct" :label="__('Conduct')" :options="$conducts" keyed :placeholder="__('Pick one')" lookup="conduct" wire:model.live="conduct" required />
        <x-form.date name="leavingDate" :label="__('Date of leaving')" :value="$leavingDate" range="past" wire:model.live="leavingDate"
            :helper="__('From the TC if there is one. Empty if still in the school.')" />
        <x-form.date name="issueDate" :label="__('Date of issue')" :value="$issueDate" range="past" wire:model.live="issueDate" required />
    </div>

    <div class="flex flex-col gap-2" data-guide="cc-n-body">
        <x-form.textarea name="body" :label="__('Wording')" rows="7" wire:model.live.debounce.500ms="body" required
            :helper="__('For this certificate only. Leave a blank line between paragraphs. **Two stars** round words make them bold. Words in { } fill in by themselves.')" />
        <div class="flex flex-wrap items-center gap-4">
            <button type="button" wire:click="resetBody" class="t-label text-sm text-copper-text hover:text-copper">{{ __('Use the usual wording') }}</button>
            <details class="text-sm text-ink-soft">
                <summary class="t-label cursor-pointer text-copper-text hover:text-copper">{{ __('Words that fill in by themselves') }}</summary>
                <dl class="mt-2 grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
                    @foreach ($tokens as $token => $meaning)
                        <div class="flex gap-2"><dt class="t-num shrink-0 text-ink">{{ '{'.$token.'}' }}</dt><dd>{{ $meaning }}</dd></div>
                    @endforeach
                </dl>
            </details>
        </div>
    </div>

    <div class="flex flex-col gap-2" data-guide="cc-n-remarks">
        <x-form.textarea name="remarks" :label="__('Last line / remarks')" rows="2" wire:model.live.debounce.500ms="remarks"
            :helper="__('For this certificate only.')" />
        <button type="button" wire:click="resetRemarks" class="t-label self-start text-sm text-copper-text hover:text-copper">{{ __('Use the usual line') }}</button>
    </div>

    <div data-guide="cc-n-preview">
        @include('livewire.students.partials.certificate-preview', ['preview' => $preview])
    </div>
</div>
