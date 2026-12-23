{{--
 | Asked for (M19-31, inventory-module.md §5.8) - the store keeper's list of
 | what teachers and departments asked for. "Give" opens the drawer with a
 | Stock out already filled in; "Refuse" asks why in the app's own dialog.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Asked for')"
        :subtitle="__('What teachers and departments asked the store for. Give it all, give a part now, or refuse with a reason.')"
    />

    @unless ($on)
        <div class="border-l-[3px] border-l-warning bg-warning-fill px-5 py-4 text-body text-ink" role="status">
            {{ __('Asking for items is switched off in Store setup, so teachers cannot send new requests. Requests already sent stay here.') }}
        </div>
    @endunless

    @if ($savedId)
        <div class="flex flex-col gap-4 border-l-[3px] border-l-success bg-success-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="status" dusk="requests-saved">
            <div class="min-w-0">
                <p class="t-overline text-success">{{ __('Saved') }}</p>
                <p class="pt-1 text-body text-ink">
                    <span class="t-num font-medium">{{ $savedNumber }}</span>
                    {{ $canPrint ? __('is saved. Print the slip for the receiver to sign.') : __('is saved.') }}
                </p>
            </div>
            <div class="flex flex-wrap gap-3">
                @if ($canPrint)
                    <x-button size="sm" :href="route('inventory.slip', $savedId)" target="_blank">{{ __('Print slip') }}</x-button>
                @endif
                <x-button size="sm" variant="ghost" wire:click="dismissSaved">{{ __('Close') }}</x-button>
            </div>
        </div>
    @endif

    <div class="flex flex-wrap gap-3" role="group" aria-label="{{ __('Show') }}">
        <x-button size="sm" variant="ghost" :active="$show === 'waiting'" wire:click="filter('waiting')" dusk="requests-show-waiting">
            {{ __('Waiting') }} <span class="t-num">({{ $waitingCount }})</span>
        </x-button>
        <x-button size="sm" variant="ghost" :active="$show === 'done'" wire:click="filter('done')" dusk="requests-show-done">{{ __('Done') }}</x-button>
    </div>

    @include('livewire.inventory.requests.list')

    @if ($open)
        @include('livewire.inventory.requests.give')
    @endif

    @if ($refusingRow)
        <div wire:key="requests-refuse-dialog">
            <x-confirm
                :title="__('Refuse :number?', ['number' => $refusingRow['number']])"
                :body="collect($refusingRow['lines'])->contains('any_given', true)
                    ? __('What was already given stays given. The rest will not be given. :name will see your reason.', ['name' => $refusingRow['asker']])
                    : __('Nothing will be given. :name will see your reason.', ['name' => $refusingRow['asker']])"
                :confirm="__('Refuse')"
                action="refuse"
                cancel="closeDialogs"
            >
                <div class="mt-5 flex flex-col gap-3">
                    <x-form.textarea name="refuseReason" :label="__('Why?')" :rows="2" required wire:model="refuseReason" />
                </div>
            </x-confirm>
        </div>
    @endif
</div>
