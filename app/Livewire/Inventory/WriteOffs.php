<?php

namespace App\Livewire\Inventory;

use App\Http\Controllers\Inventory\StockBillController;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\InventorySetting;
use App\Models\Inventory\StockBalance;
use App\Models\Inventory\StockEntry;
use App\Models\User;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockEntryBrowser;
use App\Services\Inventory\StockService;
use App\Support\Fees\Money;
use App\Support\Files\Attachment;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Damaged or lost - Kharab / Kho gaya (inventory-module.md §5.5; M19-28).
 *
 * One drawer: date, store, the shared line editor (mode 'out', against what
 * the store holds) with a reason from the write-off reason list and a note
 * for each line, an optional photo, and a note. StockService::writeOff()
 * decides everything; the drawer only says beforehand, live, what it will
 * decide: "This will need approval" when the value at today's average cost
 * is above the limit in inventory settings and the user may not approve.
 *
 * The page body lists the write-offs, newest first, with their state in
 * words - Waiting for approval, Done, Refused (with why).
 */
class WriteOffs extends Component
{
    use EditsStockLines, InteractsWithToasts, PicksRowsPerPage, WithFileUploads, WithPagination;

    public const MAX_PHOTO_KB = 10240;

    /** @var array<string, mixed> */
    public array $form = [];

    public bool $showForm = false;

    public ?TemporaryUploadedFile $attachment = null;

    /** One reason put on every line at once. */
    public string $allReason = '';

    /** '' | pending | posted | rejected */
    #[Url]
    public string $status = '';

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        if (! in_array($this->status, ['', StockEntry::PENDING, StockEntry::POSTED, StockEntry::REJECTED], true)) {
            $this->status = '';
        }
        $this->resetForm();
    }

    // ------------------------------------------------------------ the line editor

    protected function stockLineMode(): string
    {
        return 'out';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    protected function stockLineShowsDueBack(): bool
    {
        return false;
    }

    /** Nothing new can be broken: a new item has no stock. */
    protected function stockLineAllowsQuickItem(): bool
    {
        return false;
    }

    /** @return list<string> */
    protected function stockTopLevelFields(): array
    {
        return ['attachment'];
    }

    // ------------------------------------------------------------ the drawer

    public function start(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function close(): void
    {
        $this->showForm = false;
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedFormStoreId(): void
    {
        $this->refreshStockLines();
    }

    /** The same reason on every line - one tap for a box of broken things. */
    public function updatedAllReason(string $code): void
    {
        if (! array_key_exists($code, app(LookupCatalogue::class)->options('inventory_writeoff_reason'))) {
            return;
        }

        foreach (array_keys($this->lines) as $i) {
            $this->lines[$i]['reason_code'] = $code;
        }
        $this->resetValidation(array_map(fn ($i) => "lines.{$i}.reason_code", array_keys($this->lines)));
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

    public function save(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        if ($this->attachment !== null) {
            $this->validate($this->fileRules(), $this->fileMessages());
        }

        $entry = $this->postStockLines(fn (array $lines) => $stock->writeOff([
            'entry_date' => $this->form['entry_date'],
            'store_id' => $this->form['store_id'] !== '' ? (int) $this->form['store_id'] : null,
            'notes' => $this->form['notes'],
            'attachment' => $this->attachment,
            'lines' => array_map(
                fn (array $line, int $i) => [...$line, 'reason_code' => (string) ($this->lines[$i]['reason_code'] ?? '')],
                $lines,
                array_keys($lines),
            ),
        ], $this->user()));

        if ($entry === null) {
            return;
        }

        $this->toast($entry->status === StockEntry::PENDING
            ? __(':number saved. It is waiting to be passed. No stock moves until then.', ['number' => $entry->number])
            : __(':number saved. Stock is down.', ['number' => $entry->number]));

        $this->resetForm();
        $this->resetPage();
    }

    // ------------------------------------------------------------ the estimate

    /**
     * What the lines are worth at the store's average cost today - the same
     * figure the service compares with the limit (it decides; this only
     * tells the user beforehand).
     */
    public function estimate(): string
    {
        $storeId = $this->stockLineStoreId();
        if ($storeId === null || $this->lines === []) {
            return '0.00';
        }

        $balances = StockBalance::query()->where('store_id', $storeId)
            ->whereIn('item_variant_id', array_map(fn ($l) => (int) $l['item_variant_id'], $this->lines))
            ->get(['item_variant_id', 'avg_cost', 'value'])->keyBy('item_variant_id');

        $total = '0.00';
        foreach ($this->lines as $line) {
            if (! is_numeric($line['qty']) || (float) $line['qty'] <= 0) {
                continue;
            }

            $balance = $balances[(int) $line['item_variant_id']] ?? null;
            if ($balance === null) {
                continue;
            }

            $base = bcmul((string) $line['qty'], (string) ($line['factors'][(int) $line['unit_id']] ?? '1'), 3);
            $value = bcadd(bcmul($base, (string) $balance->avg_cost, 4), '0.005', 2);
            $total = bcadd($total, bccomp($value, (string) $balance->value, 2) > 0 ? (string) $balance->value : $value, 2);
        }

        return $total;
    }

    // ------------------------------------------------------------ helpers

    private function resetForm(): void
    {
        $masters = app(InventoryMasterService::class);
        $stores = $masters->storeOptions();
        $default = $masters->ensureStarter()->default_store_id;

        $this->form = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) ($default !== null && isset($stores[$default]) ? $default : (array_key_first($stores) ?? '')),
            'notes' => '',
        ];
        $this->attachment = null;
        $this->allReason = '';
        $this->showForm = false;
        $this->resetStockLines();
        $this->resetValidation();
    }

    /** @return array<string, list<mixed>> */
    private function fileRules(): array
    {
        return ['attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:'.self::MAX_PHOTO_KB]];
    }

    /** @return array<string, string> */
    private function fileMessages(): array
    {
        return [
            'attachment.mimes' => __('Attach a photo or a PDF.'),
            'attachment.max' => Attachment::tooLarge(self::MAX_PHOTO_KB),
            'attachment.uploaded' => Attachment::tooLarge(self::MAX_PHOTO_KB),
        ];
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    #[Layout('components.layouts.app')]
    public function render(InventoryMasterService $masters, StockEntryBrowser $browser, LookupCatalogue $lookups)
    {
        $limit = (string) InventorySetting::current()->writeoff_approval_limit;
        $estimate = $this->showForm ? $this->estimate() : '0.00';

        $rows = $browser->entries(['type' => StockEntry::WRITEOFF])
            ->when($this->status !== '', fn ($q) => $q->where('status', $this->status))
            ->with(['lines.variant.item', 'lines.unit', 'lines.reason:id,name', 'approver:id,name'])
            ->paginate($this->rowsPerPage());

        return view('livewire.inventory.write-offs', [
            'stores' => $masters->storeOptions(),
            'reasons' => $this->showForm ? $lookups->options('inventory_writeoff_reason') : [],
            'rows' => $rows,
            'limit' => $limit,
            'estimate' => $estimate,
            'overLimit' => bccomp($estimate, $limit, 2) > 0,
            'canApprove' => Gate::allows('inventory.approve'),
            'photoUrl' => fn (StockEntry $e) => StockBillController::urlFor($e),
            'money' => fn ($v) => Money::rupees((float) $v),
        ]);
    }
}
