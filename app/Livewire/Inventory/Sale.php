<?php

namespace App\Livewire\Inventory;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\ItemKit;
use App\Models\Inventory\StockEntry;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\SaleCounterService;
use App\Services\Inventory\StockService;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Sell to a student (Becha, inventory-module.md §5.3; M19-26) - a busy
 * counter, so the fewest steps there can be:
 *
 *   1. the student: Class, then Section (two dropdowns), then the name - or
 *      the name / admission number typed straight in
 *   2. a set ("Class 5 uniform set") adds all its lines at once; each line
 *      of an item with sizes then needs its size, marked in red until it
 *      has one. Items can also be added one by one (the shared line editor,
 *      mode 'sale': how many against the store, the sale price, the total)
 *   3. paid now (a payment mode, an optional reference) or added to the
 *      student's fees - only when inventory settings allow it
 *   4. Save: the number in a toast, and for "paid now" a receipt to print
 *
 * The price is the item's sale price, read-only - only someone who may
 * change inventory settings (inventory.settings) may type over it at the
 * counter. When settings say the school does not sell to students, the
 * page says so instead of offering the form.
 *
 * Thin (ADR-002): the sale is StockService::sell(), the sets are
 * InventoryKitService's, the student list and today's sales
 * SaleCounterService's.
 */
class Sale extends Component
{
    use EditsStockLines, InteractsWithToasts;

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $showForm = false;

    /** Finding the student: a class, then a section, or a name typed. */
    public string $classId = '';

    public string $sectionId = '';

    public string $studentSearch = '';

    /** The sale just saved, for its toast-after panel and receipt. */
    public ?int $savedId = null;

    public string $savedNumber = '';

    public bool $savedPaidNow = false;

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        $this->resetForm();
    }

    // ------------------------------------------------------------ line editor hooks

    protected function stockLineMode(): string
    {
        return 'sale';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    /** The price is the item's; only whoever may change settings may type over it here. */
    protected function stockLineRateEditable(): bool
    {
        return Gate::allows('inventory.settings');
    }

    /** Nothing is sold that is not set up: no "+ New item" at the counter. */
    protected function stockLineAllowsQuickItem(): bool
    {
        return false;
    }

    // ------------------------------------------------------------ the drawer

    public function start(): void
    {
        if (! InventorySetting::current()->sells_to_students) {
            $this->toastError(__('Selling to students is switched off in store settings.'));

            return;
        }

        $this->resetForm();
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->showForm = false;
    }

    public function dismissSaved(): void
    {
        $this->savedId = null;
        $this->savedNumber = '';
        $this->savedPaidNow = false;
    }

    // ------------------------------------------------------------ the student

    public function updatedClassId(): void
    {
        if ($this->classId !== '' && ! array_key_exists((int) $this->classId, app(SaleCounterService::class)->classOptions())) {
            $this->classId = '';
        }

        $this->sectionId = '';
    }

    public function updatedSectionId(): void
    {
        if ($this->sectionId !== '' && ! array_key_exists((int) $this->sectionId, app(SaleCounterService::class)->sectionOptions($this->classId !== '' ? (int) $this->classId : null))) {
            $this->sectionId = '';
        }
    }

    public function pickStudent(int $id): void
    {
        if (app(SaleCounterService::class)->card($id) === null) {
            $this->toastError(__('Choose a student enrolled this session.'));

            return;
        }

        $this->form['student_id'] = (string) $id;
        $this->studentSearch = '';
        $this->resetValidation('form.student_id');
    }

    /** Back to the list - the class and section chosen stay, so the next child is one tap away. */
    public function changeStudent(): void
    {
        $this->form['student_id'] = '';
        $this->studentSearch = '';
    }

    // ------------------------------------------------------------ sets

    /** Put every line of a set on the sale; lines of items with sizes then wait for theirs. */
    public function addKit(int $kitId, InventoryKitService $kits): void
    {
        $kit = $kits->kits()->firstWhere('id', $kitId);

        if (! $kit instanceof ItemKit) {
            $this->toastError(__('That set is no longer on the list.'));

            return;
        }

        $result = $kits->kitLines($kit);
        $added = 0;
        foreach ($result['lines'] as $line) {
            if ($this->addStockLineForItem($line['item_id'], $line['default_variant_id'], self::trimQty($line['qty']))) {
                $added++;
            }
        }

        if ($result['skipped'] !== []) {
            $this->toastError(__('Left out, no longer on the item list: :items.', ['items' => implode(', ', $result['skipped'])]));
        }

        if ($added === 0) {
            if ($result['skipped'] === []) {
                $this->toastError(__('“:name” has no items.', ['name' => $kit->name]));
            }

            return;
        }

        $this->resetValidation('lines');
        $missing = $this->stockLineMissingSizes();
        $this->toast($missing === []
            ? __('“:name” added.', ['name' => $kit->name])
            : trans_choice('{1}“:name” added. Choose the size on the line marked red.|[2,*]“:name” added. Choose the sizes on the :count lines marked red.', count($missing), ['name' => $kit->name, 'count' => count($missing)]));
    }

    // ------------------------------------------------------------ the rest of the form

    public function updatedFormStoreId(): void
    {
        $this->refreshStockLines();
    }

    public function updatedFormPayment(): void
    {
        $this->form['payment'] = $this->form['payment'] === StockEntry::PAY_FEE_DUES && InventorySetting::current()->allow_sale_to_fee_dues
            ? StockEntry::PAY_FEE_DUES
            : StockEntry::PAY_NOW;
        $this->resetValidation(['form.payment', 'form.payment_mode_code']);
    }

    public function save(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $paidNow = $this->form['payment'] !== StockEntry::PAY_FEE_DUES;

        $entry = $this->postStockLines(fn (array $lines) => $stock->sell([
            'entry_date' => $this->form['entry_date'],
            'store_id' => $this->form['store_id'] !== '' ? (int) $this->form['store_id'] : null,
            'student_id' => $this->form['student_id'] !== '' ? (int) $this->form['student_id'] : null,
            'payment' => $paidNow ? StockEntry::PAY_NOW : StockEntry::PAY_FEE_DUES,
            'payment_mode_code' => $paidNow && $this->form['payment_mode_code'] !== '' ? $this->form['payment_mode_code'] : null,
            'payment_ref' => $paidNow ? $this->form['payment_ref'] : null,
            'notes' => $this->form['notes'],
            'lines' => $lines,
        ], auth()->user()));

        if ($entry === null) {
            return;
        }

        $total = Money::rupees((float) $entry->total_amount);
        $this->toast($paidNow
            ? __(':number saved — :total received.', ['number' => $entry->number, 'total' => $total])
            : __(':number saved — :total added to the fees.', ['number' => $entry->number, 'total' => $total]));

        $this->savedId = (int) $entry->id;
        $this->savedNumber = $entry->number;
        $this->savedPaidNow = $paidNow;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $masters = app(InventoryMasterService::class);
        $modes = app(LookupCatalogue::class)->options('payment_mode');

        $this->form = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) ($masters->ensureStarter()->default_store_id ?? array_key_first($masters->storeOptions()) ?? ''),
            'student_id' => '',
            'payment' => StockEntry::PAY_NOW,
            'payment_mode_code' => array_key_exists('CASH', $modes) ? 'CASH' : (string) (array_key_first($modes) ?? ''),
            'payment_ref' => '',
            'notes' => '',
        ];
        $this->studentSearch = '';
        $this->showForm = false;
        $this->resetStockLines();
        $this->resetValidation();
    }

    private static function trimQty(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    #[Layout('components.layouts.app')]
    public function render(InventoryMasterService $masters, SaleCounterService $counter, InventoryKitService $kits, LookupCatalogue $lookups)
    {
        $settings = InventorySetting::current();
        $classId = $this->classId !== '' ? (int) $this->classId : null;
        $card = $this->showForm && ($this->form['student_id'] ?? '') !== '' ? $counter->card((int) $this->form['student_id']) : null;

        // The sets for the student's class first, then those for every class.
        $classKits = collect();
        $generalKits = collect();
        if ($card !== null) {
            $offered = $kits->kits($card['class_id']);
            $classKits = $offered->where('class_id', $card['class_id'])->values();
            $generalKits = $offered->whereNull('class_id')->values();
        }

        return view('livewire.inventory.sale', [
            'settings' => $settings,
            'stores' => $masters->storeOptions(),
            'classes' => $this->showForm && $card === null ? $counter->classOptions() : [],
            'sections' => $this->showForm && $card === null ? $counter->sectionOptions($classId) : [],
            'matches' => $this->showForm && $card === null
                ? $counter->students($classId, $this->sectionId !== '' ? (int) $this->sectionId : null, $this->studentSearch)
                : [],
            'card' => $card,
            'classKits' => $classKits,
            'generalKits' => $generalKits,
            'modes' => $this->showForm ? $lookups->options('payment_mode') : [],
            'today' => $counter->todaysSales(),
            'canReceipt' => Route::has('inventory.slip'),
        ]);
    }
}
