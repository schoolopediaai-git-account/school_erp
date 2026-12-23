<?php

namespace App\Notifications;

use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * A teacher or a member of staff asked the store for items (owner,
 * 2026-12-13): to every active staff login holding inventory.entry - who
 * may give them on the Requests page - never the asker
 * (StoreWaitingService::requestAsked). The bell and, with the app on a
 * phone, a push. The asker hears back through StockRequestDecided.
 */
class StockRequestAsked extends Notification
{
    use PushesToPhones;

    public const KIND = 'inventory.request.asked';

    /**
     * @param  list<string>  $items  the first few items asked for
     */
    public function __construct(
        private readonly int $requestId,
        private readonly string $number,
        private readonly string $askedBy,
        private readonly int $count,
        private readonly ?string $neededBy,
        private readonly array $items,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'icon' => 'drawer',
            'accent' => 'amber',
            'title' => $this->title(),
            'body' => trim($this->number.($this->items !== [] ? ' · '.implode(', ', $this->items) : '')),
            'url' => route('inventory.requests', ['give' => $this->requestId], false),
            'stock_request_id' => $this->requestId,
            'needed_by' => $this->neededBy,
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
            'title' => __('Items asked for'),
            'body' => $this->title().'.',
            'route' => '/home',
            'type' => self::KIND,
            'id' => (string) $this->requestId,
            // The app opens the item on GET /inventory/approvals by kind + id.
            'extra' => ['kind' => 'request'],
        ];
    }

    private function title(): string
    {
        $who = $this->askedBy !== '' ? $this->askedBy : __('Somebody');
        $what = trans_choice('{1}1 item|[2,*]:count items', $this->count, ['count' => $this->count]);

        return $this->neededBy !== null
            ? __(':name asked for :what (needed by :date)', ['name' => $who, 'what' => $what, 'date' => Carbon::parse($this->neededBy)->format('d/m/Y')])
            : __(':name asked for :what', ['name' => $who, 'what' => $what]);
    }
}
