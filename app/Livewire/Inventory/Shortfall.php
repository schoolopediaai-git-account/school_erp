<?php

namespace App\Livewire\Inventory;

use App\Services\Inventory\HandoverDueService;
use App\Services\Inventory\InventoryMasterService;
use App\Support\Imports\Sheet;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What to order (Kitna mangwana hai, inventory-module.md §5.9; M19-36).
 *
 * What is still to be handed over against paid kits, size by size, against
 * what the store (or every store) holds - HandoverDueService::duesShortfall.
 * A size not noted for a child is its item's "Size not noted" row, counted
 * against the stock left over once the noted sizes are covered.
 *
 * Only the rows that need ordering by default; "Show every size" for all.
 * The line on top says it in plain words. No money: it is a list of pieces,
 * for anyone who may see stock.
 */
class Shortfall extends Component
{
    /** Store id, '' for every store - a string, as a select sends it. */
    #[Url]
    public string $store = '';

    /** Every row, not only those with something to order. */
    #[Url]
    public bool $all = false;

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        $masters->ensureStarter();
    }

    public function export(HandoverDueService $dues): StreamedResponse
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        $rows = array_map(fn (array $r) => [
            $r['item'],
            $r['item_variant_id'] === null ? __('Size not noted') : (string) $r['size'],
            (float) $r['pending'],
            (float) $r['in_stock'],
            (float) $r['to_order'],
            $r['unit'],
        ], $this->rows($dues));

        return Sheet::download(
            'what-to-order-'.now()->format('Y-m-d').'.xlsx',
            __('What to order'),
            [__('Item'), __('Size'), __('Still to give'), __('In stock'), __('To order'), __('Unit')],
            $rows,
            letterhead: true,
        );
    }

    #[Layout('components.layouts.app')]
    public function render(HandoverDueService $dues, InventoryMasterService $masters)
    {
        $every = $dues->duesShortfall($this->storeId());
        $short = array_values(array_filter($every, fn (array $r) => bccomp($r['to_order'], '0', 3) > 0));

        return view('livewire.inventory.shortfall', [
            'rows' => $this->all ? $every : $short,
            'counts' => ['all' => count($every), 'short' => count($short)],
            'summary' => [
                'students' => (int) $dues->openDues()->reorder()->setEagerLoads([])->distinct()->count('student_id'),
                'to_order' => array_reduce($short, fn (string $sum, array $r) => bcadd($sum, $r['to_order'], 3), '0.000'),
                'units' => array_values(array_unique(array_map(fn (array $r) => $r['unit'], $short))),
                'sizes' => count($short),
            ],
            'stores' => $masters->storeOptions(),
        ]);
    }

    /** @return list<array{item_id: int, item: string, unit: string, item_variant_id: int|null, size: string|null, pending: string, in_stock: string, to_order: string}> */
    private function rows(HandoverDueService $dues): array
    {
        $every = $dues->duesShortfall($this->storeId());

        return $this->all ? $every : array_values(array_filter($every, fn (array $r) => bccomp($r['to_order'], '0', 3) > 0));
    }

    private function storeId(): ?int
    {
        return ctype_digit($this->store) ? (int) $this->store : null;
    }
}
