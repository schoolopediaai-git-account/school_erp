{{--
 | Approve - the app's own dialog. Names the consequence; a refusal (stock
 | gone) shows in place, in plain words. Expects $entry or $count, $countLines.
--}}
@php
    use App\Support\Fees\Money;

    if ($entry) {
        $title = __('Pass :number?', ['number' => $entry->number]);
        $body = __('About :value of stock (:items) goes off :store now, at today’s average cost.', [
            'value' => Money::rupees((float) $entry->total_amount),
            'items' => trans_choice('{1}1 item|[2,*]:count items', $entry->lines->count(), ['count' => $entry->lines->count()]),
            'store' => $entry->store?->name ?? __('the store'),
        ]);
    } else {
        $more = $countLines->filter(fn ($l) => (float) $l->difference > 0)->count();
        $less = $countLines->count() - $more;
        $title = __('Pass the count of :store?', ['store' => $count->store->name]);
        $body = $countLines->isEmpty()
            ? __('Everything counted matches the computer. The count is closed and no stock changes.')
            : __(':differ items in :store will be put right - :more found more, :less found less - as one count correction dated :date.', [
                'differ' => $countLines->count(), 'store' => $count->store->name, 'more' => $more, 'less' => $less,
                'date' => $count->counted_on->format('d/m/Y'),
            ]);
    }
@endphp

<div wire:key="approval-approve-dialog">
    <x-confirm :title="$title" :body="$body" :confirm="__('Pass')" action="approve" cancel="closeDialogs" variant="primary">
        @error('approve')
            <p class="mt-5 border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="approval-refused">{{ $message }}</p>
        @enderror
    </x-confirm>
</div>
