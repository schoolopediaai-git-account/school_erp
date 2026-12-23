{{--
 | "Not owed any more" - the app's own dialog, naming what stops being owed
 | and asking why. What was already given stays given. Expects $cancelDue, $qty.
--}}
<div wire:key="hd-cancel">
    <x-confirm
        :title="__('Stop owing “:item”?', ['item' => $cancelDue->item->name])"
        :body="__(':n :unit of “:item” will no longer be owed to :name. What was already given stays given, and the fee is not refunded from here.', [
            'n' => $qty($cancelDue->outstanding()),
            'unit' => (string) $cancelDue->item->unit?->code,
            'item' => $cancelDue->item->name,
            'name' => $cancelDue->student?->fullName() ?? '',
        ])"
        :confirm="__('Not owed any more')"
        action="cancelDue"
        cancel="closeCancel"
    >
        <div class="mt-5 flex flex-col gap-3">
            @error('cancel')
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
            @enderror
            <x-form.textarea name="reason" :label="__('Why is it no longer owed?')" rows="2" required wire:model="reason" :helper="__('A few words - “left the school”, “given from old stock”.')" />
        </div>
    </x-confirm>
</div>
