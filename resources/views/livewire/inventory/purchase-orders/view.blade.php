{{--
 | One order, in a drawer: who it is to and when, its lines with how many
 | came and how many are still to come, the Stock in entries made against
 | it, and what can be done next. The pass / refuse / cancel questions are
 | the app's own dialogs (x-confirm), naming the consequence.
 | Expects $order (PurchaseOrder, loaded), $canApprove, $dialog, $reason.
--}}
@php
    use App\Models\Inventory\PurchaseOrder;
    use App\Support\Fees\Money;

    $trim = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
    $tz = config('app.display_timezone', 'Asia/Kolkata');
    $showsCame = in_array($order->status, [PurchaseOrder::PASSED, PurchaseOrder::SENT, PurchaseOrder::PART_RECEIVED, PurchaseOrder::RECEIVED, PurchaseOrder::CANCELLED], true);
    $cameSome = $order->lines->contains(fn ($l) => (float) $l->qty_received > 0);
@endphp

<x-drawer wire:key="order-view-drawer" close="closeView" :label="$order->number">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Order to a shop') }} · {{ $order->order_date->format('d/m/Y') }}</p>
        <h2 class="t-num pt-1 text-xl leading-7 font-medium text-ink">{{ $order->number }}</h2>
        <div class="flex flex-wrap items-center gap-3 pt-2">
            @include('livewire.inventory.purchase-orders.status', ['order' => $order])
            <span class="t-num text-lead font-medium text-ink">{{ Money::rupees((float) $order->total_amount) }}</span>
        </div>
    </x-slot:header>

    @if ($order->status === PurchaseOrder::REFUSED && $order->refused_reason)
        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-ink" data-state="refused">
            {{ __('Refused by :name: “:why”. Change it and place it again, or cancel it.', ['name' => $order->refuser?->name ?? __('someone'), 'why' => $order->refused_reason]) }}
        </p>
    @elseif ($order->status === PurchaseOrder::CANCELLED)
        <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-ink" data-state="cancelled">
            {{ __('Cancelled by :name on :date: “:why”.', ['name' => $order->canceller?->name ?? __('someone'), 'date' => $order->cancelled_at?->timezone($tz)->format('d/m/Y'), 'why' => $order->cancel_reason]) }}
            @if ($cameSome) {{ __('What came before that stays in stock.') }} @endif
        </p>
    @elseif ($order->status === PurchaseOrder::WAITING)
        <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" data-state="waiting">
            {{ $canApprove ? __('This order is waiting for you to pass or refuse it.') : __('This order is waiting to be passed. It cannot go to the shop until then.') }}
        </p>
    @endif

    <dl class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2 xl:grid-cols-3">
        <div>
            <dt class="t-overline text-ink-muted">{{ __('Shop') }}</dt>
            <dd class="pt-1 text-body text-ink">{{ $order->vendor?->name ?? '—' }}</dd>
        </div>
        <div>
            <dt class="t-overline text-ink-muted">{{ __('Deliver to') }}</dt>
            <dd class="pt-1 text-body text-ink">{{ $order->store?->name ?? '—' }}</dd>
        </div>
        <div>
            <dt class="t-overline text-ink-muted">{{ __('Send by') }}</dt>
            <dd class="t-num pt-1 text-body text-ink">{{ $order->expected_on?->format('d/m/Y') ?? '—' }}</dd>
        </div>
        <div>
            <dt class="t-overline text-ink-muted">{{ __('Made by') }}</dt>
            <dd class="pt-1 text-body text-ink">
                {{ $order->creator?->name ?? '—' }}
                @if ($order->created_at)<span class="t-num block text-sm text-ink-muted">{{ $order->created_at->timezone($tz)->format('d/m/Y H:i') }}</span>@endif
            </dd>
        </div>
        @if ($order->approver)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Passed by') }}</dt>
                <dd class="pt-1 text-body text-ink">
                    {{ $order->approver->name }}
                    @if ($order->approved_at)<span class="t-num block text-sm text-ink-muted">{{ $order->approved_at->timezone($tz)->format('d/m/Y H:i') }}</span>@endif
                </dd>
            </div>
        @endif
        @if ($order->sent_at)
            <div>
                <dt class="t-overline text-ink-muted">{{ __('Sent to the shop') }}</dt>
                <dd class="t-num pt-1 text-body text-ink">{{ $order->sent_at->timezone($tz)->format('d/m/Y') }}</dd>
            </div>
        @endif
        @if ($order->notes)
            <div class="sm:col-span-2 xl:col-span-3">
                <dt class="t-overline text-ink-muted">{{ __('Note for the shop') }}</dt>
                <dd class="pt-1 text-body text-ink-soft">{{ $order->notes }}</dd>
            </div>
        @endif
    </dl>

    <x-fieldset :title="__('Items')" :columns="1">
        <div class="overflow-x-auto">
            <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin="1" dusk="order-lines">
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Item') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Ordered') }}</th>
                        @if ($showsCame)
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Came') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Still to come') }}</th>
                        @endif
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Rate') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->lines as $line)
                        @php $due = $line->stillDue(); @endphp
                        <tr wire:key="order-line-{{ $line->id }}" class="border-b border-line-soft last:border-0" data-line="{{ $line->variant->label() }}">
                            <td class="px-4 py-3 align-top text-ink" data-cell="identity">
                                {{ $line->variant->label() }}
                                @if ($line->notes)<span class="block text-sm text-ink-muted">{{ $line->notes }}</span>@endif
                            </td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Ordered') }}">{{ $trim($line->qty) }} {{ $line->unit->code }}</td>
                            @if ($showsCame)
                                <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Came') }}" data-came>{{ $trim($line->qty_received) }}</td>
                                <td @class(['t-num px-4 py-3 text-right align-top', 'font-medium text-ink' => (float) $due > 0, 'text-ink-muted' => (float) $due <= 0]) data-label="{{ __('Still to come') }}" data-due>
                                    {{ (float) $due > 0 ? $trim($due) : __('None') }}
                                </td>
                            @endif
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Rate') }}">{{ Money::rupees((float) $line->rate) }}</td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Amount') }}">{{ Money::rupees((float) $line->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-fieldset>

    @if ($order->entries->isNotEmpty())
        <x-fieldset :title="__('Goods that came')" :columns="1">
            <ul class="flex flex-col border-t border-line-soft">
                @foreach ($order->entries as $entry)
                    <li wire:key="order-entry-{{ $entry->id }}" class="flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft py-3">
                        <span>
                            @can('inventory.view')
                                <a href="{{ route('inventory.entries', ['open' => $entry->id, 'period' => 'all']) }}" wire:navigate @class(['t-num font-medium underline-offset-4 hover:underline', 'text-ink' => ! $entry->isReversed(), 'text-ink-muted line-through' => $entry->isReversed()])>{{ $entry->number }}</a>
                            @else
                                <span class="t-num font-medium">{{ $entry->number }}</span>
                            @endcan
                            @if ($entry->isReversed())<span class="t-overline ml-2 text-ink-muted">{{ __('Corrected') }}</span>@endif
                            @if ($entry->bill_no)<span class="ml-2 text-sm text-ink-muted">{{ __('Bill :no', ['no' => $entry->bill_no]) }}</span>@endif
                        </span>
                        <span class="t-num text-sm text-ink-soft">{{ $entry->entry_date->format('d/m/Y') }} · {{ trans_choice('{1}1 item|[2,*]:count items', $entry->lines_count, ['count' => $entry->lines_count]) }} · {{ Money::rupees((float) $entry->total_amount) }}</span>
                    </li>
                @endforeach
            </ul>
        </x-fieldset>
    @endif

    <x-slot:footer>
        @switch ($order->status)
            @case (PurchaseOrder::DRAFT)
            @case (PurchaseOrder::REFUSED)
                <x-button wire:click="place" wire:loading.attr="disabled" wire:target="place" dusk="order-view-place">{{ __('Place the order') }}</x-button>
                <x-button variant="ghost" wire:click="edit({{ $order->id }})" dusk="order-view-edit">{{ __('Change') }}</x-button>
                @break
            @case (PurchaseOrder::WAITING)
                @if ($canApprove)
                    <x-button wire:click="ask('pass')" dusk="order-view-pass">{{ __('Pass') }}</x-button>
                    <x-button variant="ghost-danger" wire:click="ask('refuse')" dusk="order-view-refuse">{{ __('Refuse') }}</x-button>
                @endif
                <x-button variant="ghost" wire:click="takeBack" wire:loading.attr="disabled" wire:target="takeBack" dusk="order-view-take-back">{{ __('Take back to change') }}</x-button>
                @break
            @case (PurchaseOrder::PASSED)
                <x-button variant="ghost" wire:click="markSent" wire:loading.attr="disabled" wire:target="markSent" dusk="order-view-sent">{{ __('Mark as sent to the shop') }}</x-button>
                @break
        @endswitch

        @if ($order->isReceivable())
            <x-button :href="route('inventory.stock-in', ['order' => $order->id])" wire:navigate dusk="order-view-got-goods">{{ __('Got the goods') }}</x-button>
        @endif

        <x-button variant="ghost" :href="route('inventory.orders.pdf', $order)" target="_blank" rel="noopener" dusk="order-view-print">{{ __('Print') }}</x-button>

        @if ($order->isCancellable())
            <x-button variant="ghost-danger" wire:click="ask('cancel')" class="ml-auto" dusk="order-view-cancel">{{ $cameSome ? __('No more is coming') : __('Cancel order') }}</x-button>
        @endif
    </x-slot:footer>
</x-drawer>

@if ($dialog === 'pass')
    <div wire:key="order-pass-dialog">
        <x-confirm
            :title="__('Pass :number?', ['number' => $order->number])"
            :body="__('The order to :shop for :total can then go to the shop.', ['shop' => $order->vendor?->name ?? __('the shop'), 'total' => Money::rupees((float) $order->total_amount)])"
            :confirm="__('Pass')"
            action="pass"
            cancel="closeDialog"
            variant="primary"
        >
            @error('dialog')
                <p class="mt-5 border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
            @enderror
        </x-confirm>
    </div>
@elseif ($dialog === 'refuse')
    <div wire:key="order-refuse-dialog">
        <x-confirm
            :title="__('Refuse :number?', ['number' => $order->number])"
            :body="__('The order of :total will not go to the shop. Whoever made it can change it and place it again.', ['total' => Money::rupees((float) $order->total_amount)])"
            :confirm="__('Refuse')"
            action="refuse"
            cancel="closeDialog"
        >
            <div class="mt-5 flex flex-col gap-3">
                <x-form.textarea name="reason" :label="__('Why?')" rows="2" required wire:model="reason" />
            </div>
        </x-confirm>
    </div>
@elseif ($dialog === 'cancel')
    <div wire:key="order-cancel-dialog">
        <x-confirm
            :title="$cameSome ? __('No more is coming for :number?', ['number' => $order->number]) : __('Cancel :number?', ['number' => $order->number])"
            :body="$cameSome
                ? __('The order is closed. What came stays in stock; nothing more will be expected from :shop.', ['shop' => $order->vendor?->name ?? __('the shop')])
                : __('The order of :total to :shop is cancelled. It stays on the list, cancelled, with your reason.', ['total' => Money::rupees((float) $order->total_amount), 'shop' => $order->vendor?->name ?? __('the shop')])"
            :confirm="$cameSome ? __('Yes, close it') : __('Yes, cancel it')"
            action="cancelOrder"
            cancel="closeDialog"
        >
            <div class="mt-5 flex flex-col gap-3">
                <x-form.textarea name="reason" :label="__('Why?')" rows="2" required wire:model="reason" />
            </div>
        </x-confirm>
    </div>
@endif
