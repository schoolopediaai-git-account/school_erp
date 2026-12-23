<?php

namespace App\Notifications;

use App\Notifications\Concerns\PushesToPhones;
use App\Support\Fees\Money;
use Illuminate\Notifications\Notification;

/**
 * An order to a shop is waiting to be passed (owner, 2026-12-13): to every
 * active staff login holding inventory.approve, never the person who placed
 * it (StoreWaitingService::orderWaiting). The bell and, with the app on a
 * phone, a push.
 *
 * Everything the words need is kept as it was when the order was placed, so
 * the notice still reads right after the order is passed or changed.
 */
class PurchaseOrderWaiting extends Notification
{
    use PushesToPhones;

    public const KIND = 'inventory.order.waiting';

    public function __construct(
        private readonly int $orderId,
        private readonly string $number,
        private readonly string $shop,
        private readonly string $amount,
        private readonly string $placedBy,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'icon' => 'drawer',
            'accent' => 'amber',
            'title' => $this->title(),
            'body' => $this->placedBy !== ''
                ? __(':number · placed by :name', ['number' => $this->number, 'name' => $this->placedBy])
                : $this->number,
            'url' => route('inventory.orders', ['open' => $this->orderId], false),
            'purchase_order_id' => $this->orderId,
        ];
    }

    /**
     * The phone push: `type` and `id`, and `extra.kind` so the app opens the
     * item on its Store approvals (GET /inventory/approvals); `route` is the
     * home, whose "Store: waiting for you" card lists it too.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string, extra: array<string, string>}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => __('Order waiting to be passed'),
            'body' => $this->placedBy !== ''
                ? __(':what. Placed by :name.', ['what' => $this->title(), 'name' => $this->placedBy])
                : $this->title().'.',
            'route' => '/home',
            'type' => self::KIND,
            'id' => (string) $this->orderId,
            // The app opens the item on GET /inventory/approvals by kind + id.
            'extra' => ['kind' => 'order'],
        ];
    }

    private function title(): string
    {
        return __('Order to :shop for :amount is waiting for you to pass it', [
            'shop' => $this->shop !== '' ? $this->shop : __('a shop'),
            'amount' => Money::rupees((float) $this->amount),
        ]);
    }
}
