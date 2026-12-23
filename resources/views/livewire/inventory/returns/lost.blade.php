{{--
 | "Mark lost" - the app's own dialog, above the list or the drawer. Names
 | what is closed and that no stock moves; asks why. Expects $losingLoan, $trim.
--}}
@php
    $who = $losingLoan->staff?->fullName() ?? $losingLoan->department?->name ?? __('them');
    $body = __(':qty :unit of “:item” with :who will be marked lost and taken off the Still out list. The store’s stock does not change - it left the store when it was given.', [
        'qty' => $trim($losingLoan->outstanding()),
        'unit' => $losingLoan->variant->item->unit->code,
        'item' => $losingLoan->variant->label(),
        'who' => $who,
    ]);
@endphp

<div wire:key="returns-lost-dialog">
    <x-confirm
        :title="__('Mark “:item” lost?', ['item' => $losingLoan->variant->label()])"
        :body="$body"
        :confirm="__('Mark lost')"
        action="markLost"
        cancel="cancelLost"
    >
        <div class="mt-5 flex flex-col gap-3">
            @error('lost')
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
            @enderror
            <x-form.textarea name="lostNote" :label="__('What happened?')" rows="2" required wire:model="lostNote" :helper="__('A few words - “broken in the lab”, “lost on the sports day”.')" />
        </div>
    </x-confirm>
</div>
