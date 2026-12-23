<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\PicksRowsPerPage;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockListService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stock - what each store holds now, and what is running low
 * (inventory-module.md §6, §7; M19-04). The Inventory landing page.
 *
 * Thin (ADR-002): the rows, the tiles, a line's movements and the Excel
 * export are StockListService's. Filters live in the URL so the back button
 * and a bookmark ("low stock in the Lab room") both work.
 *
 * The value of stock shows only with `inventory.reports` (§3): a store
 * keeper sees quantities, never rupees - on the tiles, the table, the drawer
 * and the export alike.
 */
class StockList extends Component
{
    use PicksRowsPerPage, WithPagination;

    #[Url]
    public string $search = '';

    /** Store id, '' for every store - a string, as a select sends it. */
    #[Url]
    public string $store = '';

    #[Url]
    public string $category = '';

    #[Url]
    public bool $low = false;

    /** Only the rows with nothing in - the "Out of stock" tile (owner, 2026-12-13). */
    #[Url]
    public bool $zero = false;

    /** Only the rows holding something - the "Stock value" tile (owner, 2026-12-13). */
    #[Url]
    public bool $instock = false;

    /** The line open in the drawer: its item size and store (null: never stocked). */
    public ?int $openVariant = null;

    public ?int $openStore = null;

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        $masters->ensureStarter();
    }

    public function updated(string $property): void
    {
        // Low, out of stock and in stock are tiles; one picked at a time.
        if ($property === 'low' && $this->low) {
            $this->zero = false;
            $this->instock = false;
        }

        if ($property === 'zero' && $this->zero) {
            $this->low = false;
            $this->instock = false;
        }

        if (in_array($property, ['search', 'store', 'category', 'low', 'zero', 'instock'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'store', 'category', 'low', 'zero', 'instock']);
        $this->resetPage();
    }

    /** The "Running low" tile: only those rows; a second click shows all again. */
    public function showLow(): void
    {
        $this->low = ! $this->low;
        $this->zero = false;
        $this->instock = false;
        $this->afterTile($this->low);
    }

    /** The "Out of stock" tile: only the rows with nothing in; a second click shows all again. */
    public function showZero(): void
    {
        $this->zero = ! $this->zero;
        $this->low = false;
        $this->instock = false;
        $this->afterTile($this->zero);
    }

    /** The "Stock value" tile: only the rows holding something; a second click shows all again. */
    public function showInStock(): void
    {
        $this->instock = ! $this->instock;
        $this->low = false;
        $this->zero = false;
        $this->afterTile($this->instock);
    }

    /** The "Items" tile: every line, no tile filter. */
    public function showAll(): void
    {
        $this->clearCard();
        $this->afterTile(true);
    }

    /** The "Showing: …" label over the list - the picked tile's name, or null. */
    public function cardLabel(): ?string
    {
        return match (true) {
            $this->zero => __('Out of stock'),
            $this->low => __('Running low'),
            $this->instock => __('In stock'),
            default => null,
        };
    }

    /** "Show all" on that label. */
    public function clearCard(): void
    {
        $this->low = false;
        $this->zero = false;
        $this->instock = false;
        $this->resetPage();
    }

    private function afterTile(bool $picked): void
    {
        $this->resetPage();

        if ($picked) {
            $this->js("document.getElementById('card-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        }
    }

    public function open(int $variantId, ?int $storeId = null): void
    {
        $this->openVariant = $variantId;
        $this->openStore = $storeId;
    }

    public function close(): void
    {
        $this->openVariant = null;
        $this->openStore = null;
    }

    public function export(StockListService $stock): StreamedResponse
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        $label = $this->cardLabel();
        $suffix = $this->zero ? '-out-of-stock' : ($this->low ? '-running-low' : ($this->instock ? '-in-stock' : ''));

        return $stock->export(
            $this->filters(),
            Gate::allows('inventory.reports'),
            'stock-'.now()->format('Y-m-d').$suffix.'.xlsx',
            $label !== null ? __('Stock').' — '.$label : null,
        );
    }

    #[Layout('components.layouts.app')]
    public function render(StockListService $stock, InventoryMasterService $masters)
    {
        $hasItems = $stock->hasItems();

        return view('livewire.inventory.stock-list', [
            'hasItems' => $hasItems,
            'rows' => $hasItems ? $stock->page($this->filters(), $this->rowsPerPage()) : null,
            'tiles' => $hasItems ? $stock->tiles($this->filters()['store']) : null,
            // What needs doing (M19-29); each tile only for whoever may open its page.
            'alerts' => $hasItems ? $stock->alerts() : null,
            'canApprove' => Gate::allows('inventory.approve'),
            'canEnter' => Gate::allows('inventory.entry'),
            'line' => $this->openVariant !== null ? $stock->line($this->openVariant, $this->openStore) : null,
            'stores' => $masters->storeOptions(),
            'categories' => $masters->categoryOptions(),
            'canSeeValue' => Gate::allows('inventory.reports'),
            'hasFilters' => $this->search !== '' || $this->store !== '' || $this->category !== '' || $this->low || $this->zero || $this->instock,
        ]);
    }

    /** @return array{store: int|null, category: int|null, low: bool, zero: bool, instock: bool, search: string} */
    private function filters(): array
    {
        $id = fn (string $v): ?int => ctype_digit($v) ? (int) $v : null;

        return ['store' => $id($this->store), 'category' => $id($this->category), 'low' => $this->low, 'zero' => $this->zero, 'instock' => $this->instock, 'search' => $this->search];
    }
}
