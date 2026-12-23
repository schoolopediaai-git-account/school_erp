<?php

namespace App\Notifications;

use App\Models\Inventory\StockRequest;
use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;

/**
 * The store has given, part given or refused what this person asked for
 * ("Ask for items", M19-31). The refusal's reason travels with it - "why"
 * is the first thing anybody asks. The bell and, with the app on a phone,
 * a push that opens "Ask the store" there (owner, 2026-12-13).
 */
class StockRequestDecided extends Notification
{
    use PushesToPhones;

    public const KIND = 'inventory.request.decided';

    public function __construct(private readonly StockRequest $request) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => 'inventory.request',
            'icon' => 'drawer',
            'accent' => match ($this->request->status) {
                StockRequest::GIVEN => 'success',
                StockRequest::PART_GIVEN => 'amber',
                default => 'error',
            },
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => route('inventory.ask', [], false),
            'stock_request_id' => $this->request->id,
        ];
    }

    /**
     * The phone push: `type` and `id` (the request), and `route` the app's
     * "Ask the store" screen, which lists it with its answer.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => $this->body(),
            'route' => '/my-asks',
            'type' => self::KIND,
            'id' => (string) $this->request->id,
        ];
    }

    private function title(): string
    {
        return match ($this->request->status) {
            StockRequest::GIVEN => __('The store has given your items'),
            StockRequest::PART_GIVEN => __('The store has given part of your items'),
            default => __('The store could not give your items'),
        };
    }

    private function body(): string
    {
        $items = $this->request->lines->map(fn ($l) => $l->label())->take(3)->implode(', ');

        return trim($this->request->number.' · '.$items
            .($this->request->status === StockRequest::REFUSED && $this->request->refused_reason ? ' — '.$this->request->refused_reason : ''));
    }
}
