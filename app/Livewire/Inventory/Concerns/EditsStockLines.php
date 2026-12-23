<?php

namespace App\Livewire\Inventory\Concerns;

use App\Exceptions\DomainRefusal;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Unit;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The lines of a Stock in or Stock out form - one editor for both
 * (inventory-module.md §2, rules 2-5 and 7). Holds only what the form shows;
 * every rule is StockService's.
 *
 * ## Using it
 *
 *     class StockIn extends Component
 *     {
 *         use EditsStockLines;
 *
 *         protected function stockLineMode(): string { return 'in'; }   // 'in' | 'out'
 *         protected function stockLineStoreId(): ?int { return (int) $this->form['store_id'] ?: null; }
 *     }
 *
 * and in the form's view:
 *
 *     @include('livewire.inventory.partials.stock-lines')
 *
 * When the store changes, call `$this->refreshStockLines()` (the stock shown
 * on every line is that store's). To save:
 *
 *     $entry = $this->postStockLines(fn (array $lines) => $stock->receive([...$this->form, 'lines' => $lines], auth()->user()));
 *     if ($entry) { ... saved ... }
 *
 * `postStockLines()` hands the service the lines in its own shape, and turns
 * a refusal or a validation failure into errors on the right boxes: line
 * errors stay `lines.N.field`; a header error `store_id` goes on
 * `{$stockFormProperty}.store_id` (default `form.store_id`), unless the
 * component names it in `stockTopLevelFields()` (Stock in: `attachment`).
 *
 * Optional hooks a component may override: stockFormProperty(),
 * stockTopLevelFields(), stockLineMatchLimit(), stockLineSizes($variant),
 * stockLineShowsDueBack() (false hides "Back by", e.g. a store-to-store move),
 * stockLineRateEditable() (sale mode: whether the sale price may be typed
 * over), stockLineAllowsQuickItem() (false hides "+ New item").
 *
 * ## Modes
 *
 *   in    Stock in, opening: rate filled from the last purchase, amounts, total
 *   out   Stock out, transfer, write-off: no money, how many against the store
 *   sale  Sell to a student (M19-26): how many against the store, as 'out',
 *         and the sale price (the size's, else the item's - StockService::
 *         saleRate()), each line's amount and the total. The price is sent
 *         to the service only when stockLineRateEditable(); otherwise the
 *         service prices it itself, so a price cannot be typed in through
 *         the browser by someone who may not change it.
 *
 * A kit's line may arrive without a size (addStockLineForItem() with no
 * size): its item_variant_id is null until one is chosen from `sizes`, it
 * shows "Choose the size", and postStockLines() refuses to save until every
 * line has one (stockLineMissingSizes()).
 *
 * ## Public state (what the partial binds to)
 *
 *   $lines        list of lines: key, item_variant_id, item_id, label, name
 *                 (the item without its size), sizes (id => size, empty when
 *                 the item has one size; the line then shows no size box), code,
 *                 unit_id, units (id => label), base_unit, factors (id =>
 *                 factor), qty, rate, due_back_date, notes, returnable,
 *                 in_stock (base unit, "45.000")
 *   $itemSearch   the search box (two letters or more searches name and code)
 *   $quickItem    the "+ New item" form: name, unit_id, rate
 *   $quickAdding  whether that form is open
 *
 * ## Actions the partial calls
 *
 *   pickItem(variantId)   add a line for that size (or another of the same if
 *                         already listed); rate filled from the last purchase
 *   startQuickItem() / saveQuickItem() / cancelQuickItem()
 *   stockLineBaseUnits()  the units "+ New item" offers (id => code)
 *   removeLine(index)
 *
 * ## Read by the partial and the component
 *
 *   stockLineMatches()    what the search found, with stock in the store
 *   stockLineProblems()   index => "Only 45 pcs in stock" (Stock out only)
 *   stockLinesTotal()     the grand total, "1,250.00"-ready string ("1250.00")
 *   stockLineAmount(i)    one line's qty x rate
 *   stockLinePayload()    the lines as StockService takes them
 *   resetStockLines()     empty the editor (after a save)
 *
 * submitStockLines($post) is postStockLines() for a save that returns
 * something other than a stock entry (an order to a shop, M19-09).
 *
 * The browser hears `stock-line-added` (detail: index) to put the cursor in
 * the new line's quantity; Enter then walks qty -> rate -> the search box.
 */
trait EditsStockLines
{
    /** @var list<array<string, mixed>> */
    public array $lines = [];

    public string $itemSearch = '';

    /** @var array{name: string, unit_id: int|string|null, rate: string} */
    public array $quickItem = ['name' => '', 'unit_id' => '', 'rate' => ''];

    public bool $quickAdding = false;

    /** 'in' (Stock in, opening), 'out' (Stock out, transfer) or 'sale' (Sell to a student). */
    abstract protected function stockLineMode(): string;

    /** The store whose stock each line shows. */
    abstract protected function stockLineStoreId(): ?int;

    /** The form array the header fields live in, for error keys. */
    protected function stockFormProperty(): string
    {
        return 'form';
    }

    /**
     * Fields that are public properties of their own, not keys of the form
     * array - a refusal on one lands on `attachment`, not `form.attachment`.
     *
     * @return list<string>
     */
    protected function stockTopLevelFields(): array
    {
        return [];
    }

    /**
     * Whether a returnable item's line asks "Back by" - Stock out to a
     * department or staff, yes; a move between stores overrides this to no.
     */
    protected function stockLineShowsDueBack(): bool
    {
        return $this->stockLineMode() === 'out';
    }

    /** Most matches a search lists. */
    protected function stockLineMatchLimit(): int
    {
        return 12;
    }

    /**
     * Whether the rate box can be typed in. Stock in always; a sale only
     * when the component says so (Sell: inventory.settings) - otherwise the
     * sale price shows read-only and is not sent.
     */
    protected function stockLineRateEditable(): bool
    {
        return $this->stockLineMode() !== 'sale';
    }

    /** Whether "+ New item" is offered under the search box. */
    protected function stockLineAllowsQuickItem(): bool
    {
        return true;
    }

    /** Whether the lines show money: a rate, amounts and the total. */
    public function stockLineShowsMoney(): bool
    {
        return in_array($this->stockLineMode(), ['in', 'sale'], true);
    }

    /** Whether the rate box is shown for typing (the partial asks). */
    public function stockLineRateIsEditable(): bool
    {
        return $this->stockLineRateEditable();
    }

    /** Whether "+ New item" is shown (the partial asks). */
    public function stockLineOffersQuickItem(): bool
    {
        return $this->stockLineAllowsQuickItem();
    }

    /** Whether each line is held against what the store has. */
    private function stockLineChecksStock(): bool
    {
        return in_array($this->stockLineMode(), ['out', 'sale'], true);
    }

    /** The rate a line starts with, or follows a size or unit with, per that unit. */
    private function stockLineRateFor(int $variantId, ?int $unitId, string $factor): string
    {
        if ($this->stockLineMode() === 'in') {
            return (string) (app(StockService::class)->lastPurchaseRate($variantId, $unitId) ?? '');
        }

        if ($this->stockLineMode() === 'sale') {
            $variant = ItemVariant::query()->with('item')->find($variantId);

            return $variant !== null ? (string) (app(StockService::class)->saleRate($variant, $factor) ?? '') : '';
        }

        return '';
    }

    // ------------------------------------------------------------ search

    /**
     * What the search box found: one row per size of each item whose name or
     * code holds what was typed, with how much the store has.
     *
     * @return list<array{id: int, name: string, label: string, code: ?string, in_stock: string, unit: string}>
     */
    public function stockLineMatches(): array
    {
        $term = trim($this->itemSearch);

        if (mb_strlen($term) < 2) {
            return [];
        }

        $variants = ItemVariant::query()
            ->where('item_variants.is_active', true)
            ->whereHas('item', fn ($q) => $q->where('is_active', true)->search($term))
            ->with('item.unit')
            ->join('items', 'items.id', '=', 'item_variants.item_id')
            ->orderBy('items.name')->orderBy('item_variants.sort_order')->orderBy('item_variants.id')
            ->limit($this->stockLineMatchLimit())
            ->get(['item_variants.*']);

        $store = $this->stockLineStoreId();
        $stock = $store !== null ? app(StockService::class)->stockFor($variants->pluck('id')->map(fn ($id) => (int) $id)->all(), $store) : [];

        $selling = $this->stockLineMode() === 'sale';

        return $variants->map(fn (ItemVariant $v) => [
            'id' => (int) $v->id,
            'name' => $v->label(),
            'label' => trim(($v->item->code ? $v->item->code.' · ' : '').__('In stock: :qty :unit', [
                'qty' => $this->trimQty($stock[$v->id] ?? '0'), 'unit' => $v->item->unit->code,
            ]).($selling ? $this->stockLinePriceTag($v) : '')),
            'code' => $v->item->code,
            'in_stock' => (string) ($stock[$v->id] ?? '0.000'),
            'unit' => $v->item->unit->code,
        ])->values()->all();
    }

    public function updatedItemSearch(): void
    {
        $this->quickAdding = false;
    }

    // ------------------------------------------------------------ lines

    public function pickItem(int $variantId): void
    {
        $variant = ItemVariant::query()->where('is_active', true)->with('item.unit')->find($variantId);

        if ($variant === null || ! $variant->item->is_active) {
            $this->toastStockLine(__('That item is no longer on the list.'));

            return;
        }

        $this->lines[] = $this->stockLineFor($variant);

        $this->itemSearch = '';
        $this->dispatch('stock-line-added', index: count($this->lines) - 1);
    }

    /**
     * Put an item on a new line with a quantity already known - a kit's
     * lines (Sell). With a size, as pickItem() does; without one, for an
     * item of several sizes, the line waits for its size to be chosen.
     * Returns false when the item is no longer on the list.
     */
    public function addStockLineForItem(int $itemId, ?int $variantId, string $qty = ''): bool
    {
        if ($variantId !== null) {
            $variant = ItemVariant::query()->where('is_active', true)->where('item_id', $itemId)->with('item.unit')->find($variantId);

            if ($variant === null || ! $variant->item->is_active) {
                return false;
            }

            $this->lines[] = [...$this->stockLineFor($variant), 'qty' => $qty];

            return true;
        }

        $variants = ItemVariant::query()->where('item_id', $itemId)->where('is_active', true)->with('item.unit')
            ->orderBy('sort_order')->orderBy('id')->get();
        $first = $variants->first();

        if ($first === null || ! $first->item->is_active) {
            return false;
        }

        if ($variants->count() === 1) {
            $this->lines[] = [...$this->stockLineFor($first), 'qty' => $qty];

            return true;
        }

        $this->lines[] = [
            ...$this->stockLineFor($first),
            'item_variant_id' => null,
            'label' => (string) $first->item->name,
            'qty' => $qty,
            'rate' => '',
            'in_stock' => '0.000',
        ];

        return true;
    }

    /**
     * Every line still waiting for its size.
     *
     * @return list<int>
     */
    public function stockLineMissingSizes(): array
    {
        return array_keys(array_filter($this->lines, fn (array $l) => empty($l['item_variant_id'])));
    }

    /**
     * A new line for this size: its units, stock in the store and starting rate.
     *
     * @return array<string, mixed>
     */
    private function stockLineFor(ItemVariant $variant): array
    {
        $units = app(InventoryMasterService::class)->unitsFor($variant->item);
        $store = $this->stockLineStoreId();

        return [
            'key' => uniqid('l', false),
            'item_variant_id' => (int) $variant->id,
            'item_id' => (int) $variant->item_id,
            'label' => $variant->label(),
            'name' => (string) $variant->item->name,
            'sizes' => $this->stockLineSizes($variant),
            'code' => $variant->item->code,
            'unit_id' => (int) $variant->item->unit_id,
            'units' => $units->mapWithKeys(fn (Unit $u) => [(int) $u->id => $u->describe()])->all(),
            'factors' => $units->mapWithKeys(fn (Unit $u) => [(int) $u->id => $u->id === $variant->item->unit_id ? '1' : (string) $u->factor])->all(),
            'base_unit' => $variant->item->unit->code,
            'qty' => '',
            'rate' => $this->stockLineRateFor((int) $variant->id, null, '1'),
            'due_back_date' => null,
            'notes' => '',
            'returnable' => (bool) $variant->item->is_returnable,
            'in_stock' => $store !== null ? app(StockService::class)->inStock($variant->id, $store) : '0.000',
        ];
    }

    /** " · ₹350" - what a size sells for, on a search match (sale mode). */
    private function stockLinePriceTag(ItemVariant $variant): string
    {
        $price = app(StockService::class)->saleRate($variant);

        return $price === null ? ' · '.__('No price set') : ' · '.Money::rupees((float) $price);
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->resetValidation();
    }

    /**
     * The other sizes a line may switch to, id => size - empty for an item
     * with one size, where the line shows no size box.
     *
     * @return array<int, string>
     */
    protected function stockLineSizes(ItemVariant $variant): array
    {
        $sizes = ItemVariant::query()->where('item_id', $variant->item_id)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->pluck('size', 'id')
            ->map(fn ($size) => (string) $size)->all();

        return count($sizes) > 1 ? $sizes : [];
    }

    /** A unit changed on a line: the rate follows, per that unit. A size changed: its stock and rate follow. */
    public function updatedLines(mixed $value, string $key): void
    {
        if (preg_match('/^(\d+)\.item_variant_id$/', $key, $m) && isset($this->lines[(int) $m[1]])) {
            $this->switchLineSize((int) $m[1], (int) $value);

            return;
        }

        if (! preg_match('/^(\d+)\.unit_id$/', $key, $m) || ! isset($this->lines[(int) $m[1]])) {
            return;
        }

        $line = &$this->lines[(int) $m[1]];
        if (! array_key_exists((int) $value, $line['units'])) {
            $line['unit_id'] = array_key_first($line['units']);
        }

        if ($this->stockLineMode() === 'in') {
            $line['rate'] = (string) (app(StockService::class)->lastPurchaseRate((int) $line['item_variant_id'], (int) $line['unit_id']) ?? '');
        } elseif ($this->stockLineMode() === 'sale' && ! empty($line['item_variant_id'])) {
            $line['rate'] = $this->stockLineRateFor((int) $line['item_variant_id'], (int) $line['unit_id'], (string) ($line['factors'][(int) $line['unit_id']] ?? '1'));
        }
    }

    /** Another size of the same item on line $index: label, stock and rate follow. */
    private function switchLineSize(int $index, int $variantId): void
    {
        $line = &$this->lines[$index];
        $variant = ItemVariant::query()->where('is_active', true)->with('item')->find($variantId);

        if ($variant === null || $variant->item_id !== (int) $line['item_id']) {
            // Not a size of this item: back to the size the label still names.
            $size = str_contains((string) $line['label'], ' · ') ? (string) str($line['label'])->afterLast(' · ') : '';
            $found = array_search($size, $line['sizes'] ?? [], true);
            // A line still waiting for its size (a kit's) goes on waiting.
            $line['item_variant_id'] = $found === false ? null : (int) $found;

            return;
        }

        $store = $this->stockLineStoreId();
        $line['item_variant_id'] = (int) $variant->id;
        $line['label'] = $variant->label();
        $line['in_stock'] = $store !== null ? app(StockService::class)->inStock($variant->id, $store) : '0.000';

        if ($this->stockLineMode() === 'in') {
            $line['rate'] = (string) (app(StockService::class)->lastPurchaseRate($variant->id, (int) $line['unit_id'] ?: null) ?? '');
        } elseif ($this->stockLineMode() === 'sale') {
            $line['rate'] = $this->stockLineRateFor((int) $variant->id, (int) $line['unit_id'] ?: null, (string) ($line['factors'][(int) $line['unit_id']] ?? '1'));
        }

        $this->resetValidation(["lines.{$index}.item_variant_id", "lines.{$index}.qty", "lines.{$index}.rate"]);
    }

    /** The store changed: every line shows that store's stock. */
    public function refreshStockLines(): void
    {
        $store = $this->stockLineStoreId();
        $ids = array_values(array_filter(array_map(fn ($l) => (int) $l['item_variant_id'], $this->lines)));
        $stock = $store !== null ? app(StockService::class)->stockFor($ids, $store) : [];

        foreach ($this->lines as $i => $line) {
            $this->lines[$i]['in_stock'] = (string) ($stock[(int) $line['item_variant_id']] ?? '0.000');
        }
    }

    public function resetStockLines(): void
    {
        $this->lines = [];
        $this->itemSearch = '';
        $this->cancelQuickItem();
    }

    // ------------------------------------------------------------ "+ New item"

    public function startQuickItem(): void
    {
        $base = Unit::query()->whereNull('base_unit_id')->where('is_active', true)->ordered()->value('id');

        $this->quickItem = ['name' => trim($this->itemSearch), 'unit_id' => $base ?? '', 'rate' => ''];
        $this->quickAdding = true;
        $this->resetValidation(['quickItem.name', 'quickItem.unit_id', 'quickItem.rate']);
    }

    /**
     * The plain units a new item can be counted in, for "+ New item".
     *
     * @return array<int, string> id => code
     */
    public function stockLineBaseUnits(): array
    {
        return Unit::query()->whereNull('base_unit_id')->where('is_active', true)->ordered()->pluck('code', 'id')->all();
    }

    public function cancelQuickItem(): void
    {
        $this->quickAdding = false;
        $this->quickItem = ['name' => '', 'unit_id' => '', 'rate' => ''];
    }

    /**
     * Make the item there and then (§2.3) and put it on a new line. Anybody
     * who may enter stock may do this: a store keeper with a bill in hand
     * should not have to stop and ask for an item to be set up.
     */
    public function saveQuickItem(): void
    {
        if (! $this->stockLineAllowsQuickItem()) {
            return;
        }

        if (! Gate::allows('inventory.entry')) {
            $this->toastStockLine(__('You do not have permission to add items.'));

            return;
        }

        try {
            $item = app(InventoryMasterService::class)->quickAddItem(
                (string) $this->quickItem['name'],
                (int) $this->quickItem['unit_id'],
                $this->quickItem['rate'],
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('quickItem.'.$field, $messages[0]);
            }

            return;
        } catch (DomainRefusal $e) {
            $this->addError('quickItem.'.($e->field ?? 'name'), $e->getMessage());

            return;
        }

        $variant = app(InventoryMasterService::class)->defaultVariant($item);
        $this->cancelQuickItem();

        if ($variant !== null) {
            $this->pickItem($variant->id);
        }
    }

    // ------------------------------------------------------------ figures

    /** One line's qty x rate, to paise. */
    public function stockLineAmount(int $index): string
    {
        $line = $this->lines[$index] ?? null;

        if ($line === null || ! is_numeric($line['qty']) || ! is_numeric($line['rate'])) {
            return '0.00';
        }

        return bcadd(bcmul((string) $line['qty'], (string) $line['rate'], 4), '0.005', 2);
    }

    public function stockLinesTotal(): string
    {
        $total = '0.00';

        foreach (array_keys($this->lines) as $i) {
            $total = bcadd($total, $this->stockLineAmount($i), 2);
        }

        return $total;
    }

    /**
     * Lines asking for more than the store has - Stock out only. The form
     * shows each in red under its quantity and will not save.
     *
     * @return array<int, string> index => message
     */
    public function stockLineProblems(): array
    {
        if (! $this->stockLineChecksStock()) {
            return [];
        }

        $problems = [];
        foreach ($this->lines as $i => $line) {
            // A line with no size yet has no stock to compare with.
            if (! is_numeric($line['qty']) || empty($line['item_variant_id'])) {
                continue;
            }

            $factor = (string) ($line['factors'][(int) $line['unit_id']] ?? '1');
            $want = bcmul((string) $line['qty'], $factor, 3);

            if (bccomp($want, (string) $line['in_stock'], 3) > 0) {
                $problems[$i] = bccomp((string) $line['in_stock'], '0', 3) === 0
                    ? __('None in stock.')
                    : __('Only :qty :unit in stock.', ['qty' => $this->trimQty((string) $line['in_stock']), 'unit' => $line['base_unit']]);
            }
        }

        return $problems;
    }

    /**
     * The lines as StockService takes them.
     *
     * @return list<array<string, mixed>>
     */
    public function stockLinePayload(): array
    {
        return array_map(fn (array $line) => array_filter([
            'item_variant_id' => $line['item_variant_id'],
            'unit_id' => $line['unit_id'],
            'qty' => $line['qty'],
            'rate' => match (true) {
                $this->stockLineMode() === 'in' => $line['rate'] === '' ? '0' : $line['rate'],
                // A typed price only from someone who may set it; else the service prices it.
                $this->stockLineMode() === 'sale' && $this->stockLineRateEditable() && (string) $line['rate'] !== '' => $line['rate'],
                default => null,
            },
            'due_back_date' => $this->stockLineShowsDueBack() ? ($line['due_back_date'] ?: null) : null,
            'notes' => $line['notes'],
        ], fn ($v) => $v !== null), $this->lines);
    }

    /**
     * Run a save with the lines, putting any refusal on the right box.
     *
     * @param  callable(list<array<string, mixed>>): StockEntry  $post
     */
    protected function postStockLines(callable $post): ?StockEntry
    {
        $saved = $this->submitStockLines($post);

        return $saved instanceof StockEntry ? $saved : null;
    }

    /**
     * The same as postStockLines() for a save that is not a stock entry -
     * an order to a shop (M19-09) keeps its lines in this editor too.
     * Returns whatever $post returned, or null when the lines were refused
     * (the errors are then on their boxes, as postStockLines() puts them).
     *
     * @template TSaved
     *
     * @param  callable(list<array<string, mixed>>): TSaved  $post
     * @return TSaved|null
     */
    protected function submitStockLines(callable $post): mixed
    {
        $this->resetValidation();

        if ($this->stockLineMissingSizes() !== []) {
            foreach ($this->stockLineMissingSizes() as $i) {
                $this->addError("lines.{$i}.item_variant_id", __('Choose the size.'));
            }

            return null;
        }

        if ($this->stockLineProblems() !== []) {
            foreach ($this->stockLineProblems() as $i => $message) {
                $this->addError("lines.{$i}.qty", $message);
            }

            return null;
        }

        try {
            return $post($this->stockLinePayload());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($this->stockErrorKey($field), $messages[0]);
            }
        } catch (DomainRefusal $e) {
            $field = $e->field !== null ? $this->stockErrorKey($e->field) : null;

            if ($field !== null) {
                $this->addError($field, $e->getMessage());
            } else {
                $this->toastStockLine($e->getMessage());
            }
        }

        return null;
    }

    private function stockErrorKey(string $field): string
    {
        if (str_starts_with($field, 'lines') || in_array($field, $this->stockTopLevelFields(), true)) {
            return $field;
        }

        return $this->stockFormProperty().'.'.$field;
    }

    private function toastStockLine(string $message): void
    {
        $this->dispatch('toast', message: $message, variant: 'error');
    }

    private function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}
