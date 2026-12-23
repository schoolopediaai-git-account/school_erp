<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\PurchaseOrder;
use App\Models\User;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\PurchaseOrderService;
use App\Services\Inventory\StoreCompanies;
use App\Support\Context\AccountsContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Orders to shops (M19-09, inventory-module.md §6, §11.4). Easy English on
 * screen (§2.1): "Order to a shop", "Shop", "Got the goods" - never PO,
 * purchase order, vendor or GRN.
 *
 * The page lists the orders, newest first, filtered by status (with "Waiting
 * to be passed" and "Still to come"), shop and number. A row opens the order
 * in a drawer: its lines with how many came and how many are still to come,
 * the Stock in entries made against it, and what can be done next - place
 * it, pass or refuse it (inventory.approve), mark it sent, print it, "Got
 * the goods" (Stock in, filled with what is still due), cancel it.
 *
 * "New order" opens the form drawer: shop, store, date, "send by", notes and
 * the shared line editor (EditsStockLines, mode 'in': the rate fills from
 * the last purchase). "Save draft" keeps it to finish later; "Place the
 * order" saves and places it - above the order limit, from someone who may
 * not pass orders, it waits to be passed.
 *
 * Opened with ?from=low (the Stock page's "Running low") or ?from=shortfall
 * (What to order), and ?store=, the form opens filled with what to order
 * (PurchaseOrderService::suggest). ?open=ID opens an order.
 *
 * Thin (ADR-002): every rule is PurchaseOrderService's.
 */
class PurchaseOrders extends Component
{
    use EditsStockLines, InteractsWithToasts, PicksRowsPerPage, WithPagination;

    /** '' every status, 'open' still to come, or one PurchaseOrder status. */
    #[Url]
    public string $status = '';

    /** Shop (vendor ledger) id, '' for every shop. */
    #[Url]
    public string $shop = '';

    #[Url]
    public string $search = '';

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $showForm = false;

    /** The order being changed in the form; null for a new one. */
    public ?int $editingId = null;

    /** The order open in the view drawer. */
    public ?int $openId = null;

    /** The dialog asking about the open order: '' | pass | refuse | cancel. */
    public string $dialog = '';

    /** Why it is refused or cancelled. */
    public string $reason = '';

    /** What "Order these" filled the form with, said on top of it. */
    public ?string $prefillNote = null;

    public function mount(InventoryMasterService $masters, PurchaseOrderService $orders): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        if (! in_array($this->status, ['', 'open', ...PurchaseOrder::STATUSES], true)) {
            $this->status = '';
        }
        $this->resetForm();

        $from = (string) request()->query('from', '');
        if (in_array($from, ['low', 'shortfall'], true)) {
            $store = (string) request()->query('store', '');
            $this->prefill($orders, $from, ctype_digit($store) ? (int) $store : null);
        }

        $open = (string) request()->query('open', '');
        if (ctype_digit($open) && PurchaseOrder::query()->whereKey((int) $open)->exists()) {
            $this->openId = (int) $open;
        }
    }

    // ------------------------------------------------------------ the line editor

    protected function stockLineMode(): string
    {
        return 'in';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    protected function stockLineShowsDueBack(): bool
    {
        return false;
    }

    // ------------------------------------------------------------ filters

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'shop', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function showWaiting(): void
    {
        $this->status = PurchaseOrder::WAITING;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['status', 'shop', 'search']);
        $this->resetPage();
    }

    // ------------------------------------------------------------ the form

    public function start(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $order = PurchaseOrder::query()->with('lines.variant')->find($id);

        if ($order === null || ! $order->isEditable()) {
            $this->toastError(__('This order cannot be changed now.'));

            return;
        }

        $this->resetForm([
            'store_id' => (string) $order->store_id,
            'vendor_ledger_id' => (string) $order->vendor_ledger_id,
            'account_company_id' => (string) ($order->account_company_id ?? app(AccountsContext::class)->defaultCompanyId()),
            'order_date' => $order->order_date->toDateString(),
            'expected_on' => $order->expected_on?->toDateString(),
            'notes' => (string) $order->notes,
        ]);

        foreach ($order->lines as $line) {
            if ($this->addStockLineForItem((int) $line->variant->item_id, (int) $line->item_variant_id, $this->trimQty((string) $line->qty))) {
                $i = array_key_last($this->lines);
                if (array_key_exists((int) $line->unit_id, $this->lines[$i]['units'])) {
                    $this->lines[$i]['unit_id'] = (int) $line->unit_id;
                }
                $this->lines[$i]['rate'] = (string) $line->rate;
                $this->lines[$i]['notes'] = (string) $line->notes;
            }
        }

        $this->editingId = $order->id;
        $this->openId = null;
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->showForm = false;
        $this->prefillNote = null;
    }

    /** Another school's accounts: its own vendors, so the shop is picked again. */
    public function updatedFormAccountCompanyId(): void
    {
        $this->form['vendor_ledger_id'] = '';
    }

    public function updatedFormStoreId(): void
    {
        $this->refreshStockLines();
    }

    /** "Save draft" - kept to finish later. */
    public function saveDraft(PurchaseOrderService $orders): void
    {
        $this->persist($orders, false);
    }

    /** "Place the order" - saved, then passed or sent to be passed. */
    public function savePlace(PurchaseOrderService $orders): void
    {
        $this->persist($orders, true);
    }

    private function persist(PurchaseOrderService $orders, bool $place): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $existing = $this->editingId !== null ? PurchaseOrder::query()->find($this->editingId) : null;
        if ($this->editingId !== null && $existing === null) {
            $this->toastError(__('This order is no longer there.'));

            return;
        }

        $order = $this->submitStockLines(fn (array $lines) => $orders->save($existing, [
            'store_id' => $this->form['store_id'] !== '' ? (int) $this->form['store_id'] : null,
            'vendor_ledger_id' => $this->form['vendor_ledger_id'] !== '' ? (int) $this->form['vendor_ledger_id'] : null,
            'account_company_id' => ($this->form['account_company_id'] ?? '') !== '' ? (int) $this->form['account_company_id'] : null,
            'order_date' => $this->form['order_date'],
            'expected_on' => ($this->form['expected_on'] ?? '') !== '' ? $this->form['expected_on'] : null,
            'notes' => $this->form['notes'],
            'lines' => $lines,
        ], $this->user()));

        if (! $order instanceof PurchaseOrder) {
            return;
        }

        if ($place) {
            try {
                $order = $orders->submit($order, $this->user());
            } catch (DomainRefusal $e) {
                $this->toastError($e->getMessage());
            }
        }

        $this->toast(match ($order->status) {
            PurchaseOrder::WAITING => __(':number saved. It is waiting to be passed.', ['number' => $order->number]),
            PurchaseOrder::PASSED => __(':number is placed. Print it or send it to the shop.', ['number' => $order->number]),
            default => __(':number saved as a draft.', ['number' => $order->number]),
        });

        $this->resetForm();
        $this->openId = $order->id;
        $this->resetPage();
    }

    // ------------------------------------------------------------ the open order

    public function show(int $id): void
    {
        $this->openId = $id;
        $this->dialog = '';
        $this->reason = '';
        $this->resetValidation();
    }

    public function closeView(): void
    {
        $this->openId = null;
        $this->dialog = '';
    }

    /** Open a dialog about the open order: pass, refuse or cancel. */
    public function ask(string $what): void
    {
        if (! in_array($what, ['pass', 'refuse', 'cancel'], true)) {
            return;
        }

        $this->dialog = $what;
        $this->reason = '';
        $this->resetValidation();
    }

    public function closeDialog(): void
    {
        $this->dialog = '';
        $this->reason = '';
        $this->resetValidation();
    }

    public function place(PurchaseOrderService $orders): void
    {
        $this->act(fn (PurchaseOrder $o) => $orders->submit($o, $this->user()), fn (PurchaseOrder $o) => $o->status === PurchaseOrder::WAITING
            ? __(':number is waiting to be passed.', ['number' => $o->number])
            : __(':number is placed. Print it or send it to the shop.', ['number' => $o->number]));
    }

    public function takeBack(PurchaseOrderService $orders): void
    {
        $this->act(fn (PurchaseOrder $o) => $orders->takeBack($o, $this->user()), fn (PurchaseOrder $o) => __(':number is a draft again. Change it and place it.', ['number' => $o->number]));
    }

    public function markSent(PurchaseOrderService $orders): void
    {
        $this->act(fn (PurchaseOrder $o) => $orders->markSent($o, $this->user()), fn (PurchaseOrder $o) => __(':number is marked as sent to the shop.', ['number' => $o->number]));
    }

    public function pass(PurchaseOrderService $orders): void
    {
        abort_unless(Gate::allows('inventory.approve'), 403);

        $this->act(fn (PurchaseOrder $o) => $orders->pass($o, $this->user()), fn (PurchaseOrder $o) => __(':number is passed.', ['number' => $o->number]), 'dialog');
    }

    public function refuse(PurchaseOrderService $orders): void
    {
        abort_unless(Gate::allows('inventory.approve'), 403);

        $this->act(fn (PurchaseOrder $o) => $orders->refuse($o, $this->reason, $this->user()), fn (PurchaseOrder $o) => __(':number is refused.', ['number' => $o->number]), 'reason');
    }

    public function cancelOrder(PurchaseOrderService $orders): void
    {
        $this->act(fn (PurchaseOrder $o) => $orders->cancel($o, $this->reason, $this->user()), fn (PurchaseOrder $o) => __(':number is cancelled.', ['number' => $o->number]), 'reason');
    }

    /**
     * Run one step on the open order; a refusal shows on $errorField when
     * a dialog is open (so it stays open), else as a toast.
     *
     * @param  callable(PurchaseOrder): PurchaseOrder  $step
     * @param  callable(PurchaseOrder): string  $said
     */
    private function act(callable $step, callable $said, ?string $errorField = null): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $order = $this->openId !== null ? PurchaseOrder::query()->find($this->openId) : null;
        if ($order === null) {
            $this->toastError(__('This order is no longer there.'));
            $this->closeView();

            return;
        }

        $this->resetValidation();

        try {
            $order = $step($order);
        } catch (DomainRefusal $e) {
            if ($errorField !== null) {
                $this->addError($e->field === 'reason' ? 'reason' : $errorField, $e->getMessage());
            } else {
                $this->toastError($e->getMessage());
            }

            return;
        }

        $this->dialog = '';
        $this->reason = '';
        $this->toast($said($order));
    }

    // ------------------------------------------------------------ helpers

    /** Fill a new order from the low stock list or What to order. */
    private function prefill(PurchaseOrderService $orders, string $from, ?int $storeId): void
    {
        $suggested = $orders->suggest($from, $storeId);

        if ($suggested['lines'] === []) {
            $this->toastInfo($from === 'low' ? __('Nothing is running low in that store. Nothing to order.') : __('There is enough in stock for every set still to give. Nothing to order.'));

            return;
        }

        $this->resetForm($suggested['store_id'] !== null ? ['store_id' => (string) $suggested['store_id']] : []);
        foreach ($suggested['lines'] as $line) {
            $this->addStockLineForItem($line['item_id'], $line['item_variant_id'], $line['qty']);
        }

        $this->prefillNote = trim(($from === 'low'
            ? trans_choice('{1}1 item running low is filled in - enough to bring it to twice its “Remind me below” number.|[2,*]:count items running low are filled in - enough to bring each to twice its “Remind me below” number.', count($this->lines), ['count' => count($this->lines)])
            : trans_choice('{1}1 size from What to order is filled in.|[2,*]:count sizes from What to order are filled in.', count($this->lines), ['count' => count($this->lines)]))
            .' '.__('Change the numbers if you need to, and choose the shop.')
            .($suggested['skipped'] > 0 ? ' '.trans_choice('{1}1 item with no size noted is left out - add its sizes yourself.|[2,*]:count items with no size noted are left out - add their sizes yourself.', $suggested['skipped'], ['count' => $suggested['skipped']]) : ''));
        $this->showForm = true;
    }

    /** @param array<string, mixed> $with */
    private function resetForm(array $with = []): void
    {
        $masters = app(InventoryMasterService::class);
        $stores = $masters->storeOptions();
        $default = $masters->ensureStarter()->default_store_id;

        $this->form = [
            'store_id' => (string) ($default !== null && isset($stores[$default]) ? $default : (array_key_first($stores) ?? '')),
            'vendor_ledger_id' => '',
            // Multi-company (StoreCompanies): the default company to start with.
            'account_company_id' => app(StoreCompanies::class)->multi() ? (string) app(AccountsContext::class)->defaultCompanyId() : '',
            'order_date' => Carbon::today()->toDateString(),
            'expected_on' => null,
            'notes' => '',
            ...$with,
        ];
        $this->editingId = null;
        $this->showForm = false;
        $this->prefillNote = null;
        $this->resetStockLines();
        $this->resetValidation();
    }

    /** @return array<int, string> */
    private function companyVendors(): array
    {
        $companies = app(StoreCompanies::class);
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
    public function render(PurchaseOrderService $orders, InventoryMasterService $masters)
    {
        $vendors = $masters->vendorOptions();
        $total = $this->showForm ? $this->stockLinesTotal() : '0.00';
        $canApprove = Gate::allows('inventory.approve');

        $open = $this->openId !== null
            ? PurchaseOrder::query()->with([
                'vendor:id,name', 'store:id,name', 'creator:id,name', 'approver:id,name', 'refuser:id,name', 'canceller:id,name',
                'lines.variant.item', 'lines.unit',
                'entries' => fn ($q) => $q->with('creator:id,name')->withCount('lines'),
            ])->find($this->openId)
            : null;

        $statuses = ['open' => __('Still to come')];
        foreach (PurchaseOrder::STATUSES as $s) {
            $statuses[$s] = PurchaseOrder::statusText($s);
        }

        return view('livewire.inventory.purchase-orders', [
            'rows' => $orders->list([
                'status' => $this->status,
                'vendor' => ctype_digit($this->shop) ? (int) $this->shop : null,
                'search' => $this->search,
            ])->paginate($this->rowsPerPage()),
            'vendors' => $vendors,
            // Multi-company: the school whose accounts the order is for, and that school's shops.
            'companies' => $multi = ($this->showForm && app(StoreCompanies::class)->multi()) ? app(StoreCompanies::class)->options() : [],
            'formVendors' => $multi !== [] ? $this->companyVendors() : $vendors,
            'stores' => $masters->storeOptions(),
            'statuses' => $statuses,
            'waiting' => $orders->waitingCount(),
            'canApprove' => $canApprove,
            'open' => $open,
            'limit' => $orders->limit(),
            'formTotal' => $total,
            'formWaits' => $this->showForm && ! $canApprove && $orders->needsPassing($total),
            'hasFilters' => $this->status !== '' || $this->shop !== '' || $this->search !== '',
        ]);
    }
}
