<?php

namespace App\Services\Inventory;

use App\Models\Accounts\Ledger;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockRequest;
use App\Models\User;
use App\Notifications\InventoryApprovalWaiting;
use App\Notifications\PurchaseOrderWaiting;
use App\Notifications\StockRequestAsked;
use App\Support\Access\Abilities;
use App\Support\License\LicenseModules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Insidedigit\ErpLicence\License;
use Throwable;

/**
 * What waits in the store for somebody to act on it (owner, 2026-12-13):
 * an order to a shop waiting to be passed, items a teacher asked for and the
 * store has not given yet, and a damaged or lost entry above the limit or a
 * stock count waiting on the Approvals page.
 *
 * Two jobs, answered once for the bell, the phone, the web dashboard and the
 * app's home:
 *
 *   - **telling** the people who can act, the moment something starts
 *     waiting (orderWaiting, requestAsked, writeOffWaiting, countWaiting):
 *     every active staff login holding the ability - `inventory.approve` to
 *     pass an order, a write-off or a count, `inventory.entry` to give
 *     items - never the person who caused it;
 *   - **counting** what still waits, with the oldest few, for the dashboard
 *     card "Store: waiting for you" (summary).
 *
 * Stores are not tied to an accounts company (StoreCompanies: the company is
 * on the entry or the order, not the store), and the store's own pages show
 * every order and request to everybody who may open them. So neither the
 * people told nor the figures are narrowed by company - they follow the
 * pages. The store is not kept per session either: the figures are the
 * pages' own, whatever session the top bar shows.
 *
 * With the licence's inventory module off nothing is sent and nothing is
 * counted. A failure to notify never undoes what was saved: it is reported
 * and the request carries on.
 */
class StoreWaitingService
{
    /** Passes orders, write-offs and counts (the Approvals page). */
    public const APPROVE = 'inventory.approve';

    /** Gives the items asked for (Requests page), and places orders. */
    public const GIVE = 'inventory.entry';

    /**
     * Passing an order: inventory.approve alone - on the app's Store
     * approvals (GET /inventory/approvals) it needs nothing more. The
     * website's Orders page also needs inventory.entry.
     */
    public const ORDERS = [self::APPROVE];

    /** Whether the licence carries the store at all. */
    public function isOn(): bool
    {
        return ! LicenseModules::isOff(self::APPROVE, app(License::class)->current()->disabledModules());
    }

    /**
     * Every active staff login (super admin included) that holds every one
     * of $abilities right now - Settings -> Permissions and a person's own
     * ticks both count - less the one left out.
     *
     * @param  list<string>  $abilities
     * @return Collection<int, User>
     */
    public function holders(array $abilities, ?int $except = null): Collection
    {
        if (! $this->isOn()) {
            return collect();
        }

        return User::query()
            ->whereHas('role', fn ($q) => $q->whereIn('scope', ['system', 'staff']))
            ->whereNull('blocked_at')
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))
            ->with('role')
            ->get()
            ->filter(fn (User $user) => collect($abilities)->every(fn (string $a) => Abilities::allows($user, $a)))
            ->values();
    }

    // ------------------------------------------------------------ telling

    /** An order to a shop is waiting to be passed. */
    public function orderWaiting(PurchaseOrder $order): void
    {
        $this->tell(self::ORDERS, $order->submitted_by ?? $order->created_by, fn () => new PurchaseOrderWaiting(
            $order->id,
            $order->number,
            $this->shopNameOf($order->vendor_ledger_id),
            (string) $order->total_amount,
            $this->nameOf($order->submitted_by ?? $order->created_by),
        ));
    }

    /** A teacher or a member of staff asked the store for items. */
    public function requestAsked(StockRequest $request): void
    {
        $request->loadMissing(['lines.item', 'lines.variant.item', 'asker', 'staff']);

        $this->tell([self::GIVE], $request->asked_by, fn () => new StockRequestAsked(
            $request->id,
            $request->number,
            $this->askerName($request),
            $request->lines->count(),
            $request->needed_by?->toDateString(),
            $request->lines->map(fn ($l) => $l->label())->filter()->take(3)->values()->all(),
        ));
    }

    /** A damaged or lost entry above the limit waits on the Approvals page. */
    public function writeOffWaiting(StockEntry $entry): void
    {
        $entry->loadMissing(['store:id,name', 'creator:id,name', 'lines']);

        $this->tell([self::APPROVE], $entry->created_by, fn () => InventoryApprovalWaiting::writeOff(
            $entry->id,
            $entry->number,
            (string) $entry->total_amount,
            (string) ($entry->store?->name ?? ''),
            $this->nameOf($entry->created_by),
            $entry->lines->count(),
        ));
    }

    /** A stock count was sent to be passed. */
    public function countWaiting(StockCount $count, User $by): void
    {
        $count->loadMissing('store:id,name');
        $differences = $count->lines()->whereNotNull('difference')->where('difference', '!=', 0)->count();

        $this->tell([self::APPROVE], $by->id, fn () => InventoryApprovalWaiting::count(
            $count->id,
            (string) ($count->store?->name ?? ''),
            $by->name,
            $differences,
        ));
    }

    /**
     * Send one notice to everybody who holds $abilities but the person who
     * caused it. Never throws: the order, request or entry is already saved.
     *
     * @param  list<string>  $abilities
     * @param  callable(): object  $make
     */
    private function tell(array $abilities, ?int $except, callable $make): void
    {
        try {
            $people = $this->holders($abilities, $except);

            if ($people->isNotEmpty()) {
                Notification::send($people, $make());
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------ counting

    /**
     * What waits, for the dashboard card. Each part comes only for somebody
     * who may act on it, as $can answers (the person's abilities on the web,
     * the token's over the API): orders and the Approvals page's rows with
     * inventory.approve, items asked for with inventory.entry. A part left
     * out is absent, not zero. An order's `url` (the website's Orders page,
     * which needs inventory.entry as well) is null for somebody without it -
     * they pass orders on the app.
     *
     * @param  callable(string): bool  $can
     * @return array{
     *     orders?: array{count: int, oldest: list<array{id: int, number: string, shop: string, amount: string, by: string, since: ?string, url: ?string}>},
     *     requests?: array{count: int, oldest: list<array{id: int, number: string, by: string, items: int, needed_by: ?string, since: ?string, url: string}>},
     *     approvals?: array{count: int, oldest: list<array{key: string, kind: string, title: string, store: string, by: string, amount: ?string, since: ?string, url: string}>},
     *     total: int
     * }
     */
    public function summary(callable $can, int $limit = 3): array
    {
        $out = ['total' => 0];

        if (! $this->isOn()) {
            return $out;
        }

        $approve = $can(self::APPROVE);
        $give = $can(self::GIVE);

        if ($approve) {
            $out['orders'] = $this->orders($limit, $give);
        }

        if ($give) {
            $out['requests'] = $this->requests($limit);
        }

        if ($approve) {
            $out['approvals'] = $this->approvals($limit);
        }

        foreach (['orders', 'requests', 'approvals'] as $part) {
            $out['total'] += $out[$part]['count'] ?? 0;
        }

        return $out;
    }

    /** @return array{count: int, oldest: list<array{id: int, number: string, shop: string, amount: string, by: string, since: ?string, url: ?string}>} */
    private function orders(int $limit, bool $mayOpen): array
    {
        $query = PurchaseOrder::query()->where('status', PurchaseOrder::WAITING);
        $count = (clone $query)->count();

        $rows = $count === 0 ? collect() : $query->orderBy('submitted_at')->orderBy('id')->limit($limit)
            ->get(['id', 'number', 'vendor_ledger_id', 'total_amount', 'submitted_by', 'created_by', 'submitted_at']);

        $shops = $this->shopNames($rows->pluck('vendor_ledger_id')->all());
        $names = $this->names($rows->map(fn (PurchaseOrder $o) => $o->submitted_by ?? $o->created_by)->all());

        return [
            'count' => $count,
            'oldest' => $rows->map(fn (PurchaseOrder $o) => [
                'id' => (int) $o->id,
                'number' => $o->number,
                'shop' => $shops[$o->vendor_ledger_id] ?? '',
                'amount' => bcadd((string) $o->total_amount, '0', 2),
                'by' => $names[$o->submitted_by ?? $o->created_by] ?? '',
                'since' => $o->submitted_at?->toIso8601String(),
                'url' => $mayOpen ? route('inventory.orders', ['open' => $o->id]) : null,
            ])->values()->all(),
        ];
    }

    /** @return array{count: int, oldest: list<array{id: int, number: string, by: string, items: int, needed_by: ?string, since: ?string, url: string}>} */
    private function requests(int $limit): array
    {
        $query = StockRequest::query()->open();
        $count = (clone $query)->count();

        // The Requests page's order: the soonest needed first, no date last, then the oldest.
        $rows = $count === 0 ? collect() : $query->with(['asker:id,name', 'staff'])->withCount('lines')
            ->orderByRaw('needed_by IS NULL')->orderBy('needed_by')->orderBy('id')
            ->limit($limit)->get();

        return [
            'count' => $count,
            'oldest' => $rows->map(fn (StockRequest $r) => [
                'id' => (int) $r->id,
                'number' => $r->number,
                'by' => $this->askerName($r),
                'items' => (int) $r->getAttribute('lines_count'),
                'needed_by' => $r->needed_by?->toDateString(),
                'since' => $r->created_at?->toIso8601String(),
                'url' => route('inventory.requests', ['give' => $r->id]),
            ])->values()->all(),
        ];
    }

    /** @return array{count: int, oldest: list<array{key: string, kind: string, title: string, store: string, by: string, amount: ?string, since: ?string, url: string}>} */
    private function approvals(int $limit): array
    {
        $entries = StockEntry::query()->where('status', StockEntry::PENDING);
        $counts = StockCount::query()->where('status', StockCount::SUBMITTED);
        $total = (clone $entries)->count() + (clone $counts)->count();

        if ($total === 0) {
            return ['count' => 0, 'oldest' => []];
        }

        $rows = collect();
        foreach ($entries->with(['store:id,name', 'creator:id,name'])->orderBy('created_at')->orderBy('id')->limit($limit)->get() as $e) {
            $rows->push([
                'key' => 'entry-'.$e->id,
                'kind' => 'writeoff',
                'title' => $e->number,
                'store' => (string) ($e->store?->name ?? ''),
                'by' => (string) ($e->creator?->name ?? ''),
                'amount' => bcadd((string) $e->total_amount, '0', 2),
                'since' => $e->created_at?->toIso8601String(),
                'url' => route('inventory.approvals', ['open' => 'entry-'.$e->id]),
            ]);
        }
        foreach ($counts->with(['store:id,name', 'counter:id,name'])->orderBy('submitted_at')->orderBy('id')->limit($limit)->get() as $c) {
            $rows->push([
                'key' => 'count-'.$c->id,
                'kind' => 'count',
                'title' => __('Count of :store', ['store' => $c->store?->name]),
                'store' => (string) ($c->store?->name ?? ''),
                'by' => (string) ($c->counter?->name ?? ''),
                'amount' => null,
                'since' => $c->submitted_at?->toIso8601String(),
                'url' => route('inventory.approvals', ['open' => 'count-'.$c->id]),
            ]);
        }

        return [
            'count' => $total,
            'oldest' => $rows->sortBy(fn (array $r) => ($r['since'] ?? '').$r['key'])->take($limit)->values()->all(),
        ];
    }

    // ------------------------------------------------------------ names

    /** A shop's name by its ledger id, of any company of this school. */
    public function shopNameOf(?int $ledgerId): string
    {
        return $ledgerId === null ? '' : ($this->shopNames([$ledgerId])[$ledgerId] ?? '');
    }

    /**
     * Shop names by ledger id - of any accounts company of this school: an
     * order may be in a company other than the one the reader has open.
     *
     * @param  list<int|null>  $ids
     * @return array<int, string>
     */
    private function shopNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            return [];
        }

        // scope-exempt: a shop of any company of this school; the school scope still applies.
        return Ledger::query()->withoutGlobalScope('company')->whereKey($ids)->pluck('name', 'id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
    }

    private function nameOf(?int $userId): string
    {
        return $userId === null ? '' : ($this->names([$userId])[$userId] ?? '');
    }

    /**
     * @param  list<int|null>  $ids
     * @return array<int, string>
     */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : User::query()->whereKey($ids)->pluck('name', 'id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
    }

    /** The staff member's own name when the request is theirs, else the login's. */
    private function askerName(StockRequest $request): string
    {
        $staff = $request->staff;

        return $staff !== null ? $staff->fullName() : (string) ($request->asker?->name ?? '');
    }
}
