<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Resources\Inventory\StockLineResource;
use App\Http\Resources\Inventory\StockRowResource;
use App\Models\Inventory\ItemVariant;
use App\Models\User;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockListService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The store's stock on the app (M19-14, inventory-module.md §6, §7): what
 * each store holds of each item size, what is running low, and one line's
 * latest movements. Read only - every stock entry is made at the desk.
 *
 * Every figure is StockListService's, the service the Stock screen reads,
 * so phone and screen agree. This class only reads the query.
 *
 * **Money only with `inventory.reports`** (§3): a store keeper's token never
 * sees what stock is worth - not on a row, not in the summary
 * (StockRowResource, summary() below).
 */
class StockController extends Controller
{
    public function __construct(private readonly StockListService $stock) {}

    /** GET /inventory/stock?store&category&low&q - every row, low stock first, paged. */
    public function index(Request $request, InventoryMasterService $masters): AnonymousResourceCollection
    {
        $filters = $this->filters($request);

        return StockRowResource::collection($this->page($request, $filters))->additional([
            'summary' => $this->summary($request, $filters['store']),
            // What the app's two filter dropdowns offer - the screen's own lists.
            'stores' => $this->options($masters->storeOptions()),
            'categories' => $this->options($masters->categoryOptions()),
        ]);
    }

    /** GET /inventory/stock/low?store&category&q - only the rows at or below "Remind me below". */
    public function low(Request $request): AnonymousResourceCollection
    {
        $filters = ['low' => true] + $this->filters($request);

        return StockRowResource::collection($this->page($request, $filters));
    }

    /** GET /inventory/stock/items/{variant}/movements?store - one size in one store, latest movements first. */
    public function movements(Request $request, ItemVariant $variant): JsonResource
    {
        $request->validate(['store' => ['required', 'integer', 'min:1']]);

        $line = $this->stock->line($variant->id, $request->integer('store'));

        // A size this store has never held has no movements to show.
        abort_if($line === null || $line['row']['store_id'] === null, 404);

        return new StockLineResource($line);
    }

    /**
     * @param  array{store: int|null, category: int|null, low: bool, search: string}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function page(Request $request, array $filters): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, array<string, mixed>> $page */
        $page = $this->stock->page($filters, min(max($request->integer('per_page', 50), 1), 100));

        return $page->withQueryString();
    }

    /** @return array{store: int|null, category: int|null, low: bool, search: string} */
    private function filters(Request $request): array
    {
        $request->validate([
            'store' => ['nullable', 'integer', 'min:1'],
            'category' => ['nullable', 'integer', 'min:1'],
            'low' => ['nullable', 'in:0,1,true,false'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return [
            'store' => $request->filled('store') ? $request->integer('store') : null,
            'category' => $request->filled('category') ? $request->integer('category') : null,
            'low' => $request->boolean('low'),
            'search' => $request->string('q')->trim()->value(),
        ];
    }

    /** @return array{items: int, low: int, out_of_stock: int, value?: string} the Stock screen's tiles */
    private function summary(Request $request, ?int $storeId): array
    {
        $tiles = $this->stock->tiles($storeId);
        $summary = ['items' => $tiles['items'], 'low' => $tiles['low'], 'out_of_stock' => $tiles['zero']];

        /** @var User $user */
        $user = $request->user();

        if ($user->tokenCan('inventory.reports')) {
            $summary['value'] = $tiles['value'];
        }

        return $summary;
    }

    /**
     * @param  array<int, string>  $options
     * @return list<array{id: int, name: string}>
     */
    private function options(array $options): array
    {
        return array_map(fn (int $id, string $name) => ['id' => $id, 'name' => $name], array_keys($options), array_values($options));
    }
}
