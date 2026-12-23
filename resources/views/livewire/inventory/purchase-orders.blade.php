{{--
 | Orders to shops (M19-09). One button opens the order form in a drawer;
 | the page lists the orders with their state in words, and a row opens the
 | order in a drawer with what can be done next. Easy English (§2.1): an
 | "Order", the "Shop", "Got the goods" - never PO, vendor or GRN.
--}}
<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Orders to shops')"
        :subtitle="__('Write down what you want to buy from a shop, print it for the shop, and tick it off when the goods come.')"
    >
        <x-slot:actions>
            <x-button wire:click="start" wire:loading.attr="disabled" wire:target="start" dusk="order-start">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M8 3v10M3 8h10" /></svg>
                {{ __('New order') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($waiting > 0 && $status !== \App\Models\Inventory\PurchaseOrder::WAITING)
        <div class="flex flex-col gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-4 sm:flex-row sm:items-center sm:justify-between" data-state="waiting">
            <p class="text-body text-ink">
                {{ trans_choice('{1}1 order is waiting to be passed.|[2,*]:count orders are waiting to be passed.', $waiting, ['count' => $waiting]) }}
                {{ $canApprove ? __('Open one to pass or refuse it.') : __('Someone who may pass orders will look at them.') }}
            </p>
            <x-button variant="ghost" size="sm" wire:click="showWaiting" dusk="orders-show-waiting">{{ __('Show them') }}</x-button>
        </div>
    @endif

    @include('livewire.inventory.purchase-orders.list')

    @if ($showForm)
        @include('livewire.inventory.purchase-orders.form')
    @elseif ($open)
        @include('livewire.inventory.purchase-orders.view', ['order' => $open])
    @endif
</div>
