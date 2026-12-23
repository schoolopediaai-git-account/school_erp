<?php

namespace App\Services\Inventory;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\StockRequestDecided;
use App\Services\Accounts\FinancialYearService;
use App\Services\DocumentNumberService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * "Ask for items" (inventory-module.md §5.8, M19-31) - a teacher or a head
 * asks the store for things; the store keeper gives them, in one go or in
 * parts, or refuses with a reason. Every screen and the API call these
 * methods; nothing else writes stock_requests, stock_request_lines or
 * stock_request_entries.
 *
 *   ask($data, $user)               a new request, numbered ASK/2026-27/0001
 *   cancel($request, $user)         the asker takes it back - only before anything is given
 *   refuse($request, $reason, $user)  the store says no (to the rest, if part was given)
 *   give($request, $data, $user)    a Stock out (StockService::issue) to the asker's
 *                                   department and staff record, linked to the request;
 *                                   part of it is fine, the rest stays waiting
 *   syncGiven($request)             what was given worked out again from the linked
 *                                   Stock outs still posted - after "Correct a mistake"
 *
 *   mine($user)       what this person asked for, newest first
 *   waiting()         the store's list: waiting and part given, soonest needed first
 *   closed()          given, refused and cancelled, newest first
 *   itemMatches($t)   items a teacher can ask for, by name or code - no stock, no money
 *
 * The asker is told (a database notification) when their request is given or
 * refused.
 *
 * Quantities on a request are in the item's own unit. A give may use a pack
 * unit (box of 10); what it gave is counted in the item's unit from the Stock
 * out lines (base_qty) and may not be more than is still to give on a line.
 *
 * Only an active setting `staff_requests` lets anybody ask; a request already
 * made can still be given or refused after it is switched off.
 */
class StockRequestService
{
    /** Most lines one request may carry. */
    public const MAX_LINES = 30;

    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly LookupCatalogue $lookups,
        private readonly StockService $stock,
    ) {}

    // ------------------------------------------------------------ rules

    /**
     * The fields of a request - for the Ask screen and the API to share.
     *
     * lines: item_id, item_variant_id (blank when the size is not known), qty in the item's unit
     *
     * @return array<string, list<mixed>>
     */
    public static function askRules(): array
    {
        return [
            'department_code' => ['nullable', 'string', 'max:20'],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.item_variant_id' => ['nullable', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999', 'decimal:0,3'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'lines.required' => __('Add at least one item.'),
            'lines.min' => __('Add at least one item.'),
            'lines.max' => __('Ask for at most :max items at a time.', ['max' => self::MAX_LINES]),
            'lines.*.item_id.required' => __('Choose the item.'),
            'lines.*.qty.required' => __('Enter how many.'),
            'lines.*.qty.numeric' => __('Enter how many, as a number.'),
            'lines.*.qty.gt' => __('Enter how many - more than zero.'),
            'lines.*.qty.max' => __('That is too many. Check the number.'),
            'lines.*.qty.decimal' => __('Up to 3 digits after the point.'),
            'needed_by.after_or_equal' => __('The date needed cannot be in the past.'),
            'needed_by.date_format' => __('Enter the date as dd/mm/yyyy.'),
            'note.max' => __('Keep the note under 500 letters.'),
        ];
    }

    /** Whether the school lets staff ask the store (Store setup -> Settings). */
    public function isOn(): bool
    {
        return (bool) InventorySetting::current()->staff_requests;
    }

    // ------------------------------------------------------------ asking

    /**
     * A new request from this person, for their department (or themselves).
     *
     * @param  array<string, mixed>  $data  fields of askRules()
     *
     * @throws DomainRefusal
     */
    public function ask(array $data, User $user): StockRequest
    {
        if (! $user->can('inventory.request')) {
            throw new DomainRefusal(__('You do not have permission to ask the store for items.'));
        }

        if (! $this->isOn()) {
            throw new DomainRefusal(__('Asking the store for items is switched off for this school.'));
        }

        $values = Validator::make($data, self::askRules(), self::messages(), [
            'needed_by' => __('date needed'),
            'lines.*.qty' => __('quantity'),
        ])->validate();

        $departmentId = null;
        if (($values['department_code'] ?? null) !== null && $values['department_code'] !== '') {
            $departmentId = $this->lookups->find('department', (string) $values['department_code'])
                ?? throw DomainRefusal::forField('department_code', __('Choose the department from the list.'));
        }

        $staffId = $this->staffIdOf($user);

        if ($departmentId === null && $staffId === null) {
            throw DomainRefusal::forField('department_code', __('Choose the department these items are for.'));
        }

        $lines = $this->resolveAskLines(array_values($values['lines']));

        $request = DB::transaction(function () use ($values, $user, $staffId, $departmentId, $lines) {
            $today = Carbon::today()->toDateString();
            [, , $yearName] = FinancialYearService::bounds($today);
            $n = $this->numbers->next('INV-ASK', (int) substr($yearName, 0, 4));

            $request = StockRequest::query()->create([
                'number' => sprintf('%s/%s/%04d', InventorySetting::current()->request_prefix ?: 'ASK', $yearName, $n),
                'asked_by' => $user->id,
                'staff_id' => $staffId,
                'department_id' => $departmentId,
                'needed_by' => $values['needed_by'] ?? null,
                'status' => StockRequest::WAITING,
                'note' => $this->blank($values['note'] ?? null),
            ]);

            foreach ($lines as $i => $line) {
                StockRequestLine::query()->create([
                    'stock_request_id' => $request->id,
                    'item_id' => $line['item']->id,
                    'item_variant_id' => $line['variant']?->id,
                    'qty' => $line['qty'],
                    'qty_given' => '0',
                    'sort_order' => $i,
                ]);
            }

            return $request->load('lines');
        });

        // Whoever may give items hears at once - the bell and the phone
        // (owner, 2026-12-13); never the asker.
        app(StoreWaitingService::class)->requestAsked($request);

        return $request;
    }

    /**
     * The asker takes their request back. Only their own, and only while
     * nothing has been given on it.
     *
     * @throws DomainRefusal
     */
    public function cancel(StockRequest $request, User $user): StockRequest
    {
        return DB::transaction(function () use ($request, $user) {
            $request = $this->lockOpen($request);

            if ((int) $request->asked_by !== (int) $user->id) {
                throw new DomainRefusal(__('Only the person who asked can cancel it.'));
            }

            if ($request->status !== StockRequest::WAITING) {
                throw new DomainRefusal(__('Part of it was already given, so it cannot be cancelled. Ask the store not to give the rest.'));
            }

            $request->update(['status' => StockRequest::CANCELLED, 'cancelled_at' => now()]);

            return $request;
        });
    }

    // ------------------------------------------------------------ the store

    /**
     * The store says no - to all of it, or to what is still to give when a
     * part was already given. The reason goes to the asker.
     *
     * @throws DomainRefusal
     */
    public function refuse(StockRequest $request, string $reason, User $user): StockRequest
    {
        $this->mayGive($user);

        $reason = trim($reason);
        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Write why, so the teacher knows.'));
        }
        if (mb_strlen($reason) > 300) {
            throw DomainRefusal::forField('reason', __('Keep the reason under 300 letters.'));
        }

        $request = DB::transaction(function () use ($request, $reason, $user) {
            $request = $this->lockOpen($request);

            $request->update([
                'status' => StockRequest::REFUSED,
                'refused_reason' => $reason,
                'refused_by' => $user->id,
                'refused_at' => now(),
            ]);

            return $request;
        });

        $this->tellAsker($request);

        return $request;
    }

    /**
     * Give what was asked for, or part of it: one Stock out from the store
     * to the asker's department and staff record (StockService::issue),
     * linked to the request, in one transaction.
     *
     * $data is a Stock out's (rules('issue')) without who it goes to:
     * entry_date, store_id, notes?, lines. A line that gives a line of the
     * request names it in `stock_request_line_id`, and must be a size of
     * that line's item; a line without it is something extra the store
     * hands over with it.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function give(StockRequest $request, array $data, User $user): StockEntry
    {
        $this->mayGive($user);

        $lines = array_values(is_array($data['lines'] ?? null) ? $data['lines'] : []);

        [$entry, $request] = DB::transaction(function () use ($request, $data, $lines, $user) {
            $request = $this->lockOpen($request);
            $asked = $request->lines()->with('item')->get()->keyBy('id');

            // Which request line each Stock out line gives, checked before anything moves.
            $gives = [];
            foreach ($lines as $i => $line) {
                $lineId = $line['stock_request_line_id'] ?? null;
                if ($lineId === null || $lineId === '') {
                    continue;
                }

                $wanted = $asked->get((int) $lineId)
                    ?? throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('This line is not on the request.'));

                $variantItem = ItemVariant::query()->whereKey((int) ($line['item_variant_id'] ?? 0))->value('item_id');
                if ($variantItem !== null && (int) $variantItem !== (int) $wanted->item_id) {
                    throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('This line was asked for as :item. Choose a size of it.', ['item' => $wanted->item->name]));
                }

                $gives[$i] = $wanted;
            }

            if ($gives === []) {
                throw new DomainRefusal(__('Give at least one of the things that were asked for.'));
            }

            $entry = $this->stock->issue([
                'entry_date' => $data['entry_date'] ?? null,
                'store_id' => $data['store_id'] ?? null,
                'department_code' => $request->department_id !== null ? $this->lookups->code($request->department_id) : null,
                'staff_id' => $request->staff_id,
                'notes' => $this->blank($data['notes'] ?? null) ?? __('For :number', ['number' => $request->number]),
                'lines' => array_map(fn (array $l) => array_diff_key($l, ['stock_request_line_id' => true]), $lines),
            ], $user);

            // What each line gave, in the item's own unit - lines keep their order (sort_order).
            $given = $entry->lines()->orderBy('sort_order')->get()->values();

            foreach ($gives as $i => $wanted) {
                /** @var StockEntryLine|null $row */
                $row = $given->get($i);
                if ($row === null) {
                    continue;
                }

                $after = bcadd((string) $wanted->qty_given, (string) $row->base_qty, 3);
                if (bccomp($after, (string) $wanted->qty, 3) > 0) {
                    throw DomainRefusal::forField("lines.{$i}.qty", __('Only :qty :unit is still to give on this line.', [
                        'qty' => $this->trimQty($wanted->remaining()),
                        'unit' => $wanted->item->unit->code ?? '',
                    ]));
                }

                $wanted->qty_given = $after;
            }

            foreach ($asked as $line) {
                if ($line->isDirty('qty_given')) {
                    $line->save();
                }
            }

            $request->entries()->attach($entry->id);

            $done = $asked->every(fn (StockRequestLine $l) => bccomp($l->remaining(), '0', 3) === 0);
            $request->update([
                'status' => $done ? StockRequest::GIVEN : StockRequest::PART_GIVEN,
                'given_at' => now(),
            ]);

            return [$entry, $request];
        });

        $this->tellAsker($request);

        return $entry;
    }

    /**
     * Work out again what was given on each line, from the linked Stock outs
     * that still stand (status posted) - used after one of them is corrected
     * with "Correct a mistake" (UpdateRequestAfterCorrection). Idempotent: it
     * starts from nought every time.
     *
     * A Stock out line does not keep which request line it gave, so the
     * pieces are shared out by item: first to the lines asked for in that
     * very size, then to any line of the same item still short (a size left
     * blank, or chosen differently by the store keeper), in the request's
     * order - never more than a line asked for. Something extra of the same
     * item handed over with a give may so fill a line that is still short;
     * it was given to the same person, so that is taken as given.
     *
     * Status: a waiting, part given or given request becomes waiting, part
     * given or given by what now stands. A refused or cancelled request keeps
     * its status; only its figures are put right.
     */
    public function syncGiven(StockRequest $request): StockRequest
    {
        return DB::transaction(function () use ($request) {
            $request = StockRequest::query()->whereKey($request->id)->lockForUpdate()->first()
                ?? throw new DomainRefusal(__('That request is no longer on the list.'));

            /** @var array<int, array<int, string>> $left item id => [variant id => base qty] */
            $left = [];
            StockEntryLine::query()
                ->join('stock_entries', 'stock_entries.id', '=', 'stock_entry_lines.stock_entry_id')
                ->join('stock_request_entries', 'stock_request_entries.stock_entry_id', '=', 'stock_entries.id')
                ->join('item_variants', 'item_variants.id', '=', 'stock_entry_lines.item_variant_id')
                ->where('stock_request_entries.stock_request_id', $request->id)
                ->where('stock_entries.type', StockEntry::ISSUE)
                ->where('stock_entries.status', StockEntry::POSTED)
                ->groupBy('item_variants.item_id', 'stock_entry_lines.item_variant_id')
                ->selectRaw('item_variants.item_id AS item_id, stock_entry_lines.item_variant_id AS variant_id, SUM(stock_entry_lines.base_qty) AS qty')
                ->toBase()->get()
                ->each(function ($r) use (&$left) {
                    $left[(int) $r->item_id][(int) $r->variant_id] = bcadd((string) $r->qty, '0', 3);
                });

            $lines = $request->lines()->get();
            $given = $lines->mapWithKeys(fn (StockRequestLine $l) => [$l->id => '0.000'])->all();

            // Takes up to $want from one item's pool - the named size only, or any size.
            $take = function (int $itemId, ?int $variantId, string $want) use (&$left): string {
                $got = '0.000';
                foreach ($left[$itemId] ?? [] as $variant => $qty) {
                    if (($variantId !== null && $variant !== $variantId) || bccomp($want, $got, 3) <= 0) {
                        continue;
                    }
                    $part = bccomp($qty, bcsub($want, $got, 3), 3) > 0 ? bcsub($want, $got, 3) : $qty;
                    $left[$itemId][$variant] = bcsub($qty, $part, 3);
                    $got = bcadd($got, $part, 3);
                }

                return $got;
            };

            // First the lines asked for in a size, from that size ...
            foreach ($lines as $line) {
                if ($line->item_variant_id !== null) {
                    $given[$line->id] = $take((int) $line->item_id, (int) $line->item_variant_id, (string) $line->qty);
                }
            }
            // ... then whatever of the item is left, to any line still short.
            foreach ($lines as $line) {
                $short = bcsub((string) $line->qty, $given[$line->id], 3);
                if (bccomp($short, '0', 3) > 0) {
                    $given[$line->id] = bcadd($given[$line->id], $take((int) $line->item_id, null, $short), 3);
                }
            }

            foreach ($lines as $line) {
                $line->qty_given = $given[$line->id];
                if ($line->isDirty('qty_given')) {
                    $line->save();
                }
            }

            if (in_array($request->status, [...StockRequest::OPEN, StockRequest::GIVEN], true)) {
                $all = $lines->every(fn (StockRequestLine $l) => bccomp($l->remaining(), '0', 3) === 0);
                $some = $lines->contains(fn (StockRequestLine $l) => bccomp((string) $l->qty_given, '0', 3) > 0);

                $request->status = match (true) {
                    $all => StockRequest::GIVEN,
                    $some => StockRequest::PART_GIVEN,
                    default => StockRequest::WAITING,
                };
                if (! $some) {
                    $request->given_at = null;
                }
                if ($request->isDirty()) {
                    $request->save();
                }
            }

            return $request->setRelation('lines', $lines);
        });
    }

    /**
     * What a give starts from: each line still to give, with its item, the
     * size asked for (null when not known) and how many are left - in the
     * item's own unit.
     *
     * @return list<array{stock_request_line_id: int, item_id: int, item_variant_id: ?int, qty: string}>
     */
    public function stillToGive(StockRequest $request): array
    {
        return $request->lines()->get()
            ->filter(fn (StockRequestLine $l) => bccomp($l->remaining(), '0', 3) > 0)
            ->map(fn (StockRequestLine $l) => [
                'stock_request_line_id' => (int) $l->id,
                'item_id' => (int) $l->item_id,
                'item_variant_id' => $l->item_variant_id !== null ? (int) $l->item_variant_id : null,
                'qty' => $this->trimQty($l->remaining()),
            ])->values()->all();
    }

    // ------------------------------------------------------------ lists

    /**
     * What this person asked for, newest first.
     *
     * @return Collection<int, StockRequest>
     */
    public function mine(User $user, int $limit = 30): Collection
    {
        return StockRequest::query()
            ->where('asked_by', $user->id)
            ->with(['lines.item.unit', 'lines.variant.item', 'department'])
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * The store's list: waiting and part given, the soonest needed first
     * (no date last), then the oldest.
     *
     * @return Builder<StockRequest>
     */
    public function waiting(): Builder
    {
        return StockRequest::query()
            ->open()
            ->with(['lines.item.unit', 'lines.variant.item', 'department', 'staff', 'asker'])
            // A request with no date needed goes after every dated one.
            ->orderByRaw('needed_by IS NULL')
            ->orderBy('needed_by')
            ->orderBy('id');
    }

    /**
     * Given, refused and cancelled, newest first.
     *
     * @return Builder<StockRequest>
     */
    public function closed(): Builder
    {
        return StockRequest::query()
            ->whereNotIn('status', StockRequest::OPEN)
            ->with(['lines.item.unit', 'lines.variant.item', 'department', 'staff', 'asker', 'entries'])
            ->latest('updated_at')
            ->latest('id');
    }

    /** One request of this school, with what the screens show. */
    public function find(int $id): ?StockRequest
    {
        return StockRequest::query()
            ->with(['lines.item.unit', 'lines.variant.item', 'department', 'staff', 'asker', 'entries'])
            ->find($id);
    }

    /**
     * Items a teacher may ask for, by name or code (two letters or more),
     * each with its sizes when it has more than one. No stock, no money.
     *
     * @return list<array{id: int, name: string, unit: string, sizes: array<int, string>}>
     */
    public function itemMatches(string $term, int $limit = 12): array
    {
        $term = trim($term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        return Item::query()
            ->where('is_active', true)
            ->search($term)
            ->with(['unit'])
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (Item $item) => [
                'id' => (int) $item->id,
                'name' => (string) $item->name,
                'unit' => (string) $item->unit->code,
                'sizes' => $this->sizesOf((int) $item->id),
            ])->values()->all();
    }

    /**
     * One item a teacher may ask for, in itemMatches()' shape - null when it
     * is no longer on the list.
     *
     * @return array{id: int, name: string, unit: string, sizes: array<int, string>}|null
     */
    public function askable(int $itemId): ?array
    {
        $item = Item::query()->where('is_active', true)->with('unit')->find($itemId);

        return $item === null ? null : [
            'id' => (int) $item->id,
            'name' => (string) $item->name,
            'unit' => (string) $item->unit->code,
            'sizes' => $this->sizesOf((int) $item->id),
        ];
    }

    /**
     * The sizes of an item, id => size - empty when it has one size.
     *
     * @return array<int, string>
     */
    public function sizesOf(int $itemId): array
    {
        $sizes = ItemVariant::query()->where('item_id', $itemId)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->pluck('size', 'id')
            ->map(fn ($size) => (string) $size)->all();

        return count($sizes) > 1 ? $sizes : [];
    }

    /** The department code this person's staff record is in, to start the form with. */
    public function departmentCodeOf(User $user): ?string
    {
        $departmentId = Staff::query()->where('user_id', $user->id)->value('department_id');

        return $departmentId !== null ? $this->lookups->code((int) $departmentId) : null;
    }

    /** Whether this person has a staff record (so may ask for themselves, without a department). */
    public function hasStaffRecord(User $user): bool
    {
        return $this->staffIdOf($user) !== null;
    }

    // ------------------------------------------------------------ helpers

    private function staffIdOf(User $user): ?int
    {
        $id = Staff::query()->where('user_id', $user->id)->value('id');

        return $id !== null ? (int) $id : null;
    }

    private function mayGive(User $user): void
    {
        if (! $user->can('inventory.entry')) {
            throw new DomainRefusal(__('Giving or refusing needs the “Stock in / Stock out” permission.'));
        }
    }

    /** The request, locked for this transaction, refused unless it is still open. */
    private function lockOpen(StockRequest $request): StockRequest
    {
        $fresh = StockRequest::query()->whereKey($request->id)->lockForUpdate()->first()
            ?? throw new DomainRefusal(__('That request is no longer on the list.'));

        if (! $fresh->isOpen()) {
            throw new DomainRefusal(match ($fresh->status) {
                StockRequest::GIVEN => __(':number was already given.', ['number' => $fresh->number]),
                StockRequest::REFUSED => __(':number was already refused.', ['number' => $fresh->number]),
                default => __(':number was cancelled by the person who asked.', ['number' => $fresh->number]),
            });
        }

        return $fresh;
    }

    /**
     * Each line's item, size (if chosen) and quantity, checked.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{item: Item, variant: ?ItemVariant, qty: string}>
     */
    private function resolveAskLines(array $lines): array
    {
        $items = Item::query()->with('unit')->whereIn('id', array_map(fn ($l) => (int) $l['item_id'], $lines))->get()->keyBy('id');

        $resolved = [];
        foreach ($lines as $i => $line) {
            $item = $items->get((int) $line['item_id']);

            if ($item === null || ! $item->is_active) {
                throw DomainRefusal::forField("lines.{$i}.item_id", __('Choose the item from the list.'));
            }

            $variant = null;
            if (($line['item_variant_id'] ?? null) !== null && $line['item_variant_id'] !== '') {
                $variant = ItemVariant::query()->whereKey((int) $line['item_variant_id'])->where('item_id', $item->id)->where('is_active', true)->first()
                    ?? throw DomainRefusal::forField("lines.{$i}.item_variant_id", __('Choose the size from the list.'));
            } else {
                // An item of one size has nothing to choose: that size it is.
                $only = ItemVariant::query()->where('item_id', $item->id)->where('is_active', true)->limit(2)->get();
                $variant = $only->count() === 1 ? $only->first() : null;
            }

            $qty = bcadd((string) $line['qty'], '0', 3);

            if (! $item->unit->allows_fraction && bccomp($qty, bcadd($qty, '0', 0), 3) !== 0) {
                throw DomainRefusal::forField("lines.{$i}.qty", __(':unit are counted whole. Enter a whole number.', ['unit' => $item->unit->code]));
            }

            $resolved[] = ['item' => $item, 'variant' => $variant, 'qty' => $qty];
        }

        return $resolved;
    }

    /** Tell the person who asked what became of it. */
    private function tellAsker(StockRequest $request): void
    {
        $user = User::query()->find($request->asked_by);

        $user?->notify(new StockRequestDecided($request->fresh(['lines.item', 'lines.variant.item']) ?? $request));
    }

    private function blank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}
