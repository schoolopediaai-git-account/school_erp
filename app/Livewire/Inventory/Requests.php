<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\StockRequest;
use App\Models\Inventory\StockRequestLine;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockRequestService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Asked for (inventory-module.md §5.8, M19-31) - the store keeper's list of
 * what teachers and departments asked for. Waiting ones first, the soonest
 * needed at the top; "Done" shows what was given, refused or cancelled.
 *
 * "Give" opens one drawer: who asked and what, then a Stock out already
 * filled with every line still to give - the shared line editor (mode
 * 'out': how many against the store, no money). A line without a size waits
 * for one to be chosen. Lower a number or remove a line to give part now;
 * the rest stays waiting. "Refuse" asks why, in the app's own dialog, and
 * the reason goes to the teacher.
 *
 * ?give=ID opens that request's Give drawer at once - the link on the
 * "asked for items" notice and the dashboard card "Store: waiting for you".
 *
 * Every rule is StockRequestService's (and StockService::issue's beneath it).
 */
class Requests extends Component
{
    use EditsStockLines, InteractsWithToasts, PicksRowsPerPage, WithPagination;

    /** waiting | done */
    #[Url]
    public string $show = 'waiting';

    /** The request being given (its drawer is open). */
    public ?int $giving = null;

    /** @var array{entry_date: string, store_id: string, notes: string} */
    public array $form = ['entry_date' => '', 'store_id' => '', 'notes' => ''];

    /**
     * Which request line each line of the editor gives, by the line's key.
     * A line the store keeper added on top has none.
     *
     * @var array<string, int>
     */
    public array $lineFor = [];

    /** The request whose "Refuse" dialog is open. */
    public ?int $refusing = null;

    public string $refuseReason = '';

    /** The Stock out just saved, for its "Print slip" link. */
    public ?int $savedId = null;

    public string $savedNumber = '';

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        $this->show = $this->show === 'done' ? 'done' : 'waiting';

        // ?give=ID - from the bell, the phone or the dashboard card: open
        // that request's Give drawer straight away (owner, 2026-12-13).
        $give = (string) request()->query('give', '');
        if (ctype_digit($give)) {
            $this->show = 'waiting';
            $this->give((int) $give, app(StockRequestService::class), $masters);
        }
    }

    protected function stockLineMode(): string
    {
        return 'out';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    /** Things are given from what the store has; no new item is made here. */
    protected function stockLineAllowsQuickItem(): bool
    {
        return false;
    }

    public function filter(string $show): void
    {
        $this->show = $show === 'done' ? 'done' : 'waiting';
        $this->resetPage();
    }

    /** Open the Give drawer, filled with every line still to give. */
    public function give(int $id, StockRequestService $requests, InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $request = $requests->find($id);

        if ($request === null || ! $request->isOpen()) {
            $this->toastError(__('That request is no longer waiting.'));

            return;
        }

        $this->resetValidation();
        $this->resetStockLines();
        $this->lineFor = [];
        $this->form = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) ($masters->ensureStarter()->default_store_id ?? array_key_first($masters->storeOptions()) ?? ''),
            'notes' => '',
        ];

        $skipped = 0;
        foreach ($requests->stillToGive($request) as $line) {
            $added = $this->addStockLineForItem($line['item_id'], $line['item_variant_id'], $line['qty'])
                // The size asked for is gone: the store keeper chooses another.
                || ($line['item_variant_id'] !== null && $this->addStockLineForItem($line['item_id'], null, $line['qty']));

            if (! $added) {
                $skipped++;

                continue;
            }

            $this->lineFor[(string) $this->lines[array_key_last($this->lines)]['key']] = $line['stock_request_line_id'];
        }

        if ($skipped > 0) {
            $this->toastInfo(trans_choice('{1}One item asked for is no longer on the item list, so it is left out.|[2,*]:count items asked for are no longer on the item list, so they are left out.', $skipped, ['count' => $skipped]));
        }

        $this->savedId = null;
        $this->giving = (int) $request->id;
    }

    public function closeGive(): void
    {
        $this->giving = null;
    }

    public function updatedFormStoreId(): void
    {
        $this->refreshStockLines();
    }

    public function save(StockRequestService $requests): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $request = $this->giving !== null ? $requests->find($this->giving) : null;

        if ($request === null) {
            $this->giving = null;

            return;
        }

        $entry = $this->postStockLines(function (array $payload) use ($requests, $request) {
            foreach ($payload as $i => $line) {
                $key = (string) ($this->lines[$i]['key'] ?? '');
                if (isset($this->lineFor[$key])) {
                    $payload[$i]['stock_request_line_id'] = $this->lineFor[$key];
                }
            }

            return $requests->give($request, [
                'entry_date' => $this->form['entry_date'],
                'store_id' => $this->form['store_id'],
                'notes' => $this->form['notes'],
                'lines' => $payload,
            ], auth()->user());
        });

        if ($entry === null) {
            return;
        }

        $this->toast(__(':number saved. Stock is down.', ['number' => $entry->number]));
        $this->savedId = (int) $entry->id;
        $this->savedNumber = $entry->number;
        $this->giving = null;
        $this->resetStockLines();
        $this->lineFor = [];
    }

    public function askRefuse(int $id): void
    {
        $this->refusing = $id;
        $this->refuseReason = '';
        $this->resetValidation('refuseReason');
    }

    public function closeDialogs(): void
    {
        $this->refusing = null;
        $this->refuseReason = '';
    }

    public function refuse(StockRequestService $requests): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);
        // A reason typed after "Why?" was asked must clear the old message.
        $this->resetValidation('refuseReason');

        $request = $this->refusing !== null ? $requests->find($this->refusing) : null;

        if ($request === null) {
            $this->closeDialogs();

            return;
        }

        try {
            $requests->refuse($request, $this->refuseReason, auth()->user());
        } catch (DomainRefusal $e) {
            if ($e->field === 'reason') {
                $this->addError('refuseReason', $e->getMessage());

                return;
            }

            $this->toastError($e->getMessage());
            $this->closeDialogs();

            return;
        }

        $this->toast(__(':number refused. The teacher will see your reason.', ['number' => $request->number]));
        $this->closeDialogs();

        if ($this->giving === $request->id) {
            $this->giving = null;
        }
    }

    public function dismissSaved(): void
    {
        $this->savedId = null;
        $this->savedNumber = '';
    }

    /** "2 pcs" - a quantity without trailing zeros, with its unit. */
    public static function qty(string $qty, string $unit = ''): string
    {
        $qty = str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;

        return trim($qty.' '.$unit);
    }

    /**
     * One request as the list and the drawer show it.
     *
     * @return array<string, mixed>
     */
    private function row(StockRequest $r, LookupCatalogue $lookups): array
    {
        return [
            'id' => (int) $r->id,
            'number' => $r->number,
            'date' => $r->created_at,
            'needed_by' => $r->needed_by,
            'late' => $r->isOpen() && $r->needed_by !== null && $r->needed_by->lt(Carbon::today()),
            'status' => $r->status,
            'status_label' => $r->statusLabel(),
            'open' => $r->isOpen(),
            'asker' => (string) ($r->staff?->fullName() ?? $r->asker->name ?? ''),
            'department' => $r->department_id !== null ? (string) $lookups->label($r->department_id) : null,
            'note' => $r->note,
            'refused_reason' => $r->refused_reason,
            'lines' => $r->lines->map(fn (StockRequestLine $l) => [
                'label' => $l->variant !== null ? $l->label() : __(':item (size not given)', ['item' => $l->label()]),
                'asked' => self::qty((string) $l->qty, (string) ($l->item->unit->code ?? '')),
                'given' => self::qty((string) $l->qty_given, (string) ($l->item->unit->code ?? '')),
                'any_given' => bccomp((string) $l->qty_given, '0', 3) > 0,
            ])->all(),
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(StockRequestService $requests, InventoryMasterService $masters, LookupCatalogue $lookups)
    {
        $page = ($this->show === 'done' ? $requests->closed() : $requests->waiting())->paginate($this->rowsPerPage());
        $page->through(fn (StockRequest $r) => $this->row($r, $lookups));

        $open = $this->giving !== null ? $requests->find($this->giving) : null;
        $refusing = $this->refusing !== null ? $requests->find($this->refusing) : null;

        return view('livewire.inventory.requests', [
            'on' => $requests->isOn(),
            'rows' => $page,
            'waitingCount' => $requests->waiting()->count(),
            'open' => $open !== null ? $this->row($open, $lookups) : null,
            'refusingRow' => $refusing !== null ? $this->row($refusing, $lookups) : null,
            'stores' => $this->giving !== null ? $masters->storeOptions() : [],
            'canPrint' => Gate::allows('inventory.view'),
        ]);
    }
}
