<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use App\Services\Inventory\StoreCompanies;
use App\Support\Context\AccountsContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Stock out (Maal diya, inventory-module.md §5.2, §5.7; M19-23).
 *
 * One drawer, two kinds of entry chosen at the top:
 *
 *   give  to a department or a member of staff - StockService::issue()
 *   move  from one store to another            - StockService::transfer()
 *
 * The lines are the shared editor (EditsStockLines, mode 'out': how many
 * against what the store holds, no money). After a save the page keeps the
 * number and a "Print slip" link for the receiver to sign (StockSlipController),
 * and lists what went out today.
 */
class StockOut extends Component
{
    use EditsStockLines, InteractsWithToasts;

    public const GIVE = 'give';

    public const MOVE = 'move';

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $showForm = false;

    /** The "Member of staff" search box. */
    public string $staffSearch = '';

    /** The entry just saved, for its "Print slip" link. */
    public ?int $savedId = null;

    public string $savedNumber = '';

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        $this->resetForm();
    }

    protected function stockLineMode(): string
    {
        return 'out';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    /** A move between stores never comes back, so it has no "Back by" date. */
    protected function stockLineShowsDueBack(): bool
    {
        return $this->form['kind'] !== self::MOVE;
    }

    public function start(string $kind = self::GIVE): void
    {
        $this->resetForm();
        $this->choose($kind);
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->showForm = false;
    }

    /** Give or Move. The lines stay: switching never loses what was typed. */
    public function choose(string $kind): void
    {
        $kind = $kind === self::MOVE ? self::MOVE : self::GIVE;

        if ($kind === self::MOVE && count(app(InventoryMasterService::class)->storeOptions()) < 2) {
            $this->toastError(__('There is only one store. Add another on Store setup to move stock between them.'));
            $kind = self::GIVE;
        }

        $this->form['kind'] = $kind;
        $this->resetValidation();
    }

    /** Department or Member of staff - only one of the two is sent. */
    public function updatedFormTo(): void
    {
        $this->form['to'] = $this->form['to'] === 'staff' ? 'staff' : 'department';
        $this->form['department_code'] = '';
        $this->form['staff_id'] = '';
        $this->staffSearch = '';
        $this->resetValidation(['form.department_code', 'form.staff_id']);
    }

    public function updatedFormStoreId(): void
    {
        if (($this->form['to_store_id'] ?? '') !== '' && (string) $this->form['to_store_id'] === (string) $this->form['store_id']) {
            $this->form['to_store_id'] = '';
        }

        $this->refreshStockLines();
    }

    public function pickStaff(int $id): void
    {
        if (! array_key_exists($id, app(InventoryMasterService::class)->staffOptions())) {
            $this->toastError(__('Choose the member of staff from the list.'));

            return;
        }

        $this->form['staff_id'] = (string) $id;
        $this->staffSearch = '';
        $this->resetValidation('form.staff_id');
    }

    public function clearStaff(): void
    {
        $this->form['staff_id'] = '';
        $this->staffSearch = '';
    }

    /**
     * Serving staff whose name holds what was typed (two letters or more).
     *
     * @return array<int, string> id => name
     */
    public function staffMatches(): array
    {
        $term = mb_strtolower(trim($this->staffSearch));

        if (mb_strlen($term) < 2) {
            return [];
        }

        return array_slice(array_filter(
            app(InventoryMasterService::class)->staffOptions(),
            fn (string $name) => str_contains(mb_strtolower($name), $term),
        ), 0, 10, true);
    }

    public function save(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $moving = $this->form['kind'] === self::MOVE;
        $toStaff = $this->form['to'] === 'staff';

        $entry = $this->postStockLines(fn (array $lines) => $moving
            ? $stock->transfer([
                'entry_date' => $this->form['entry_date'],
                'store_id' => $this->form['store_id'] !== '' ? (int) $this->form['store_id'] : null,
                'to_store_id' => $this->form['to_store_id'] !== '' ? (int) $this->form['to_store_id'] : null,
                'notes' => $this->form['notes'],
                // A move is not a loan: no "back by" on its lines.
                'lines' => array_map(fn (array $l) => array_diff_key($l, ['due_back_date' => true]), $lines),
            ], auth()->user())
            : $stock->issue([
                'entry_date' => $this->form['entry_date'],
                'store_id' => $this->form['store_id'],
                'department_code' => ! $toStaff && $this->form['department_code'] !== '' ? $this->form['department_code'] : null,
                'staff_id' => $toStaff && $this->form['staff_id'] !== '' ? (int) $this->form['staff_id'] : null,
                // Multi-company (StoreCompanies): whose accounts the use is booked in.
                'account_company_id' => ($this->form['account_company_id'] ?? '') !== '' ? (int) $this->form['account_company_id'] : null,
                'notes' => $this->form['notes'],
                'lines' => $lines,
            ], auth()->user()));

        if ($entry === null) {
            return;
        }

        $this->toast($moving
            ? __(':number saved. Stock moved.', ['number' => $entry->number])
            : __(':number saved. Stock is down.', ['number' => $entry->number]));

        $this->savedId = (int) $entry->id;
        $this->savedNumber = $entry->number;
        $this->resetForm();
    }

    public function dismissSaved(): void
    {
        $this->savedId = null;
        $this->savedNumber = '';
    }

    private function resetForm(): void
    {
        $masters = app(InventoryMasterService::class);

        $this->form = [
            'kind' => self::GIVE,
            'to' => 'department',
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) ($masters->ensureStarter()->default_store_id ?? array_key_first($masters->storeOptions()) ?? ''),
            'to_store_id' => '',
            'department_code' => '',
            'staff_id' => '',
            'account_company_id' => app(StoreCompanies::class)->multi() ? (string) app(AccountsContext::class)->defaultCompanyId() : '',
            'notes' => '',
        ];
        $this->staffSearch = '';
        $this->showForm = false;
        $this->resetStockLines();
        $this->resetValidation();
    }

    /**
     * What went out today, for the page body.
     *
     * @return list<array{id: int, number: string, kind: string, to: string, from: string, items: string, count: int, by: string, reversed: bool}>
     */
    private function todayRows(StockService $stock, LookupCatalogue $lookups): array
    {
        return $stock->entriesOn(Carbon::today()->toDateString(), [StockEntry::ISSUE, StockEntry::TRANSFER])
            ->map(function (StockEntry $e) use ($lookups) {
                $items = $e->lines->map(fn (StockEntryLine $l) => $l->variant->label().' × '.self::trim((string) $l->qty).' '.$l->unit->code);

                return [
                    'id' => (int) $e->id,
                    'number' => $e->number,
                    'kind' => $e->type === StockEntry::TRANSFER ? __('Moved') : __('Given'),
                    'to' => $e->type === StockEntry::TRANSFER
                        ? (string) ($e->toStore?->name ?? '')
                        : (string) ($e->staff?->fullName() ?? $lookups->label($e->department_id) ?? ''),
                    'from' => (string) ($e->store?->name ?? ''),
                    'items' => $items->take(3)->implode(', ').($items->count() > 3 ? ' '.__('+:n more', ['n' => $items->count() - 3]) : ''),
                    'count' => $items->count(),
                    'by' => (string) ($e->creator?->name ?? ''),
                    'reversed' => $e->isReversed(),
                ];
            })->values()->all();
    }

    private static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    #[Layout('components.layouts.app')]
    public function render(InventoryMasterService $masters, LookupCatalogue $lookups, StockService $stock)
    {
        $stores = $masters->storeOptions();
        $staff = $this->showForm && $this->form['to'] === 'staff' && $this->form['staff_id'] !== '' ? $masters->staffOptions() : [];

        return view('livewire.inventory.stock-out', [
            'stores' => $stores,
            'toStores' => array_diff_key($stores, [(int) ($this->form['store_id'] ?: 0) => true]),
            'departments' => $this->showForm ? $lookups->options('department') : [],
            'staffName' => $staff[(int) $this->form['staff_id']] ?? null,
            'staffMatches' => $this->showForm && $this->form['to'] === 'staff' ? $this->staffMatches() : [],
            'today' => $this->todayRows($stock, $lookups),
            'companies' => $this->showForm && app(StoreCompanies::class)->multi() ? app(StoreCompanies::class)->options() : [],
        ]);
    }
}
