{{--
 | "Correct a mistake" (Galti sudhaaro, §2.8) - the app's own dialog, above
 | the drawer. Names what will happen, asks a short reason, and shows the
 | service's refusal (stock already given out) in place. Expects $entry, $trim.
--}}
@php
    use App\Support\Fees\Money;

    $count = $entry->lines->count();
    $body = __(':number will be undone: :items (:value) go back the other way in :store. :number stays on the record, marked corrected, with the correction linked to it.', [
        'number' => $entry->number,
        'items' => trans_choice('{1}1 item|[2,*]:count items', $count, ['count' => $count]),
        'value' => Money::rupees((float) $entry->total_amount),
        'store' => $entry->store?->name ?? __('the store'),
    ]);
@endphp

<div wire:key="stock-entry-correct">
    <x-confirm
        :title="__('Correct :number?', ['number' => $entry->number])"
        :body="$body"
        :confirm="__('Correct the entry')"
        action="correct"
        cancel="closeCorrect"
    >
        <div class="mt-5 flex flex-col gap-3">
            @error('correct')
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="correct-refused">{{ $message }}</p>
            @enderror
            <x-form.textarea name="reason" :label="__('Why is it wrong?')" rows="2" required wire:model="reason" :helper="__('A few words - “wrong rate”, “bill entered twice”.')" />
        </div>
    </x-confirm>
</div>
