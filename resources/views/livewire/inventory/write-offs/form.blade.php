{{--
 | The Damaged or lost drawer's form (WriteOffs): date and store, the shared
 | line editor, then why - a reason and a note for each line - an optional
 | photo and a note. The approval notice follows the value live.
 | Expects $stores, $reasons, $estimate, $limit, $overLimit, $canApprove, $money.
--}}
@php $oneStore = count($stores) < 2; @endphp

<form wire:submit="save" id="write-off-form" class="flex flex-col gap-8">
    <x-fieldset :title="__('When and where')" :columns="2">
        <x-form.date name="form.entry_date" range="past" :value="$form['entry_date']" :label="__('Date')" wire:model="form.entry_date" required />
        @if ($oneStore)
            <div>
                <p class="t-overline text-ink-muted">{{ __('Store') }}</p>
                <p class="pt-3 text-body text-ink">{{ $stores[(int) $form['store_id']] ?? '—' }}</p>
                @error('form.store_id')
                    <p class="pt-2 font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        @else
            <x-form.select name="form.store_id" :label="__('Store')" :options="$stores" :keyed="true" wire:model.live="form.store_id" required />
        @endif
    </x-fieldset>

    <x-fieldset :title="__('Items')" :columns="1">
        @include('livewire.inventory.partials.stock-lines')
    </x-fieldset>

    @if ($lines !== [])
        <x-fieldset :title="__('Why')" :columns="1" :note="__('A reason for each item. Pick one at the top to put it on all of them.')">
            @if (count($lines) > 1)
                <div class="sm:max-w-sm">
                    <x-form.select name="allReason" :label="__('Same reason for every item')" :options="$reasons" :keyed="true" :placeholder="__('Choose to fill them all')" wire:model.live="allReason" />
                </div>
            @endif

            <ol class="flex flex-col border-t border-line-soft" aria-label="{{ __('Why each item is damaged or lost') }}">
                @foreach ($lines as $i => $line)
                    <li wire:key="write-off-why-{{ $line['key'] }}" class="grid grid-cols-1 gap-x-5 gap-y-4 border-b border-line-soft py-4 sm:grid-cols-12 sm:items-start">
                        <div class="min-w-0 sm:col-span-4">
                            <p class="t-overline text-ink-muted">{{ __('Item') }} {{ $i + 1 }}</p>
                            <p class="pt-1 font-medium text-ink">{{ $line['label'] }}</p>
                        </div>
                        <div class="sm:col-span-4">
                            <x-form.select name="lines.{{ $i }}.reason_code" :label="__('Reason')" :options="$reasons" :keyed="true" :placeholder="__('Choose why')" wire:model="lines.{{ $i }}.reason_code" lookup="inventory_writeoff_reason" :quickAdd="$i === 0" required />
                        </div>
                        <div class="sm:col-span-4">
                            <x-form.field name="lines.{{ $i }}.notes" :label="__('Note (optional)')" wire:model="lines.{{ $i }}.notes" autocomplete="off" />
                        </div>
                    </li>
                @endforeach
            </ol>
        </x-fieldset>

        {{-- What the service will decide, said before Save. --}}
        <div aria-live="polite" dusk="write-off-approval">
            @if ($overLimit && ! $canApprove)
                <div class="flex flex-col gap-1 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3">
                    <p class="t-overline text-warning">{{ __('This must be passed first') }}</p>
                    <p class="text-body text-ink">{{ __('Worth about :value, above the :limit limit. It waits for the principal, and no stock moves until it is passed.', ['value' => $money($estimate), 'limit' => $money($limit)]) }}</p>
                </div>
            @elseif ($overLimit)
                <div class="flex flex-col gap-1 border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3">
                    <p class="t-overline text-copper-text">{{ __('Above the limit') }}</p>
                    <p class="text-body text-ink">{{ __('Worth about :value, above the :limit limit. You can pass these yourself, so it goes off the stock as soon as you save.', ['value' => $money($estimate), 'limit' => $money($limit)]) }}</p>
                </div>
            @else
                <p class="t-num text-sm text-ink-muted">{{ __('Worth about :value. Up to :limit goes straight off the stock.', ['value' => $money($estimate), 'limit' => $money($limit)]) }}</p>
            @endif
        </div>
    @endif

    <x-fieldset :title="__('Photo and note')" :columns="2">
        <div class="flex min-w-0 flex-col gap-2" wire:key="write-off-file">
            <span class="t-overline text-ink-muted">{{ __('Photo (optional)') }}</span>
            @if ($attachment && ! $errors->has('attachment'))
                <x-form.pending-file :file="$attachment" />
                <div>
                    <button type="button" wire:click="removeAttachment" class="t-label text-sm text-error hover:underline">{{ __('Remove file') }}</button>
                </div>
            @else
                <input
                    type="file"
                    wire:model="attachment"
                    accept="image/*,application/pdf"
                    aria-label="{{ __('Photo of what was damaged') }}"
                    aria-describedby="write-off-file-helper"
                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:capitalize"
                    dusk="write-off-file"
                />
                <p id="write-off-file-helper" class="font-mono text-sm tracking-[0.06em] text-ink-muted">{{ __('A phone photo is fine - JPG, PNG or PDF, up to 10 MB.') }}</p>
            @endif
            <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="attachment">{{ __('Reading file…') }}</p>
            @error('attachment')
                <p class="font-mono text-sm tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <x-form.textarea name="form.notes" :label="__('Note (optional)')" rows="2" wire:model="form.notes" />
    </x-fieldset>
</form>
