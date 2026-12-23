{{--
 | Approve a count - the app's own dialog above the sheet. Names what will
 | change; the service's refusal (stock no longer there) shows in place.
 | Expects $count, $summary.
--}}
@php
    $body = $summary['differ'] === 0
        ? __('Everything counted matches the computer. The count is closed and no stock changes.')
        : __(':differ items in :store will be put right - :more found more, :less found less - as one count correction dated :date.', [
            'differ' => $summary['differ'],
            'store' => $count->store->name,
            'more' => $summary['more'],
            'less' => $summary['less'],
            'date' => $count->counted_on->format('d/m/Y'),
        ]);
@endphp

<div wire:key="count-approve-dialog">
    <x-confirm :title="__('Pass the count of :store?', ['store' => $count->store->name])" :body="$body" :confirm="__('Pass')" action="approve" cancel="closeDialogs" variant="primary">
        @error('approve')
            <p class="mt-5 border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="count-approve-refused">{{ $message }}</p>
        @enderror
    </x-confirm>
</div>
