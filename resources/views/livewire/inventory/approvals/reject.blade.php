{{-- Refuse / reject - the app's own dialog, asking why. Expects $entry or $count. --}}
<div wire:key="approval-reject-dialog">
    <x-confirm
        :title="$entry ? __('Refuse :number?', ['number' => $entry->number]) : __('Refuse the count of :store?', ['store' => $count->store->name])"
        :body="$entry
            ? __('No stock moves. :number stays on the record, refused, with your reason.', ['number' => $entry->number])
            : __('Nothing in the stock changes. The count stays on the record, refused, and the store can be counted again.')"
        :confirm="$entry ? __('Refuse') : __('Refuse')"
        action="reject"
        cancel="closeDialogs"
    >
        <div class="mt-5 flex flex-col gap-3">
            @error('reject')
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
            @enderror
            <x-form.textarea name="rejectReason" :label="__('Why?')" rows="2" required wire:model="rejectReason" />
        </div>
    </x-confirm>
</div>
