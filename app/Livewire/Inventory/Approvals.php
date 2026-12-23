<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Inventory\StockBillController;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\User;
use App\Services\Inventory\StockCountService;
use App\Services\Inventory\StockService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Inventory approvals (inventory-module.md §5.5, §5.6, §6; M19-28) -
 * inventory.approve only.
 *
 * What waits for the principal, oldest first, in one list: write-offs above
 * the limit (StockService::pendingApprovals entries) and submitted stock
 * counts. A row opens a drawer with everything about it - lines, reasons,
 * value, photo, who and when; for a count only the lines counted
 * differently, and the sizes that moved after the count began.
 *
 * Approve and Reject go through the app's own dialog. Reject asks why.
 * When approval is refused because the stock is no longer there (something
 * else used it meanwhile), the dialog says so in plain words and what to do.
 */
class Approvals extends Component
{
    use InteractsWithToasts;

    /** 'entry-5' or 'count-3' - what the drawer shows. */
    #[Url]
    public string $open = '';

    public bool $approving = false;

    public bool $rejecting = false;

    public string $rejectReason = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('inventory.approve'), 403);

        if ($this->open !== '' && ! preg_match('/^(entry|count)-\d+$/', $this->open)) {
            $this->open = '';
        }
    }

    public function show(string $key): void
    {
        $this->open = preg_match('/^(entry|count)-\d+$/', $key) ? $key : '';
        $this->closeDialogs();
    }

    public function closeDrawer(): void
    {
        $this->open = '';
        $this->closeDialogs();
    }

    public function askApprove(): void
    {
        $this->closeDialogs();
        $this->approving = true;
    }

    public function askReject(): void
    {
        $this->closeDialogs();
        $this->rejecting = true;
    }

    public function closeDialogs(): void
    {
        $this->approving = false;
        $this->rejecting = false;
        $this->rejectReason = '';
        $this->resetValidation();
    }

    public function approve(StockService $stock, StockCountService $counts): void
    {
        abort_unless(Gate::allows('inventory.approve'), 403);

        [$entry, $count] = $this->current();

        try {
            if ($entry !== null) {
                $done = $stock->approve($entry, $this->user());
                $this->toast(__(':number passed. :value is taken off the stock.', ['number' => $done->number, 'value' => Money::rupees((float) $done->total_amount)]));
            } elseif ($count !== null) {
                $done = $counts->approve($count, $this->user());
                $this->toast($done->stock_entry_id
                    ? __('Count of :store passed. The stock is put right.', ['store' => $count->store->name])
                    : __('Count of :store passed. Everything matched.', ['store' => $count->store->name]));
            } else {
                $this->closeDrawer();

                return;
            }
        } catch (DomainRefusal $e) {
            $this->addError('approve', $this->friendly($e->getMessage(), $entry !== null));

            return;
        }

        $this->closeDrawer();
    }

    public function reject(StockService $stock, StockCountService $counts): void
    {
        abort_unless(Gate::allows('inventory.approve'), 403);

        [$entry, $count] = $this->current();

        try {
            if ($entry !== null) {
                $stock->reject($entry, $this->rejectReason, $this->user());
                $this->toast(__(':number refused. Nothing in the stock changed.', ['number' => $entry->number]));
            } elseif ($count !== null) {
                $counts->reject($count, $this->rejectReason, $this->user());
                $this->toast(__('Count of :store refused. Nothing in the stock changed.', ['store' => $count->store->name]));
            } else {
                $this->closeDrawer();

                return;
            }
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'reason' ? 'rejectReason' : 'reject', $e->getMessage());

            return;
        }

        $this->closeDrawer();
    }

    /** The service's words, plus what it means and what to do next. */
    private function friendly(string $why, bool $writeOff): string
    {
        if (! str_contains($why, 'Only') && ! str_contains($why, 'None')) {
            return $why;
        }

        return $writeOff
            ? __(':why The stock is no longer there - something else used it after this was entered. Refuse this one and enter “Damaged or lost” again for what is really left.', ['why' => $why])
            : __(':why Something used this stock after the count was taken. Refuse the count and count the store again.', ['why' => $why]);
    }

    /** @return array{0: ?StockEntry, 1: ?StockCount} */
    private function current(): array
    {
        if (! preg_match('/^(entry|count)-(\d+)$/', $this->open, $m)) {
            return [null, null];
        }

        if ($m[1] === 'entry') {
            $entry = StockEntry::query()->where('type', StockEntry::WRITEOFF)
                ->with(['store:id,name', 'creator:id,name', 'lines.variant.item.unit', 'lines.unit', 'lines.reason:id,name'])
                ->find((int) $m[2]);

            return [$entry, null];
        }

        return [null, StockCount::query()->with(['store:id,name', 'counter:id,name'])->find((int) $m[2])];
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    #[Layout('components.layouts.app')]
    public function render(StockService $stock, StockCountService $counts)
    {
        $pending = $stock->pendingApprovals();

        $rows = collect();
        foreach ($pending['entries'] as $e) {
            $rows->push([
                'key' => 'entry-'.$e->id,
                'kind' => __('Damaged or lost'),
                'title' => $e->number,
                'date' => $e->entry_date,
                'store' => (string) ($e->store?->name ?? ''),
                'by' => (string) ($e->creator?->name ?? ''),
                'what' => trans_choice('{1}1 item|[2,*]:count items', $e->lines->count(), ['count' => $e->lines->count()]),
                'value' => Money::rupees((float) $e->total_amount),
            ]);
        }
        foreach ($pending['counts'] as $c) {
            $rows->push([
                'key' => 'count-'.$c->id,
                'kind' => __('Stock count'),
                'title' => __('Count of :store', ['store' => $c->store?->name]),
                'date' => $c->counted_on,
                'store' => (string) ($c->store?->name ?? ''),
                'by' => (string) ($c->counter?->name ?? ''),
                'what' => trans_choice('{0}no differences|{1}1 difference|[2,*]:count differences', (int) $c->differences_count, ['count' => (int) $c->differences_count]),
                'value' => '',
            ]);
        }
        $rows = $rows->sortBy(fn ($r) => $r['date']->toDateString().$r['key'])->values();

        [$entry, $count] = $this->current();
        $countLines = $count !== null ? $counts->lines($count, true) : collect();

        return view('livewire.inventory.approvals', [
            'rows' => $rows,
            'entry' => $entry,
            'count' => $count,
            'countLines' => $countLines,
            'moved' => $count !== null ? array_flip($counts->movedSinceSnapshot($count)) : [],
            'photoUrl' => $entry !== null ? StockBillController::urlFor($entry) : null,
        ]);
    }
}
