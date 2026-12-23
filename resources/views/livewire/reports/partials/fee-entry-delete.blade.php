@php use App\Support\Fees\Money; @endphp
{{-- Delete: what goes, why, and a yes. --}}
@if ($removingRow && $canDelete)
    <x-confirm
        :title="$removingRow['relief'] ? __('Delete this entry?') : __('Delete this receipt?')"
        :body="$removingRow['relief']
            ? __('The amount let off is taken back, so the student owes it again. The entry goes from this list and cannot be brought back.')
            : __('The ticked fees are deleted everywhere, Accounts too, and the student owes them again. Tick all to delete the whole receipt. It cannot be brought back.')"
        :confirm="__('Delete')"
        action="remove"
        cancel="cancelRemove"
        dusk="delete-box"
    >
        <div class="mt-4 flex flex-wrap items-baseline justify-between gap-2 border-l-[3px] border-l-error bg-error-fill px-4 py-3">
            <span class="text-ink">{{ $removingRow['student'] }} · {{ $removingRow['relief'] ? $removingRow['type_label'] : $removingRow['receipt_no'] }}</span>
            <span class="t-num font-medium text-ink">{{ Money::rupees((float) ($removingRow['relief'] ? $removingRow['relief_amount'] : $removingRow['total'])) }}</span>
        </div>
        @if ($removingParts !== [])
            @include('livewire.fees.partials.delete-parts', ['parts' => $removingParts, 'model' => 'removeParts'])
        @endif
        <div class="mt-4">
            <x-form.field name="removeReason" :label="__('Reason')" required maxlength="200" wire:model="removeReason" />
        </div>
    </x-confirm>
@endif
