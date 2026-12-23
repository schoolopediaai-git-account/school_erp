{{-- The fees of a receipt, each with a tick: which of them to delete. $parts, $model --}}
<fieldset class="mt-4">
    <legend class="t-overline text-ink-muted">{{ __('Fees to delete') }}</legend>
    <ul class="mt-2 max-h-56 overflow-y-auto border-y border-line">
        @foreach ($parts as $id => $part)
            <li class="border-b border-line-soft last:border-0" wire:key="part-{{ $id }}">
                <label class="flex cursor-pointer items-center gap-3 py-2.5">
                    <input type="checkbox" value="{{ $id }}" wire:model="{{ $model }}" class="h-4 w-4 shrink-0 accent-copper" dusk="part-{{ $id }}">
                    <span class="min-w-0 flex-1 text-ink">{{ $part['label'] }}</span>
                    <span class="t-num shrink-0 text-ink">{{ \App\Support\Fees\Money::rupees($part['amount']) }}</span>
                </label>
            </li>
        @endforeach
    </ul>
    @error($model)
        <p class="mt-2 text-sm text-error" role="alert">{{ $message }}</p>
    @enderror
</fieldset>
