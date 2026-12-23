{{-- Reject a count - the app's own dialog, asking why. Expects $count. --}}
<div wire:key="count-reject-dialog">
    <x-confirm
        :title="__('Refuse the count of :store?', ['store' => $count->store->name])"
        :body="__('Nothing in the stock changes. The count stays on the record, refused, and the store can be counted again.')"
        :confirm="__('Refuse')"
        action="reject"
        cancel="closeDialogs"
    >
        <div class="mt-5 flex flex-col gap-3">
            @error('reject')
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
            @enderror
            <x-form.textarea name="rejectReason" :label="__('Why is it refused?')" rows="2" required wire:model="rejectReason" :helper="__('A few words - “count again with the store shut”.')" />
        </div>
    </x-confirm>
</div>
