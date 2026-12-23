<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Inventory\StockBillController;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockEntry;
use App\Models\User;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StockEntryBrowser;
use App\Services\Inventory\StockService;
use App\Services\Inventory\StoreCompanies;
use App\Support\Context\AccountsContext;
use App\Support\Fees\Money;
use App\Support\Files\Attachment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Stock in (Maal aaya, inventory-module.md §5.1, M19-22).
 *
 * One big button opens a drawer: vendor (or none - bought for cash), bill
 * number, date (today), store (hidden when the school has one), the bill's
 * photo or PDF, notes, and the lines from the shared editor
 * (EditsStockLines). Save posts through StockService::receive() and keeps
 * the drawer open, emptied for the next bill - date and store stay, since a
 * pile of bills is usually one day and one store. Under the button, the
 * bills entered today, so the store keeper sees what just went in.
 *
 * "Got the goods" on an order to a shop (M19-09) opens this page with
 * ?order=ID: the drawer opens with the order's shop and store and a line for
 * everything still to come, at the order's rate. Save then goes through
 * PurchaseOrderService::receive(), which ties the entry to the order and
 * ticks off what came.
 */
class StockIn extends Component
{
    use EditsStockLines, InteractsWithToasts, WithFileUploads;

    /** A bill photo or PDF up to this size. */
    public const MAX_BILL_KB = 10240;

    /** @var array<string, mixed> */
    public array $form = [];

    /** The bill's photo or PDF. */
    public ?TemporaryUploadedFile $attachment = null;

    public bool $showForm = false;

    /**
     * The entry just saved from this drawer - the "saved" strip at its top.
     *
     * @var array{number: string, total: string, lines: int}|null
     */
    public ?array $justSaved = null;

    /** The order to a shop this Stock in is against (M19-09), or null. */
    public ?int $orderId = null;

    public function mount(InventoryMasterService $masters, PurchaseOrderService $orders): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        $this->resetForm();

        $order = (string) request()->query('order', '');
        if (ctype_digit($order)) {
            $this->startFromOrder($orders, (int) $order);
        }
    }

    /**
     * Open the drawer for the goods of an order to a shop: its shop and
     * store, and a line for each size still to come, at the order's rate.
     */
    private function startFromOrder(PurchaseOrderService $orders, int $id): void
    {
        $order = PurchaseOrder::query()->find($id);

        if ($order === null || ! $order->isReceivable()) {
            $this->toastError($order === null ? __('That order is not there.') : __(':number is :status - goods cannot come in against it.', ['number' => $order->number, 'status' => mb_strtolower($order->statusLabel())]));

            return;
        }

        $stores = app(InventoryMasterService::class)->storeOptions();
        $this->resetForm([
            'vendor_ledger_id' => (string) $order->vendor_ledger_id,
            'account_company_id' => (string) ($order->account_company_id ?? app(AccountsContext::class)->defaultCompanyId()),
            ...(isset($stores[$order->store_id]) ? ['store_id' => (string) $order->store_id] : []),
        ]);

        foreach ($orders->outstanding($order) as ['line' => $line, 'due' => $due]) {
            $qty = str_contains($due, '.') ? rtrim(rtrim($due, '0'), '.') : $due;
            if ($this->addStockLineForItem((int) $line->variant->item_id, (int) $line->item_variant_id, $qty)) {
                $i = array_key_last($this->lines);
                if (array_key_exists((int) $line->unit_id, $this->lines[$i]['units'])) {
                    $this->lines[$i]['unit_id'] = (int) $line->unit_id;
                }
                $this->lines[$i]['rate'] = (string) $line->rate;
            }
        }

        $this->orderId = $order->id;
        $this->justSaved = null;
        $this->showForm = true;
    }

    protected function stockLineMode(): string
    {
        return 'in';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    /** @return list<string> */
    protected function stockTopLevelFields(): array
    {
        return ['attachment'];
    }

    public function start(): void
    {
        $this->orderId = null;
        $this->resetForm();
        $this->justSaved = null;
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->orderId = null;
        $this->showForm = false;
        $this->justSaved = null;
        $this->attachment = null;
    }

    public function updatedFormStoreId(): void
    {
        $this->refreshStockLines();
    }

    /** Another school's accounts: its own vendors, so the shop is picked again. */
    public function updatedFormAccountCompanyId(): void
    {
        $this->form['vendor_ledger_id'] = '';
    }

    /** Checked as soon as it is picked, not only on Save. */
    public function updatedAttachment(): void
    {
        $this->validateOnly('attachment', $this->fileRules(), $this->fileMessages());
    }

    public function removeAttachment(): void
    {
        $this->attachment = null;
        $this->resetValidation('attachment');
    }

    public function save(StockService $stock, PurchaseOrderService $orders): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        if ($this->attachment !== null) {
            $this->validate($this->fileRules(), $this->fileMessages());
        }

        // Against an order to a shop (M19-09): the order's service posts it.
        $order = $this->orderId !== null ? PurchaseOrder::query()->find($this->orderId) : null;
        $data = fn (array $lines) => [
            ...$this->form,
            'vendor_ledger_id' => ($this->form['vendor_ledger_id'] ?? '') !== '' ? (int) $this->form['vendor_ledger_id'] : null,
            'attachment' => $this->attachment,
            'lines' => $lines,
        ];

        $entry = $this->postStockLines(fn (array $lines) => $order !== null
            ? $orders->receive($order, $data($lines), $this->user())
            : $stock->receive($data($lines), $this->user()));

        if ($entry === null) {
            return;
        }

        $this->justSaved = [
            'number' => $entry->number,
            'total' => Money::rupees((float) $entry->total_amount),
            'lines' => count($this->lines),
        ];
        $this->toast(__(':number saved. Stock is up.', ['number' => $entry->number]));

        // Ready for the next bill: same date, same store, everything else empty.
        $this->orderId = null;
        $this->resetForm(keep: ['entry_date' => $this->form['entry_date'], 'store_id' => $this->form['store_id'], 'account_company_id' => $this->form['account_company_id'] ?? '']);
        $this->showForm = true;
        $this->dispatch('stock-in-saved');
    }

    /** @return array<string, list<mixed>> */
    private function fileRules(): array
    {
        return ['attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:'.self::MAX_BILL_KB]];
    }

    /** @return array<string, string> */
    private function fileMessages(): array
    {
        return [
            'attachment.mimes' => __('Attach a photo or a PDF of the bill.'),
            'attachment.max' => Attachment::tooLarge(self::MAX_BILL_KB),
            'attachment.uploaded' => Attachment::tooLarge(self::MAX_BILL_KB),
        ];
    }

    /** @param array<string, mixed> $keep */
    private function resetForm(array $keep = []): void
    {
        $masters = app(InventoryMasterService::class);
        $stores = $masters->storeOptions();
        $default = $masters->ensureStarter()->default_store_id;

        $this->form = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) ($default !== null && isset($stores[$default]) ? $default : (array_key_first($stores) ?? '')),
            'vendor_ledger_id' => '',
            // Multi-company (StoreCompanies): the default company to start with.
            'account_company_id' => app(StoreCompanies::class)->multi() ? (string) app(AccountsContext::class)->defaultCompanyId() : '',
            'bill_no' => '',
            'notes' => '',
            ...$keep,
        ];
        $this->attachment = null;
        $this->showForm = false;
        $this->resetStockLines();
        $this->resetValidation();
    }

    /** @return array<int, string> */
    private function companyVendors(StoreCompanies $companies): array
    {
        $picked = $this->form['account_company_id'] ?? '';

        try {
            return $companies->vendorOptions($companies->stored($picked === '' ? null : $picked));
        } catch (DomainRefusal) {
            return [];
        }
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    #[Layout('components.layouts.app')]
    public function render(InventoryMasterService $masters, StockEntryBrowser $browser, StoreCompanies $companies)
    {
        $stores = $masters->storeOptions();
        $multi = $this->showForm && $companies->multi();

        return view('livewire.inventory.stock-in', [
            'stores' => $stores,
            // Multi-company: the school whose accounts the bill goes in, and that school's vendors.
            'companies' => $multi ? $companies->options() : [],
            'vendors' => $this->showForm ? ($multi ? $this->companyVendors($companies) : $masters->vendorOptions()) : [],
            'today' => $browser->madeToday(StockEntry::RECEIVE),
            'billUrl' => fn (StockEntry $e) => StockBillController::urlFor($e),
            // M19-09: the order to a shop these goods are against.
            'order' => $this->orderId !== null ? PurchaseOrder::query()->with('vendor:id,name')->find($this->orderId) : null,
        ]);
    }
}
