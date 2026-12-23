<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Models\AcademicSession;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockHandoverDue;
use App\Models\Student;
use App\Models\User;
use App\Services\Inventory\HandoverDueService;
use App\Services\Inventory\InventoryKitService;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Still to give (Dena baaki, inventory-module.md §5.9; M19-35).
 *
 * The kits paid for through fees and not yet handed over, one block per
 * student: what is still owed of each item, the fee receipt that paid for
 * it, and any flag (receipt cancelled, refund made) in amber with its note.
 *
 * "Give" opens a drawer with the student's open dues (HandoverDueService::
 * duesFor): a size for each - the size noted for the child, else the item's
 * only size - with what the store holds of every size, and how many (all
 * that is left, by default). Untick a line, or lower its count, to give part
 * now; the rest stays owed. Save is StockService::handOver(); a size the
 * store does not have is refused by the service and the refusal shows on
 * that line, never dropped quietly.
 *
 * "Keep this size" notes a size without giving (noteSize), so "What to
 * order" counts by it. "Cancel" (not owed any more) asks a reason in the
 * app's own dialog. "Clear flag" once the school has looked.
 *
 * Thin (ADR-002): every rule is the two services'. Class and Section are two
 * dropdowns, as everywhere; the filters live in the URL.
 */
class HandoverDues extends Component
{
    use InteractsWithToasts, PicksRowsPerPage, WithPagination;

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url]
    public ?int $kit = null;

    #[Url]
    public ?int $item = null;

    #[Url]
    public bool $flagged = false;

    #[Url]
    public string $q = '';

    /** The student the Give drawer is open for. */
    public ?int $giving = null;

    /**
     * The Give form: lines keyed by due id - on (give it now), variant (the
     * size, as a select sends it) and qty.
     *
     * @var array{entry_date: string, store_id: string, notes: string, lines: array<int, array{on: bool, variant: string, qty: string}>}
     */
    public array $give = ['entry_date' => '', 'store_id' => '', 'notes' => '', 'lines' => []];

    /** The handover just saved - its number and slip stay on the page after the toast. */
    public ?int $savedId = null;

    public string $savedNumber = '';

    /** The due the Cancel dialog is open for. */
    public ?int $cancelling = null;

    public string $reason = '';

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['class', 'section', 'kit', 'item', 'flagged', 'q'], true)) {
            $this->resetPage();
        }
    }

    /** A new class always starts with no section chosen. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section', 'kit', 'item', 'flagged', 'q']);
        $this->resetPage();
    }

    /**
     * The "Check first" tile: only the lines to check; a second click shows
     * every student again (owner, 2026-12-13). The same switch as the
     * "Only the ones to check" box, so the two always agree.
     */
    public function showFlagged(): void
    {
        $this->flagged = ! $this->flagged;
        $this->resetPage();

        if ($this->flagged) {
            $this->js("document.getElementById('card-list')?.scrollIntoView({ behavior: 'smooth', block: 'start' })");
        }
    }

    /** The "Showing: …" label over the list - the picked tile's name, or null. */
    public function cardLabel(): ?string
    {
        return $this->flagged ? __('Check first') : null;
    }

    /** "Show all" on that label. */
    public function clearCard(): void
    {
        $this->flagged = false;
        $this->resetPage();
    }

    // ------------------------------------------------------------ give

    public function startGive(int $studentId, HandoverDueService $dues, InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $open = $dues->duesFor($studentId);
        if ($open->isEmpty()) {
            $this->toastError(__('Nothing is still to be given to this student.'));

            return;
        }

        $lines = [];
        foreach ($open as $due) {
            $lines[(int) $due->id] = [
                'on' => true,
                'variant' => (string) ($this->defaultVariant($due) ?? ''),
                'qty' => self::trim($due->outstanding()),
            ];
        }

        $this->give = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) ($masters->ensureStarter()->default_store_id ?? array_key_first($masters->storeOptions()) ?? ''),
            'notes' => '',
            'lines' => $lines,
        ];
        $this->giving = $studentId;
        $this->resetValidation();
    }

    public function closeGive(): void
    {
        $this->giving = null;
        $this->give = ['entry_date' => '', 'store_id' => '', 'notes' => '', 'lines' => []];
        $this->resetValidation();
    }

    public function saveGive(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        if ($this->giving === null) {
            return;
        }

        $this->resetValidation();

        // The ticked lines, in the order shown; $sent[i] names the due of line i.
        $sent = [];
        $lines = [];
        foreach ($this->give['lines'] as $dueId => $line) {
            if (! ($line['on'] ?? false)) {
                continue;
            }
            if (($line['variant'] ?? '') === '') {
                $this->addError("give.lines.{$dueId}.variant", __('Choose the size given.'));

                continue;
            }
            $sent[] = (int) $dueId;
            $lines[] = ['stock_handover_due_id' => (int) $dueId, 'item_variant_id' => (int) $line['variant'], 'qty' => trim((string) ($line['qty'] ?? ''))];
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }
        if ($lines === []) {
            $this->addError('give.lines', __('Tick at least one thing to give.'));

            return;
        }

        $data = [
            'entry_date' => $this->give['entry_date'],
            'store_id' => $this->give['store_id'] !== '' ? (int) $this->give['store_id'] : null,
            'student_id' => $this->giving,
            'notes' => $this->give['notes'] !== '' ? $this->give['notes'] : null,
            'lines' => $lines,
        ];

        try {
            $entry = $stock->handOver($data, $this->user());
        } catch (DomainRefusal $refusal) {
            $this->addError($this->fieldFor((string) $refusal->field, $sent), $refusal->getMessage());

            return;
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $field => $messages) {
                $this->addError($this->fieldFor($field, $sent), $messages[0]);
            }

            return;
        }

        $name = Student::query()->find($this->giving)?->fullName() ?? '';
        $this->closeGive();
        $this->savedId = $entry->id;
        $this->savedNumber = $entry->number;
        $this->toast(__(':number saved. Handed over to :name.', ['number' => $entry->number, 'name' => $name]));
    }

    public function dismissSaved(): void
    {
        $this->savedId = null;
        $this->savedNumber = '';
    }

    /** "Keep this size" - the size chosen on a line, noted for the child without giving. */
    public function keepSize(int $dueId, HandoverDueService $dues): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $due = $this->openDue($dueId);
        if ($due === null) {
            return;
        }

        $variant = (string) ($this->give['lines'][$dueId]['variant'] ?? '');

        try {
            $dues->noteSize($due, $variant !== '' ? (int) $variant : null, $this->user());
        } catch (DomainRefusal $refusal) {
            $this->addError("give.lines.{$dueId}.variant", $refusal->getMessage());

            return;
        }

        $this->resetValidation("give.lines.{$dueId}.variant");
        $this->toast($variant !== ''
            ? __('Size :size noted for :item.', ['size' => ItemVariant::query()->find((int) $variant)?->size ?: __('(no size)'), 'item' => $due->item->name])
            : __('Size taken off :item.', ['item' => $due->item->name]));
    }

    // ------------------------------------------------------------ cancel, flags

    public function askCancel(int $dueId): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        if ($this->openDue($dueId) === null) {
            return;
        }

        $this->cancelling = $dueId;
        $this->reason = '';
        $this->resetValidation();
    }

    public function closeCancel(): void
    {
        $this->cancelling = null;
        $this->reason = '';
        $this->resetValidation(['reason', 'cancel']);
    }

    public function cancelDue(HandoverDueService $dues): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $due = $this->cancelling !== null ? StockHandoverDue::query()->find($this->cancelling) : null;
        if ($due === null) {
            $this->closeCancel();

            return;
        }

        try {
            $dues->cancelDue($due, $this->reason, $this->user());
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'reason' ? 'reason' : 'cancel', $refusal->getMessage());

            return;
        }

        $this->closeCancel();
        $this->toast(__('“:item” is no longer owed.', ['item' => $due->item->name]));
    }

    public function clearFlag(int $dueId, HandoverDueService $dues): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $due = StockHandoverDue::query()->find($dueId);
        if ($due === null || $due->flag === null) {
            return;
        }

        $dues->clearFlag($due, $this->user());
        $this->toast(__('“:item” marked as checked.', ['item' => $due->item->name]));
    }

    // ------------------------------------------------------------ reading

    #[Layout('components.layouts.app')]
    public function render(HandoverDueService $dues, InventoryKitService $kits, InventoryMasterService $masters, StockService $stock)
    {
        $kitList = $kits->kits(null, false);
        $stores = $masters->storeOptions();

        $students = $this->studentPage($dues);
        $rows = $students->isEmpty()
            ? collect()
            : $this->query($dues)->whereIn('student_id', $students->getCollection()->pluck('id'))->get()->groupBy('student_id');

        $drawer = $this->giving !== null ? $this->drawer($dues, $stock) : null;
        $cancelDue = $this->cancelling !== null ? StockHandoverDue::query()->with(['item.unit', 'student'])->find($this->cancelling) : null;

        return view('livewire.inventory.handover-dues', [
            'students' => $students,
            'rows' => $rows,
            'tiles' => $this->tiles($dues),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'kits' => $kitList->pluck('name', 'id')->all(),
            'items' => $kitList->flatMap(fn ($k) => $k->lines)->mapWithKeys(fn ($l) => [(int) $l->item_id => (string) $l->item?->name])->sort()->all(),
            'stores' => $stores,
            'drawer' => $drawer,
            'cancelDue' => $cancelDue,
            'hasFilters' => $this->class !== null || $this->section !== null || $this->kit !== null || $this->item !== null || $this->flagged || trim($this->q) !== '',
            'anyDues' => StockHandoverDue::query()->exists(),
            // Each row says its session: an open due of an earlier session
            // carries forward onto this list (HandoverDueService::openDues).
            'sessionNames' => $this->sessionNames($rows),
            'currentSessionId' => app(SchoolContext::class)->sessionId(),
        ]);
    }

    /**
     * The names of the sessions the shown dues belong to, by id.
     *
     * @param  \Illuminate\Support\Collection<int|string, Collection<int, StockHandoverDue>>  $rows
     * @return array<int, string>
     */
    private function sessionNames($rows): array
    {
        $ids = $rows->flatten()->pluck('academic_session_id')->filter()->unique()->values()->all();

        return $ids === [] ? [] : AcademicSession::query()->whereIn('id', $ids)->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])->all();
    }

    /**
     * The filtered dues: open ones, or - with "Flagged only" - every flagged
     * one, since a kit given in full before its receipt was cancelled is
     * closed and still needs a look.
     *
     * @return Builder<StockHandoverDue>
     */
    private function query(HandoverDueService $dues, ?bool $flagged = null): Builder
    {
        $flagged ??= $this->flagged;

        return $dues->openDues([
            'class_id' => $this->class,
            'section_id' => $this->section,
            'kit_id' => $this->kit,
            'item_id' => $this->item,
            'flagged' => $flagged,
            'include_closed' => $flagged,
        ])->when(trim($this->q) !== '', fn (Builder $q) => $q->whereIn('student_id', Student::query()->search($this->q)->select('id')));
    }

    /**
     * One page of the students the filters leave, by name.
     *
     * @return LengthAwarePaginator<int, Student>
     */
    private function studentPage(HandoverDueService $dues): LengthAwarePaginator
    {
        $sessionId = app(SchoolContext::class)->sessionId();

        return Student::query()
            ->whereIn('id', $this->query($dues)->reorder()->setEagerLoads([])->select('student_id'))
            ->with(['photo', 'enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->paginate($this->rowsPerPage());
    }

    /** @return array{students: int, items: string, flagged: int} */
    private function tiles(HandoverDueService $dues): array
    {
        $open = $this->query($dues, false)->reorder()->setEagerLoads([]);

        return [
            'students' => (int) (clone $open)->distinct()->count('student_id'),
            'items' => bcadd((string) ((clone $open)->sum(DB::raw('qty_due - qty_given')) ?? '0'), '0', 3),
            'flagged' => $this->query($dues, true)->reorder()->setEagerLoads([])->count(),
        ];
    }

    /**
     * The Give drawer: the student, and each open due with its sizes and
     * what the chosen store holds of each.
     *
     * @return array{student: Student|null, lines: list<array{due: StockHandoverDue, variants: list<array{id: int, size: string, stock: string}>}>}|null
     */
    private function drawer(HandoverDueService $dues, StockService $stock): ?array
    {
        $open = $dues->duesFor((int) $this->giving);
        if ($open->isEmpty()) {
            return null;
        }

        $variantIds = $open->flatMap(fn (StockHandoverDue $d) => $d->item->variants->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values()->all();
        $held = $this->give['store_id'] !== '' ? $stock->stockFor($variantIds, (int) $this->give['store_id']) : [];

        $sessionId = app(SchoolContext::class)->sessionId();

        return [
            'student' => Student::query()->with(['photo', 'enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])->find($this->giving),
            'lines' => $open->map(fn (StockHandoverDue $d) => [
                'due' => $d,
                'variants' => $d->item->variants->sortBy([['sort_order', 'asc'], ['id', 'asc']])->map(fn (ItemVariant $v) => [
                    'id' => (int) $v->id,
                    'size' => (string) $v->size,
                    'stock' => bcadd((string) ($held[$v->id] ?? '0'), '0', 3),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** The noted size, else the item's only (or default) size, else none. */
    private function defaultVariant(StockHandoverDue $due): ?int
    {
        /** @var Collection<int, ItemVariant> $variants */
        $variants = $due->item->variants;

        if ($due->item_variant_id !== null && $variants->contains('id', $due->item_variant_id)) {
            return (int) $due->item_variant_id;
        }
        if ($variants->count() === 1) {
            return (int) $variants->first()->id;
        }

        $default = $variants->firstWhere('is_default', true);

        return $default !== null ? (int) $default->id : null;
    }

    /** A service field ("lines.2.qty") as the drawer names it ("give.lines.<due>.qty"). @param list<int> $sent */
    private function fieldFor(string $field, array $sent): string
    {
        if (preg_match('/^lines\.(\d+)\.(\w+)$/', $field, $m) === 1 && isset($sent[(int) $m[1]])) {
            $column = in_array($m[2], ['item_variant_id', 'stock_handover_due_id'], true) ? 'variant' : 'qty';

            return "give.lines.{$sent[(int) $m[1]]}.{$column}";
        }

        return match ($field) {
            'entry_date' => 'give.entry_date',
            'store_id' => 'give.store_id',
            'notes' => 'give.notes',
            default => 'give',
        };
    }

    private function openDue(int $dueId): ?StockHandoverDue
    {
        $due = StockHandoverDue::query()->with('item')->find($dueId);

        if ($due === null || $due->status !== StockHandoverDue::OPEN) {
            $this->toastError(__('This is not owed any more.'));

            return null;
        }

        return $due;
    }

    private function user(): User
    {
        /** @var User */
        return auth()->user();
    }

    public static function trim(string $qty): string
    {
        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}
