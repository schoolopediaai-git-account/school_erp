<?php

namespace App\Notifications;

use App\Notifications\Concerns\PushesToPhones;
use App\Support\Fees\Money;
use Illuminate\Notifications\Notification;

/**
 * Something waits on the store's Approvals page (owner, 2026-12-13): a
 * damaged or lost entry above the limit, or a stock count sent to be passed.
 * To every active staff login holding inventory.approve, never the person
 * who entered it (StoreWaitingService). The bell and, with the app on a
 * phone, a push.
 *
 * Built with writeOff() or count(); the words are kept as they were then.
 */
class InventoryApprovalWaiting extends Notification
{
    use PushesToPhones;

    public const KIND = 'inventory.approval.waiting';

    private function __construct(
        private readonly string $what,
        private readonly int $subjectId,
        private readonly string $title,
        private readonly string $body,
    ) {}

    public static function writeOff(int $entryId, string $number, string $amount, string $store, string $by, int $items): self
    {
        return new self(
            'writeoff',
            $entryId,
            __('Damaged or lost entry for :amount is waiting for you to pass it', ['amount' => Money::rupees((float) $amount)]),
            implode(' · ', array_filter([
                $number,
                $store,
                trans_choice('{1}1 item|[2,*]:count items', $items, ['count' => $items]),
                $by !== '' ? __('entered by :name', ['name' => $by]) : null,
            ])),
        );
    }

    public static function count(int $countId, string $store, string $by, int $differences): self
    {
        return new self(
            'count',
            $countId,
            __('Stock count of :store is waiting for you to pass it', ['store' => $store !== '' ? $store : __('a store')]),
            implode(' · ', array_filter([
                trans_choice('{0}Everything matched|{1}1 item counted differently|[2,*]:count items counted differently', $differences, ['count' => $differences]),
                $by !== '' ? __('counted by :name', ['name' => $by]) : null,
            ])),
        );
    }

    /** 'entry-5' or 'count-3' - the Approvals page's own key. */
    public function key(): string
    {
        return ($this->what === 'count' ? 'count-' : 'entry-').$this->subjectId;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'icon' => 'drawer',
            'accent' => 'amber',
            'title' => $this->title,
            'body' => $this->body,
            'url' => route('inventory.approvals', ['open' => $this->key()], false),
            // writeoff | count
            'what' => $this->what,
            $this->what === 'count' ? 'stock_count_id' : 'stock_entry_id' => $this->subjectId,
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
            'title' => __('Waiting for you to pass'),
            'body' => $this->title.'.',
            'route' => '/home',
            'type' => self::KIND,
            'id' => (string) $this->subjectId,
            // The app opens the item on GET /inventory/approvals by kind + id.
            'extra' => ['kind' => $this->what === 'count' ? 'count' : 'write_off', 'what' => $this->what],
        ];
    }
}
