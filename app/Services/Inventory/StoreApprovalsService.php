<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use App\Models\User;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Support\Carbon;

/**
 * The store's approvals on the phone (owner, 2026-12-13): what waits for this
 * person, item by item, and the actions on it - `GET /inventory/approvals`
 * and its POSTs (Api\V1\InventoryApprovalController).
 *
 * Nothing is decided here. Every action is the very service method the
 * website calls - PurchaseOrderService::pass/refuse, StockRequestService::
 * give/refuse, StockService::approve/reject, StockCountService::approve/
 * reject - so the phone and the screens cannot disagree. This class only
 * reads the waiting things into one shape, and fills a "give everything
 * still to give" Stock out for a request the way the Requests page does.
 *
 * Every section follows its ability, as $can answers (the token's):
 * orders, write-offs and counts with inventory.approve, requests with
 * inventory.entry. A section the person may not act on is null.
 */
class StoreApprovalsService
{
    public function __construct(
        private readonly PurchaseOrderService $orders,
        private readonly StockRequestService $requests,
        private readonly StockService $stock,
        private readonly StockCountService $counts,
        private readonly InventoryMasterService $masters,
    ) {}

    /**
     * Everything waiting, oldest first, a section per kind.
     *
     * @param  callable(string): bool  $can
     * @return array{orders: ?list<array<string, mixed>>, requests: ?list<array<string, mixed>>, write_offs: ?list<array<string, mixed>>, counts: ?list<array<string, mixed>>}
     */
    public function waiting(callable $can, ?User $viewer = null): array
    {
        $approve = $can(StoreWaitingService::APPROVE);
        $give = $can(StoreWaitingService::GIVE);

        return [
            'orders' => $approve
                ? PurchaseOrder::query()->where('status', PurchaseOrder::WAITING)
                    ->with(self::ORDER_WITH)->orderBy('submitted_at')->orderBy('id')->get()
                    ->map(fn (PurchaseOrder $o) => $this->order($o, $can, $viewer))->values()->all()
                : null,
            'requests' => $give
                ? StockRequest::query()->open()->with(self::REQUEST_WITH)->orderBy('created_at')->orderBy('id')->get()
                    ->map(fn (StockRequest $r) => $this->request($r, $can, $viewer))->values()->all()
                : null,
            'write_offs' => $approve
                ? StockEntry::query()->where('type', StockEntry::WRITEOFF)->where('status', StockEntry::PENDING)
                    ->with(self::WRITEOFF_WITH)->orderBy('created_at')->orderBy('id')->get()
                    ->map(fn (StockEntry $e) => $this->writeOff($e, $can, $viewer))->values()->all()
                : null,
            'counts' => $approve
                ? StockCount::query()->where('status', StockCount::SUBMITTED)->with(self::COUNT_WITH)
                    ->orderBy('submitted_at')->orderBy('id')->get()
                    ->map(fn (StockCount $c) => $this->count($c, $can, $viewer))->values()->all()
                : null,
        ];
    }

    // ------------------------------------------------------------ actions

    /** @return array<string, mixed> the order, as it is now */
    public function pass(PurchaseOrder $order, User $by, callable $can): array
    {
        return $this->order($this->orders->pass($order, $by)->fresh(self::ORDER_WITH) ?? $order, $can, $by);
    }

    /** @return array<string, mixed> */
    public function refuseOrder(PurchaseOrder $order, string $reason, User $by, callable $can): array
    {
        return $this->order($this->orders->refuse($order, $reason, $by)->fresh(self::ORDER_WITH) ?? $order, $can, $by);
    }

    /**
     * Give a request: by default every line still to give, exactly as asked,
     * from the default store, today; or the lines named, each `{line_id,
     * qty}` in the item's own unit. One Stock out, through
     * StockRequestService::give - its rules, its refusals.
     *
     * @param  list<array{line_id: int, qty: float|int|string}>|null  $lines
     * @return array<string, mixed>
     *
     * @throws DomainRefusal
     */
    public function give(StockRequest $request, ?array $lines, User $by, callable $can): array
    {
        $request->loadMissing(self::REQUEST_WITH);
        $asked = $request->lines->keyBy('id');

        $picked = $lines === null
            ? $request->lines->filter(fn (StockRequestLine $l) => bccomp($l->remaining(), '0', 3) > 0)
                ->map(fn (StockRequestLine $l) => ['line' => $l, 'qty' => $l->remaining()])->values()->all()
            : array_map(function (array $l, int $i) use ($asked) {
                $line = $asked->get((int) $l['line_id'])
                    ?? throw DomainRefusal::forField("lines.{$i}.line_id", __('This line is not on the request.'));

                return ['line' => $line, 'qty' => (string) $l['qty']];
            }, array_values($lines), array_keys(array_values($lines)));

        if ($picked === []) {
            throw new DomainRefusal(__('Nothing is left to give on this request.'));
        }

        $payload = [];
        foreach ($picked as $i => $p) {
            /** @var StockRequestLine $line */
            $line = $p['line'];
            $variantId = $this->variantFor($line)
                ?? throw DomainRefusal::forField("lines.{$i}.line_id", __('Choose the size on the website: :item comes in more than one size.', ['item' => $line->label()]));

            $payload[] = ['item_variant_id' => $variantId, 'qty' => $p['qty'], 'stock_request_line_id' => (int) $line->id];
        }

        $settings = $this->masters->ensureStarter();
        $storeId = $settings->default_store_id ?? array_key_first($this->masters->storeOptions())
            ?? throw new DomainRefusal(__('The store has no store to give from. Add one on the website.'));

        $this->requests->give($request, [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => $storeId,
            'lines' => $payload,
        ], $by);

        return $this->request($request->fresh(self::REQUEST_WITH) ?? $request, $can, $by);
    }

    /** @return array<string, mixed> */
    public function refuseRequest(StockRequest $request, string $reason, User $by, callable $can): array
    {
        return $this->request($this->requests->refuse($request, $reason, $by)->fresh(self::REQUEST_WITH) ?? $request, $can, $by);
    }

    /** @return array<string, mixed> */
    public function approveWriteOff(StockEntry $entry, User $by, callable $can): array
    {
        return $this->writeOff($this->stock->approve($entry, $by)->fresh(self::WRITEOFF_WITH) ?? $entry, $can, $by);
    }

    /** @return array<string, mixed> */
    public function rejectWriteOff(StockEntry $entry, string $reason, User $by, callable $can): array
    {
        return $this->writeOff($this->stock->reject($entry, $reason, $by)->fresh(self::WRITEOFF_WITH) ?? $entry, $can, $by);
    }

    /** @return array<string, mixed> */
    public function approveCount(StockCount $count, User $by, callable $can): array
    {
        return $this->count($this->counts->approve($count, $by)->fresh(self::COUNT_WITH) ?? $count, $can, $by);
    }

    /** @return array<string, mixed> */
    public function rejectCount(StockCount $count, string $reason, User $by, callable $can): array
    {
        return $this->count($this->counts->reject($count, $reason, $by)->fresh(self::COUNT_WITH) ?? $count, $can, $by);
    }

    // ------------------------------------------------------------ the shape

    private const ORDER_WITH = ['store:id,name', 'lines.variant.item.unit', 'lines.unit'];

    private const REQUEST_WITH = ['lines.item.unit', 'lines.variant.item', 'asker.staff', 'staff'];

    private const WRITEOFF_WITH = ['store:id,name', 'creator.staff', 'lines.variant.item.unit', 'lines.unit', 'lines.reason:id,name'];

    private const COUNT_WITH = ['store:id,name', 'counter.staff'];

    /** @return array<string, mixed> */
    private function order(PurchaseOrder $o, callable $can, ?User $viewer): array
    {
        $by = User::query()->with('staff')->find($o->submitted_by ?? $o->created_by);
        $shop = app(StoreWaitingService::class)->shopNameOf($o->vendor_ledger_id);
        $open = $o->status === PurchaseOrder::WAITING && $can(StoreWaitingService::APPROVE);

        return $this->item(
            (int) $o->id, 'order',
            __('Order to :shop', ['shop' => $shop !== '' ? $shop : __('a shop')]),
            $o->number.' · '.trans_choice('{1}1 item|[2,*]:count items', $o->lines->count(), ['count' => $o->lines->count()]),
            $by, $viewer, $o->submitted_at ?? $o->created_at,
            (float) $o->total_amount, $o->store?->name, $o->expected_on?->toDateString(), $o->notes,
            $o->lines->map(fn ($l) => [
                'item' => (string) ($l->variant?->item?->name ?? ''),
                'size' => $this->size($l->variant),
                'qty' => (float) $l->qty,
                'unit' => $l->unit?->code,
                'rate' => (float) $l->rate,
                'amount' => (float) $l->amount,
                'in_stock' => $l->variant !== null ? (float) $this->stock->inStock((int) $l->item_variant_id, (int) $o->store_id) : null,
            ])->values()->all(),
            $open, $open,
        );
    }

    /** @return array<string, mixed> */
    private function request(StockRequest $r, callable $can, ?User $viewer): array
    {
        $storeId = $this->masters->ensureStarter()->default_store_id;
        $open = $r->isOpen() && $can(StoreWaitingService::GIVE);
        $who = $r->staff !== null ? $r->staff->fullName() : (string) ($r->asker?->name ?? '');

        $item = $this->item(
            (int) $r->id, 'request',
            __(':name asked for :what', ['name' => $who !== '' ? $who : __('Somebody'), 'what' => trans_choice('{1}1 item|[2,*]:count items', $r->lines->count(), ['count' => $r->lines->count()])]),
            $r->number.' · '.$r->statusLabel(),
            $r->asker, $viewer, $r->created_at,
            null, null, $r->needed_by?->toDateString(), $r->note,
            [],
            $open, $open,
        );

        // Request lines carry line_id (for a part give) and what is still to give.
        $item['lines'] = $r->lines->map(function (StockRequestLine $l) use ($storeId) {
            $variantId = $this->variantFor($l);

            return [
                'line_id' => (int) $l->id,
                'item' => (string) ($l->item?->name ?? ''),
                'size' => $this->size($l->variant),
                'qty' => (float) $l->remaining(),
                'unit' => $l->item?->unit?->code,
                'rate' => null,
                'amount' => null,
                'in_stock' => $variantId !== null && $storeId !== null ? (float) $this->stock->inStock($variantId, (int) $storeId) : null,
            ];
        })->values()->all();

        return $item;
    }

    /** @return array<string, mixed> */
    private function writeOff(StockEntry $e, callable $can, ?User $viewer): array
    {
        $open = $e->status === StockEntry::PENDING && $can(StoreWaitingService::APPROVE);

        return $this->item(
            (int) $e->id, 'write_off',
            __('Write-off: :what', ['what' => trans_choice('{1}1 item|[2,*]:count items', $e->lines->count(), ['count' => $e->lines->count()])]),
            $e->number.' · '.$e->lines->map(fn ($l) => $l->reason?->name)->filter()->unique()->implode(', '),
            $e->creator, $viewer, $e->created_at,
            (float) $e->total_amount, $e->store?->name, null, $e->notes,
            $e->lines->map(fn ($l) => [
                'item' => (string) ($l->variant?->item?->name ?? ''),
                'size' => $this->size($l->variant),
                'qty' => (float) $l->qty,
                'unit' => $l->unit?->code,
                'rate' => (float) $l->rate,
                'amount' => (float) $l->amount,
                'in_stock' => $l->variant !== null ? (float) $this->stock->inStock((int) $l->item_variant_id, (int) $e->store_id) : null,
            ])->values()->all(),
            $open, $open,
        );
    }

    /** @return array<string, mixed> */
    private function count(StockCount $c, callable $can, ?User $viewer): array
    {
        $open = $c->status === StockCount::SUBMITTED && $can(StoreWaitingService::APPROVE);
        // Only the lines counted differently, as on the Approvals page.
        $lines = $this->counts->lines($c, true);

        return $this->item(
            (int) $c->id, 'count',
            __('Stock count: :store', ['store' => (string) ($c->store?->name ?? '')]),
            trans_choice('{0}Everything matched|{1}1 item counted differently|[2,*]:count items counted differently', $lines->count(), ['count' => $lines->count()]),
            $c->counter, $viewer, $c->submitted_at ?? $c->created_at,
            null, $c->store?->name, null, $c->getAttribute('notes'),
            $lines->map(fn ($l) => [
                'item' => (string) ($l->variant?->item?->name ?? ''),
                'size' => $this->size($l->variant),
                // What was found; in_stock is what the books said when the count began.
                'qty' => (float) $l->counted_qty,
                'unit' => $l->variant?->item?->unit?->code,
                'rate' => null,
                'amount' => null,
                'in_stock' => (float) $l->system_qty,
            ])->values()->all(),
            $open, $open,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function item(
        int $id, string $kind, string $title, string $subtitle, ?User $by, ?User $viewer, mixed $at,
        ?float $amount, ?string $store, ?string $neededBy, ?string $note, array $lines, bool $canApprove, bool $canRefuse,
    ): array {
        return [
            'id' => $id,
            'kind' => $kind,
            'title' => $title,
            'subtitle' => $subtitle,
            'by' => [
                'id' => (int) ($by?->id ?? 0),
                'name' => $by !== null ? ($by->staff?->fullName() ?? $by->name) : '',
                'photo_url' => StaffPhotoUrl::forUser($by, $viewer),
            ],
            'at' => $at instanceof Carbon ? $at->toIso8601String() : null,
            'amount' => $amount,
            'store' => $store,
            'needed_by' => $neededBy,
            'note' => $note,
            'lines' => $lines,
            'can_approve' => $canApprove,
            'can_refuse' => $canRefuse,
        ];
    }

    private function size(?ItemVariant $variant): ?string
    {
        return $variant === null || $variant->size === '' ? null : $variant->size;
    }

    /**
     * The size a request line gives: its own, or the item's only active
     * size. Null when the teacher did not say and the item has several.
     */
    private function variantFor(StockRequestLine $line): ?int
    {
        if ($line->item_variant_id !== null) {
            return (int) $line->item_variant_id;
        }

        $ids = ItemVariant::query()->where('item_id', $line->item_id)->where('is_active', true)->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }
}
