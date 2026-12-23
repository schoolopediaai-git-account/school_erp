<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockCountLine;
use App\Models\User;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockCountService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Stock count - Ginti karo (inventory-module.md §5.6; M19-28).
 *
 * The page lists the counts (store, date, state). "Start a count" picks a
 * store and StockCountService::startCount() snapshots what the computer
 * holds; the count sheet opens in a drawer (the whole screen on a phone -
 * the store keeper walks the shelves with it).
 *
 * The sheet groups the lines by category: item, size, what the computer
 * says (hidden when counting blind), the count typed, and the difference -
 * worked out in the browser as the figure is typed, red with "less" or
 * "more", green with "matches". A difference asks why. Sizes that moved
 * after the snapshot are marked (movedSinceSnapshot): their difference may
 * be off by what moved.
 *
 * Typing never talks to the server (wire:model, deferred): "Save progress",
 * "Submit" and closing the sheet send it, so a phone's patchy signal costs
 * nothing per box, and closing the sheet saves rather than loses.
 *
 * Someone with inventory.approve sees Approve / Reject on a submitted
 * count (the same as on Inventory approvals).
 */
class StockCounts extends Component
{
    use InteractsWithToasts, PicksRowsPerPage, WithPagination;

    #[Url]
    public ?int $store = null;

    #[Url]
    public string $status = '';

    // ---------------------------------------------------------- start

    public bool $starting = false;

    /** @var array{store_id: string, counted_on: string} */
    public array $start = ['store_id' => '', 'counted_on' => ''];

    // ---------------------------------------------------------- the sheet

    /** The count open in the drawer. */
    #[Url(as: 'count')]
    public ?int $open = null;

    /** @var array<string, string> "v{variant id}" => what was counted ('' = not counted) */
    public array $counted = [];

    /** @var array<string, string> "v{variant id}" => why it differs */
    public array $reasons = [];

    /** Hide what the computer says while counting. */
    public bool $blind = false;

    public string $find = '';

    public ?int $category = null;

    /** 'all' | 'left' (not counted yet) | 'differ' */
    public string $show = 'all';

    // ---------------------------------------------------------- approve / reject

    public bool $approving = false;

    public bool $rejecting = false;

    public string $rejectReason = '';

    /** A count closed with typing that would not save: reopening keeps it. */
    public ?int $unsavedFor = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        if (! in_array($this->status, ['', StockCount::DRAFT, StockCount::SUBMITTED, StockCount::APPROVED, StockCount::REJECTED], true)) {
            $this->status = '';
        }

        if ($this->open !== null) {
            $this->openCount($this->open);
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['store', 'status'], true)) {
            $this->resetPage();
        }
    }

    // ------------------------------------------------------------ start

    public function askStart(InventoryMasterService $masters): void
    {
        $this->closeSheet();
        $stores = $masters->storeOptions();
        $default = $masters->ensureStarter()->default_store_id;

        $this->start = [
            'store_id' => (string) ($default !== null && isset($stores[$default]) ? $default : (array_key_first($stores) ?? '')),
            'counted_on' => Carbon::today()->toDateString(),
        ];
        $this->starting = true;
        $this->resetValidation();
    }

    public function cancelStart(): void
    {
        $this->starting = false;
        $this->resetValidation();
    }

    public function startCount(StockCountService $counts): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);
        $this->resetValidation();

        if ($this->start['store_id'] === '') {
            $this->addError('start.store_id', __('Choose the store to count.'));

            return;
        }

        try {
            $count = $counts->startCount((int) $this->start['store_id'], $this->user(), $this->start['counted_on'] ?: null);
        } catch (DomainRefusal $e) {
            $this->addError('start.'.($e->field ?? 'store_id'), $e->getMessage());

            return;
        }

        $this->starting = false;
        $this->toast(__('Count of :store started. Type what you find on each shelf.', ['store' => $count->store->name]));
        $this->openCount($count->id);
    }

    // ------------------------------------------------------------ the sheet

    public function openCount(int $id): void
    {
        $count = StockCount::query()->find($id);

        if ($count === null) {
            $this->open = null;

            return;
        }

        $this->starting = false;
        $this->closeDialogs();
        $this->resetValidation();

        // Typing that did not save when the sheet closed: put it back, with its errors.
        if ($this->unsavedFor === $count->id && $count->status === StockCount::DRAFT) {
            $this->open = $count->id;
            $this->unsavedFor = null;
            $this->persist($count);

            return;
        }

        $this->unsavedFor = null;
        $this->open = $count->id;
        $this->counted = [];
        $this->reasons = [];
        $this->find = '';
        $this->category = null;
        $this->show = $count->status === StockCount::DRAFT ? 'all' : 'differ';

        foreach (StockCountLine::query()->where('stock_count_id', $count->id)->get(['item_variant_id', 'counted_qty', 'reason']) as $line) {
            $this->counted['v'.$line->item_variant_id] = $line->counted_qty === null ? '' : self::trim((string) $line->counted_qty);
            $this->reasons['v'.$line->item_variant_id] = (string) ($line->reason ?? '');
        }
    }

    /**
     * Closing a draft saves it first: nothing typed is lost. The drawer has
     * already slid away, so it closes even when the typing will not save -
     * then the typing is kept, and reopening the count brings it back with
     * what is wrong marked.
     */
    public function closeSheet(): void
    {
        $count = $this->current();
        $this->open = null;
        $this->closeDialogs();

        if ($count !== null && $count->status === StockCount::DRAFT && Gate::allows('inventory.entry') && $this->counted !== []) {
            if (! $this->persist($count)) {
                $this->unsavedFor = $count->id;
                $this->toastError(__('The count was not saved - a figure needs fixing. Open it again to see which.'));

                return;
            }
        }

        $this->counted = [];
        $this->reasons = [];
    }

    public function saveProgress(): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $count = $this->current();
        if ($count === null || ! $this->persist($count)) {
            return;
        }

        $this->toast(__('Saved. You can carry on now or later.'));
    }

    public function submit(StockCountService $counts): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $count = $this->current();
        if ($count === null || ! $this->persist($count)) {
            return;
        }

        try {
            $counts->submit($count, $this->user());
        } catch (DomainRefusal $e) {
            $this->addError('sheet', $e->getMessage());

            return;
        }

        $this->toast(__('Count sent to be passed. The stock changes when it is passed.'));
        $this->openCount($count->id);
    }

    /** Write what was typed to the count; errors go on the boxes. */
    private function persist(StockCount $count): bool
    {
        $this->resetValidation();

        if ($count->status !== StockCount::DRAFT) {
            $this->addError('sheet', __('This count has been sent to be passed and cannot be changed.'));

            return false;
        }

        $keys = [];
        $lines = [];
        foreach ($this->counted as $key => $value) {
            $keys[] = (string) $key;
            $lines[] = [
                'item_variant_id' => (int) substr((string) $key, 1),
                'counted_qty' => trim((string) $value) === '' ? null : trim((string) $value),
                'reason' => trim((string) ($this->reasons[$key] ?? '')),
            ];
        }

        try {
            app(StockCountService::class)->saveCountLines($count, $lines, $this->user());
        } catch (ValidationException|DomainRefusal $e) {
            $errors = $e instanceof ValidationException
                ? array_map(fn (array $m) => $m[0], $e->errors())
                : [($e->field ?? '') => $e->getMessage()];

            foreach ($errors as $field => $message) {
                if (preg_match('/^lines\.(\d+)\.(\w+)$/', (string) $field, $m) && isset($keys[(int) $m[1]])) {
                    $this->addError(($m[2] === 'reason' ? 'reasons.' : 'counted.').$keys[(int) $m[1]], $message);
                } else {
                    $this->addError('sheet', $message);
                }
            }

            return false;
        }

        return true;
    }

    // ------------------------------------------------------------ approve / reject

    public function askApprove(): void
    {
        if ($this->mayApprove()) {
            $this->closeDialogs();
            $this->approving = true;
        }
    }

    public function askReject(): void
    {
        if ($this->mayApprove()) {
            $this->closeDialogs();
            $this->rejecting = true;
        }
    }

    public function closeDialogs(): void
    {
        $this->approving = false;
        $this->rejecting = false;
        $this->rejectReason = '';
        $this->resetValidation(['approve', 'reject', 'rejectReason']);
    }

    public function approve(StockCountService $counts): void
    {
        if (! $this->mayApprove() || ($count = $this->current()) === null) {
            return;
        }

        try {
            $done = $counts->approve($count, $this->user());
        } catch (DomainRefusal $e) {
            $this->addError('approve', __(':why Something used this stock after the count was taken. Refuse this count and count the store again.', ['why' => $e->getMessage()]));

            return;
        }

        $this->toast($done->stock_entry_id
            ? __('Count passed. The stock of :store is put right.', ['store' => $done->store->name])
            : __('Count passed. Everything matched - nothing to change.'));
        $this->openCount($done->id);
    }

    public function reject(StockCountService $counts): void
    {
        if (! $this->mayApprove() || ($count = $this->current()) === null) {
            return;
        }

        try {
            $counts->reject($count, $this->rejectReason, $this->user());
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'reason' ? 'rejectReason' : 'reject', $e->getMessage());

            return;
        }

        $this->toast(__('Count refused. Nothing in the stock changed. The store can be counted again.'));
        $this->openCount($count->id);
    }

    private function mayApprove(): bool
    {
        if (Gate::allows('inventory.approve')) {
            return true;
        }

        $this->toastError(__('This needs the “Pass or refuse store entries” permission.'));

        return false;
    }

    // ------------------------------------------------------------ helpers

    private function current(): ?StockCount
    {
        return $this->open !== null ? StockCount::query()->with('store')->find($this->open) : null;
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    private static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }

    #[Layout('components.layouts.app')]
    public function render(StockCountService $counts, InventoryMasterService $masters)
    {
        $count = $this->current();
        $sheet = [];
        $categories = [];
        $moved = [];
        $summary = ['lines' => 0, 'counted' => 0, 'differ' => 0, 'more' => 0, 'less' => 0];

        if ($count !== null) {
            $moved = array_flip($counts->movedSinceSnapshot($count));
            $term = mb_strtolower(trim($this->find));

            foreach ($counts->lines($count) as $line) {
                $key = 'v'.$line->item_variant_id;
                $item = $line->variant->item;
                $categoryName = $item->category?->name ?? __('No category');
                $categories[(int) ($item->category_id ?? 0)] = $categoryName;

                // What is typed now (draft) or what was saved (sent on).
                $typed = $count->status === StockCount::DRAFT
                    ? trim((string) ($this->counted[$key] ?? ''))
                    : ($line->counted_qty === null ? '' : self::trim((string) $line->counted_qty));
                $difference = $typed !== '' && is_numeric($typed) ? bcsub($typed, (string) $line->system_qty, 3) : null;

                $summary['lines']++;
                if ($typed !== '') {
                    $summary['counted']++;
                }
                if ($difference !== null && bccomp($difference, '0', 3) !== 0) {
                    $summary['differ']++;
                    $summary[bccomp($difference, '0', 3) > 0 ? 'more' : 'less']++;
                }

                if ($this->category !== null && (int) ($item->category_id ?? 0) !== $this->category) {
                    continue;
                }
                if ($term !== '' && ! str_contains(mb_strtolower($line->variant->label().' '.$item->code), $term)) {
                    continue;
                }
                if ($this->show === 'left' && $typed !== '') {
                    continue;
                }
                if ($this->show === 'differ' && ($difference === null || bccomp($difference, '0', 3) === 0)) {
                    continue;
                }

                $sheet[$categoryName][] = [
                    'key' => $key,
                    'label' => $line->variant->label(),
                    'code' => $item->code,
                    'unit' => $item->unit->code,
                    'system' => self::trim((string) $line->system_qty),
                    'counted' => $typed,
                    'difference' => $difference === null ? null : self::trim($difference),
                    'saved_difference' => $line->difference === null ? null : self::trim((string) $line->difference),
                    'reason' => (string) ($line->reason ?? ''),
                    'moved' => isset($moved[$line->item_variant_id]),
                ];
            }

            ksort($sheet);
            asort($categories);
        }

        return view('livewire.inventory.stock-counts', [
            'rows' => $counts->counts(['store_id' => $this->store, 'status' => $this->status ?: null])->paginate($this->rowsPerPage()),
            'stores' => $masters->storeOptions(),
            'count' => $count,
            'sheet' => $sheet,
            'categories' => $categories,
            'summary' => $summary,
            'movedCount' => count($moved),
            'canApprove' => Gate::allows('inventory.approve'),
        ]);
    }
}
