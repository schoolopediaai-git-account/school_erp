<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Inventory\StockBillController;
use App\Listeners\Accounts\StockPoster;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Models\Accounts\Voucher;
use App\Models\Inventory\StockEntry;
use App\Models\User;
use App\Services\Accounts\PostingService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockEntryBrowser;
use App\Services\Inventory\StockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Entries - every stock entry, newest first (inventory-module.md §2.8, §9;
 * M19-24). Filters by kind, store, dates and a search over the number, the
 * vendor and the bill number. A row opens the entry in a drawer: its lines,
 * who entered it and when, the bill, and the correction it is linked to.
 *
 * "Correct a mistake" (Galti sudhaaro) asks for a short reason in the app's
 * own dialog, then StockService::reverse() posts the opposite entry - the
 * original stays, marked corrected, and the two link to each other. When the
 * stock has already gone out, the service refuses and the dialog says why.
 *
 * Whoever may see the books (`accounts.view`) also reads, in the drawer,
 * the voucher the entry made (M19-03) - or "Not in accounts" when the
 * posting failed (a locked month): the store keeper never sees it (§8).
 */
class Entries extends Component
{
    use InteractsWithToasts, PicksRowsPerPage, WithPagination;

    /** 'today' | 'month' | 'all' | 'custom' */
    #[Url]
    public string $period = 'month';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $type = '';

    #[Url]
    public ?int $store = null;

    #[Url]
    public string $q = '';

    /** The entry open in the drawer. */
    #[Url]
    public ?int $open = null;

    /** The "Correct a mistake" dialog is showing. */
    public bool $correcting = false;

    public string $reason = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('inventory.view'), 403);

        if (! in_array($this->period, ['today', 'month', 'all', 'custom'], true)) {
            $this->period = 'month';
        }
        if (! in_array($this->type, StockEntryBrowser::FILTER_TYPES, true)) {
            $this->type = '';
        }
        $this->from = $this->validDate($this->from) ? $this->from : Carbon::today()->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ? $this->to : Carbon::today()->toDateString();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['period', 'from', 'to', 'type', 'store', 'q'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['type', 'store', 'q']);
        $this->period = 'month';
        $this->resetPage();
    }

    public function show(int $id): void
    {
        $this->open = $id;
        $this->closeCorrect();
    }

    public function closeEntry(): void
    {
        $this->open = null;
        $this->closeCorrect();
    }

    public function askCorrect(): void
    {
        if (! $this->mayCorrect()) {
            return;
        }

        $this->correcting = true;
        $this->reason = '';
        $this->resetValidation();
    }

    public function closeCorrect(): void
    {
        $this->correcting = false;
        $this->reason = '';
        $this->resetValidation();
    }

    public function correct(StockService $stock): void
    {
        if (! $this->mayCorrect() || ($entry = $this->current()) === null) {
            return;
        }

        $this->resetValidation();

        try {
            $reversal = $stock->reverse($entry, $this->reason, $this->user());
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'reason' ? 'reason' : 'correct', $refusal->getMessage());

            return;
        }

        $this->closeCorrect();
        $this->toast(__(':number corrected. :reversal puts the stock back as it was.', ['number' => $entry->number, 'reversal' => $reversal->number]));
    }

    private function mayCorrect(): bool
    {
        if (Gate::allows('inventory.entry')) {
            return true;
        }

        $this->toastError(__('Correcting an entry needs the “Stock in / Stock out” permission.'));

        return false;
    }

    /**
     * The entry's place in the books, for the drawer: its voucher, or
     * missing. Null when the person may not see the books, Accounts is off,
     * or the entry never posts (opening stock, store to store, a correction,
     * one waiting for approval, one worth ₹0).
     *
     * @return array{voucher: ?Voucher, url: ?string}|null
     */
    private function inAccounts(StockEntry $entry): ?array
    {
        $posts = [StockEntry::RECEIVE, StockEntry::ISSUE, StockEntry::SALE, StockEntry::RETURN, StockEntry::WRITEOFF, StockEntry::ADJUSTMENT];

        if (! Gate::allows('accounts.view') || ! StockPoster::accountsOn()
            || ! in_array($entry->type, $posts, true)
            || ! in_array($entry->status, [StockEntry::POSTED, StockEntry::REVERSED], true)
            || (bccomp((string) $entry->total_amount, '0', 2) === 0 && bccomp((string) $entry->cost_amount, '0', 2) === 0)) {
            return null;
        }

        $voucher = app(PostingService::class)->bySourceKey(StockPoster::key($entry->id));
        $date = $voucher?->voucher_date->toDateString();

        return [
            'voucher' => $voucher,
            'url' => $voucher ? route('accounts.daybook', ['from' => $date, 'to' => $date, 'open' => $voucher->id]) : null,
        ];
    }

    private function current(): ?StockEntry
    {
        return $this->open ? StockEntry::query()->find($this->open) : null;
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    private function validDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function range(): array
    {
        $today = Carbon::today();

        return match ($this->period) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            'custom' => [$this->validDate($this->from) ? $this->from : null, $this->validDate($this->to) ? $this->to : null],
            default => [null, null],
        };
    }

    #[Layout('components.layouts.app')]
    public function render(StockEntryBrowser $browser, InventoryMasterService $masters)
    {
        [$from, $to] = $this->range();

        $entries = $browser->entries([
            'type' => $this->type ?: null, 'store' => $this->store, 'from' => $from, 'to' => $to, 'q' => $this->q,
        ])->paginate($this->rowsPerPage());

        $entry = $this->open ? $browser->find($this->open) : null;

        return view('livewire.inventory.entries', [
            'entries' => $entries,
            'entry' => $entry,
            'billUrl' => $entry ? StockBillController::urlFor($entry) : null,
            'stores' => $masters->storeOptions(),
            'types' => collect(StockEntryBrowser::FILTER_TYPES)
                ->mapWithKeys(fn (string $t) => [$t => (new StockEntry(['type' => $t]))->typeLabel()])->all(),
            'range' => [$from, $to],
            'canCorrect' => Gate::allows('inventory.entry'),
            'accounts' => $entry ? $this->inAccounts($entry) : null,
        ]);
    }
}
