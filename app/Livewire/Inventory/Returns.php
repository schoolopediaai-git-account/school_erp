<?php

namespace App\Livewire\Inventory;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksRowsPerPage;
use App\Livewire\Inventory\Concerns\EditsStockLines;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryLine;
use App\Models\Inventory\StockLoan;
use App\Models\Student;
use App\Models\User;
use App\Services\Inventory\InventoryMasterService;
use App\Services\Inventory\StockService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Returns - Wapas aaya (inventory-module.md §5.4; M19-27 UI).
 *
 * Three choices at the top, one per source, each saved through
 * StockService::receiveReturn():
 *
 *   staff    "From staff / department": the Still out list (openLoans) with
 *            its filters. Take back opens a drawer with one holder's open
 *            loans, each with a quantity box (the whole of it to start with).
 *            "Mark lost" on a row closes the loan (closeLoan) after the app's
 *            own dialog has taken a note.
 *   student  "From a student": Class, then Section (two dropdowns), or a
 *            name; the student's returnable lines (returnableLines) in a
 *            drawer - how many, and money back or another size. Only the
 *            sizes the service would accept are offered: the same item, and
 *            for a sale the same price. A line added to the fees offers no
 *            money back (exchange only).
 *   vendor   "Back to the vendor": vendor, bill number and the shared line
 *            editor (mode 'out', against what the store holds).
 *
 * Today's returns sit under all three.
 */
class Returns extends Component
{
    use EditsStockLines, InteractsWithToasts, PicksRowsPerPage, WithPagination;

    public const STAFF = 'staff';

    public const STUDENT = 'student';

    public const VENDOR = 'vendor';

    /** Which of the three is showing. */
    #[Url(as: 'from')]
    public string $source = self::STAFF;

    // ---------------------------------------------------------- Still out filters

    #[Url]
    public ?int $store = null;

    /** A member of staff who has something out. */
    #[Url]
    public ?int $staff = null;

    /** A department (its code) that has something out. */
    #[Url]
    public string $department = '';

    #[Url]
    public bool $overdue = false;

    #[Url]
    public string $q = '';

    // ---------------------------------------------------------- Take back (staff / department)

    public bool $showTakeBack = false;

    /** 'staff:12' or 'department:SCIENCE' - whose loans the drawer lists. */
    public string $holder = '';

    /** @var array<int|string, string> loan id => how many come back */
    public array $loanQty = [];

    /** @var array{entry_date: string, store_id: string, notes: string} */
    public array $back = ['entry_date' => '', 'store_id' => '', 'notes' => ''];

    // ---------------------------------------------------------- Mark lost

    public ?int $losing = null;

    public string $lostNote = '';

    // ---------------------------------------------------------- From a student

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    #[Url(as: 'find')]
    public string $studentSearch = '';

    public ?int $studentId = null;

    /** @var array<int|string, array{qty: string, action: string}> sale line id => what comes back; action 'refund' or a size id */
    public array $studentLines = [];

    /** @var array{entry_date: string, store_id: string, refund_mode_code: string, payment_ref: string, notes: string} */
    public array $studentForm = ['entry_date' => '', 'store_id' => '', 'refund_mode_code' => '', 'payment_ref' => '', 'notes' => ''];

    // ---------------------------------------------------------- Back to the vendor

    public bool $showVendor = false;

    /** @var array<string, mixed> the vendor form; the line editor reads form.store_id */
    public array $form = [];

    public function mount(InventoryMasterService $masters): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $masters->ensureStarter();
        if (! in_array($this->source, [self::STAFF, self::STUDENT, self::VENDOR], true)) {
            $this->source = self::STAFF;
        }
        $this->resetVendorForm();
    }

    // ------------------------------------------------------------ the line editor (vendor)

    protected function stockLineMode(): string
    {
        return 'out';
    }

    protected function stockLineStoreId(): ?int
    {
        return ($this->form['store_id'] ?? '') !== '' ? (int) $this->form['store_id'] : null;
    }

    /** Going back to a vendor never comes back again: no "Back by". */
    protected function stockLineShowsDueBack(): bool
    {
        return false;
    }

    /** A new item has nothing in the store to send back. */
    protected function stockLineAllowsQuickItem(): bool
    {
        return false;
    }

    // ------------------------------------------------------------ choosing

    public function choose(string $source): void
    {
        $this->source = in_array($source, [self::STAFF, self::STUDENT, self::VENDOR], true) ? $source : self::STAFF;
        $this->closeAll();
        $this->resetValidation();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['store', 'staff', 'department', 'overdue', 'q'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['store', 'staff', 'department', 'overdue', 'q']);
        $this->resetPage();
    }

    // ------------------------------------------------------------ take back

    /** Open the drawer - for one holder (from a row) or to choose one. */
    public function startTakeBack(string $holder = ''): void
    {
        $this->closeAll();
        $this->back = ['entry_date' => Carbon::today()->toDateString(), 'store_id' => '', 'notes' => ''];
        $this->showTakeBack = true;
        $this->pickHolder($holder);
    }

    public function updatedHolder(string $value): void
    {
        $this->pickHolder($value);
    }

    /** The holder's open loans, each filled with all of what is still out. */
    private function pickHolder(string $holder): void
    {
        $this->resetValidation();
        $this->loanQty = [];
        $this->holder = array_key_exists($holder, $this->holderOptions()) ? $holder : '';

        $loans = $this->holderLoans();
        foreach ($loans as $loan) {
            $this->loanQty[(int) $loan->id] = self::trim($loan->outstanding());
        }

        $first = $loans->first();
        $this->back['store_id'] = (string) ($first->store_id ?? $this->defaultStore());
    }

    public function closeTakeBack(): void
    {
        $this->showTakeBack = false;
        $this->holder = '';
        $this->loanQty = [];
        $this->resetValidation();
    }

    public function saveTakeBack(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);
        $this->resetValidation();

        if ($this->holder === '') {
            $this->addError('holder', __('Choose who is giving it back.'));

            return;
        }

        $lines = [];
        $keys = [];
        foreach ($this->holderLoans() as $loan) {
            $qty = trim((string) ($this->loanQty[(int) $loan->id] ?? ''));
            if ($qty === '' || (is_numeric($qty) && (float) $qty == 0.0)) {
                continue;
            }
            $keys[count($lines)] = 'loanQty.'.$loan->id;
            $lines[] = ['stock_loan_id' => (int) $loan->id, 'qty' => $qty];
        }

        if ($lines === []) {
            $this->addError('back.lines', __('Put how many came back against at least one thing.'));

            return;
        }

        [$kind] = explode(':', $this->holder, 2);

        try {
            $entry = $stock->receiveReturn([
                'entry_date' => $this->back['entry_date'],
                'store_id' => $this->back['store_id'] !== '' ? (int) $this->back['store_id'] : null,
                'return_from' => $kind === 'staff' ? StockEntry::FROM_STAFF : StockEntry::FROM_DEPARTMENT,
                'notes' => $this->back['notes'],
                'lines' => $lines,
            ], $this->user());
        } catch (ValidationException|DomainRefusal $e) {
            $this->showRefusal($e, $keys, 'back');

            return;
        }

        $this->toast(__(':number saved. Stock is back in the store.', ['number' => $entry->number]));
        $this->closeTakeBack();
    }

    // ------------------------------------------------------------ mark lost

    public function askLost(int $loanId): void
    {
        $this->losing = StockLoan::query()->open()->whereKey($loanId)->exists() ? $loanId : null;
        $this->lostNote = '';
        $this->resetValidation(['lostNote', 'lost']);

        if ($this->losing === null) {
            $this->toastError(__('This is not out any more.'));
        }
    }

    public function cancelLost(): void
    {
        $this->losing = null;
        $this->lostNote = '';
        $this->resetValidation(['lostNote', 'lost']);
    }

    public function markLost(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $loan = $this->losing ? StockLoan::query()->with('variant.item.unit')->find($this->losing) : null;
        if ($loan === null) {
            $this->cancelLost();

            return;
        }

        try {
            $stock->closeLoan($loan, $this->lostNote, $this->user());
        } catch (DomainRefusal $e) {
            $this->addError($e->field === 'note' ? 'lostNote' : 'lost', $e->getMessage());

            return;
        }

        $this->toast(__('“:item” marked lost. It is off the Still out list.', ['item' => $loan->variant->label()]));
        $this->cancelLost();
        if (isset($this->loanQty[$loan->id])) {
            $this->pickHolder($this->holder);
        }
    }

    // ------------------------------------------------------------ from a student

    /** A new class always starts with no section chosen. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    public function pickStudent(int $id): void
    {
        if (! Student::query()->whereKey($id)->exists()) {
            $this->toastError(__('Choose the student from the list.'));

            return;
        }

        $this->closeAll();
        $this->studentId = $id;
        $this->studentForm = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) $this->defaultStore(),
            'refund_mode_code' => '',
            'payment_ref' => '',
            'notes' => '',
        ];

        $this->studentLines = [];
        foreach ($this->returnable() as $line) {
            $this->studentLines[$line['line_id']] = [
                'qty' => '',
                'action' => $line['exchange_only'] ? '' : 'refund',
            ];
        }
    }

    public function closeStudent(): void
    {
        $this->studentId = null;
        $this->studentLines = [];
        $this->resetValidation();
    }

    public function saveStudent(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);
        $this->resetValidation();

        if ($this->studentId === null) {
            return;
        }

        $options = $this->exchangeOptions($this->returnable());
        $lines = [];
        $keys = [];
        $refund = false;

        foreach ($this->returnable() as $line) {
            $id = $line['line_id'];
            $typed = $this->studentLines[$id] ?? ['qty' => '', 'action' => ''];
            $qty = trim((string) $typed['qty']);

            if ($qty === '' || (is_numeric($qty) && (float) $qty == 0.0)) {
                continue;
            }

            $action = (string) $typed['action'];
            if ($action === 'refund' && $line['exchange_only']) {
                $action = '';
            }
            if ($action !== 'refund' && ! array_key_exists((int) $action, $options[$id] ?? [])) {
                $this->addError("studentLines.{$id}.action", $line['exchange_only']
                    ? __('Choose the size it is exchanged for.')
                    : __('Choose money back, or the size it is exchanged for.'));

                continue;
            }

            $keys[count($lines)] = "studentLines.{$id}";
            $lines[] = array_filter([
                'return_of_line_id' => $id,
                'qty' => $qty,
                'exchange_variant_id' => $action === 'refund' ? null : (int) $action,
            ], fn ($v) => $v !== null);
            $refund = $refund || $action === 'refund';
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        if ($lines === []) {
            $this->addError('studentForm.lines', __('Put how many came back against at least one thing.'));

            return;
        }

        try {
            $entry = $stock->receiveReturn([
                'entry_date' => $this->studentForm['entry_date'],
                'store_id' => $this->studentForm['store_id'] !== '' ? (int) $this->studentForm['store_id'] : null,
                'return_from' => StockEntry::FROM_STUDENT,
                'student_id' => $this->studentId,
                'refund_mode_code' => $refund && $this->studentForm['refund_mode_code'] !== '' ? $this->studentForm['refund_mode_code'] : null,
                'payment_ref' => $refund ? $this->studentForm['payment_ref'] : null,
                'notes' => $this->studentForm['notes'],
                'lines' => $lines,
            ], $this->user());
        } catch (ValidationException|DomainRefusal $e) {
            $this->showRefusal($e, $keys, 'studentForm', '.qty');

            return;
        }

        $this->toast(bccomp((string) $entry->total_amount, '0', 2) > 0
            ? __(':number saved. Hand back :amount.', ['number' => $entry->number, 'amount' => Money::rupees((float) $entry->total_amount)])
            : __(':number saved. Stock is back in the store.', ['number' => $entry->number]));
        $this->closeStudent();
    }

    // ------------------------------------------------------------ back to the vendor

    public function startVendor(): void
    {
        $this->closeAll();
        $this->resetVendorForm();
        $this->showVendor = true;
    }

    public function closeVendor(): void
    {
        $this->showVendor = false;
    }

    public function updatedFormStoreId(): void
    {
        $this->refreshStockLines();
    }

    public function saveVendor(StockService $stock): void
    {
        abort_unless(Gate::allows('inventory.entry'), 403);

        $entry = $this->postStockLines(fn (array $lines) => $stock->receiveReturn([
            'entry_date' => $this->form['entry_date'],
            'store_id' => $this->form['store_id'] !== '' ? (int) $this->form['store_id'] : null,
            'return_from' => StockEntry::FROM_VENDOR,
            'vendor_ledger_id' => $this->form['vendor_ledger_id'] !== '' ? (int) $this->form['vendor_ledger_id'] : null,
            'bill_no' => $this->form['bill_no'],
            'notes' => $this->form['notes'],
            'lines' => $lines,
        ], $this->user()));

        if ($entry === null) {
            return;
        }

        $this->toast(__(':number saved. Stock is down.', ['number' => $entry->number]));
        $this->resetVendorForm();
    }

    // ------------------------------------------------------------ helpers

    private function closeAll(): void
    {
        $this->showTakeBack = false;
        $this->holder = '';
        $this->loanQty = [];
        $this->studentId = null;
        $this->studentLines = [];
        $this->showVendor = false;
        $this->losing = null;
        $this->lostNote = '';
    }

    private function resetVendorForm(): void
    {
        $this->form = [
            'entry_date' => Carbon::today()->toDateString(),
            'store_id' => (string) $this->defaultStore(),
            'vendor_ledger_id' => '',
            'bill_no' => '',
            'notes' => '',
        ];
        $this->showVendor = false;
        $this->resetStockLines();
        $this->resetValidation();
    }

    private function defaultStore(): string
    {
        $masters = app(InventoryMasterService::class);

        return (string) ($masters->ensureStarter()->default_store_id ?? array_key_first($masters->storeOptions()) ?? '');
    }

    /**
     * Put a refusal on the box it is about: a line's error on that line's
     * row, a header field's on the field, anything else above the form.
     *
     * @param  array<int, string>  $keys  index of the line sent => its row's error key
     */
    private function showRefusal(ValidationException|DomainRefusal $e, array $keys, string $form, string $suffix = ''): void
    {
        $errors = $e instanceof ValidationException
            ? array_map(fn (array $m) => $m[0], $e->errors())
            : [($e->field ?? '') => $e->getMessage()];

        foreach ($errors as $field => $message) {
            $field = (string) $field;

            if (preg_match('/^lines\.(\d+)\.(\w+)$/', $field, $m) && isset($keys[(int) $m[1]])) {
                $key = $keys[(int) $m[1]];
                $this->addError(str_starts_with($key, 'loanQty') ? $key : $key.($m[2] === 'exchange_variant_id' ? '.action' : $suffix), $message);
            } elseif ($field === '' || str_starts_with($field, 'lines')) {
                $this->addError($form.'.refused', $message);
            } else {
                $this->addError($form.'.'.$field, $message);
            }
        }
    }

    /**
     * Who has something out: staff and departments, for the filters and the
     * Take back drawer.
     *
     * @return array<string, string> 'staff:12' | 'department:CODE' => name
     */
    private function holderOptions(): array
    {
        $lookups = app(LookupCatalogue::class);
        $staff = [];
        $departments = [];

        $holders = StockLoan::query()->open()
            ->select(['staff_id', 'department_id'])->distinct()
            ->with(['staff:id,first_name,middle_name,last_name', 'department:id,name'])
            ->get();

        foreach ($holders as $loan) {
            if ($loan->staff_id !== null) {
                $staff['staff:'.$loan->staff_id] = (string) ($loan->staff?->fullName() ?? __('Staff #:id', ['id' => $loan->staff_id]));
            } elseif ($loan->department_id !== null && ($code = $lookups->code((int) $loan->department_id)) !== null) {
                $departments['department:'.$code] = (string) ($loan->department->name ?? $code);
            }
        }

        asort($staff);
        asort($departments);

        return $staff + $departments;
    }

    /** @return Collection<int, StockLoan> */
    private function holderLoans(): Collection
    {
        if ($this->holder === '') {
            return collect();
        }

        [$kind, $id] = explode(':', $this->holder, 2);

        return app(StockService::class)->openLoans($kind === 'staff' ? ['staff_id' => (int) $id] : ['department_code' => $id])->get()->toBase();
    }

    /**
     * What this student can bring back.
     *
     * @return list<array{line_id: int, entry_id: int, number: string, date: string, payment: string|null, item_id: int, item_variant_id: int, label: string, unit: string, qty_left: string, sale_rate: string, exchange_only: bool}>
     */
    private function returnable(): array
    {
        return $this->studentId !== null ? app(StockService::class)->returnableLines($this->studentId) : [];
    }

    /**
     * The sizes each line may be exchanged for - what receiveReturn() would
     * accept: another active size of the same item, and for a sale (paid now
     * or to fees) one at the same price. With what the store holds of it.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<int, array<int, string>> sale line id => size id => label
     */
    private function exchangeOptions(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $stock = app(StockService::class);
        $variants = ItemVariant::query()->where('is_active', true)
            ->whereIn('item_id', array_unique(array_column($lines, 'item_id')))
            ->whereHas('item', fn ($q) => $q->where('is_active', true))
            ->with('item.unit')->orderBy('sort_order')->orderBy('id')->get();
        $storeId = (int) ($this->studentForm['store_id'] ?: 0);
        $held = $storeId > 0 ? $stock->stockFor($variants->pluck('id')->map(fn ($id) => (int) $id)->all(), $storeId) : [];

        $options = [];
        foreach ($lines as $line) {
            $options[$line['line_id']] = [];
            $samePrice = in_array($line['payment'], [StockEntry::PAY_NOW, StockEntry::PAY_FEE_DUES], true);

            foreach ($variants as $v) {
                if ((int) $v->item_id !== $line['item_id'] || (int) $v->id === $line['item_variant_id']) {
                    continue;
                }
                if ($samePrice) {
                    $price = $stock->saleRate($v);
                    if ($price === null || bccomp($price, (string) $line['sale_rate'], 2) !== 0) {
                        continue;
                    }
                }

                $options[$line['line_id']][(int) $v->id] = __('Exchange for :size (:n in stock)', [
                    'size' => $v->size !== '' ? $v->size : $v->label(),
                    'n' => self::trim((string) ($held[$v->id] ?? '0')),
                ]);
            }
        }

        return $options;
    }

    /**
     * Students for the picker: a name or admission number of two letters or
     * more, or a class (and section) to walk down.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Student>
     */
    private function studentMatches()
    {
        $typed = mb_strlen(trim($this->studentSearch)) >= 2;

        if (! $typed && ! $this->class) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        $term = '%'.addcslashes(trim($this->studentSearch), '%_\\').'%';
        $sessionId = app(SchoolContext::class)->sessionId();

        return Student::query()
            ->when($typed, fn ($query) => $query->where(fn ($q) => $q->where('first_name', 'like', $term)
                ->orWhere('last_name', 'like', $term)
                ->orWhere('admission_no', 'like', $term)))
            ->when($this->class, fn ($query) => $query->whereHas('enrollments', fn ($e) => $e
                ->where('academic_session_id', $sessionId)
                ->where('school_class_id', $this->class)
                ->when($this->section, fn ($e) => $e->where('section_id', $this->section))))
            ->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])
            ->orderBy('first_name')->orderBy('last_name')
            ->limit($typed ? 12 : 80)
            ->get();
    }

    /**
     * Today's returns, for the page body.
     *
     * @return list<array{id: int, number: string, from: string, items: string, value: string, by: string, reversed: bool}>
     */
    private function todayRows(StockService $stock): array
    {
        return $stock->entriesOn(Carbon::today()->toDateString(), [StockEntry::RETURN])
            ->map(function (StockEntry $e) {
                $items = $e->lines->map(fn (StockEntryLine $l) => $l->variant->label().' × '.self::trim((string) $l->qty).' '.$l->unit->code);

                return [
                    'id' => (int) $e->id,
                    'number' => $e->number,
                    'from' => match ($e->return_from) {
                        StockEntry::FROM_STUDENT => __('From :name', ['name' => $e->student?->fullName() ?? __('a student')]),
                        StockEntry::FROM_VENDOR => __('To :name', ['name' => $e->vendor?->name ?? __('the shop')]),
                        default => __('From :name', ['name' => $e->staff?->fullName() ?? $e->department->name ?? '—']),
                    },
                    'items' => $items->take(3)->implode(', ').($items->count() > 3 ? ' '.__('+:n more', ['n' => $items->count() - 3]) : ''),
                    'value' => $e->return_from === StockEntry::FROM_STUDENT && bccomp((string) $e->total_amount, '0', 2) > 0
                        ? __(':amount handed back', ['amount' => Money::rupees((float) $e->total_amount)])
                        : '',
                    'by' => (string) ($e->creator?->name ?? ''),
                    'reversed' => $e->isReversed(),
                ];
            })->values()->all();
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
    public function render(InventoryMasterService $masters, StockService $stock, LookupCatalogue $lookups)
    {
        $stores = $masters->storeOptions();
        $holders = $this->holderOptions();
        $loans = null;
        $student = null;
        $returnable = [];

        if ($this->source === self::STAFF) {
            $loans = $stock->openLoans([
                'store_id' => $this->store,
                'staff_id' => $this->staff,
                'department_code' => $this->department !== '' ? $this->department : null,
                'overdue' => $this->overdue,
                'q' => $this->q,
            ])->paginate($this->rowsPerPage());
        }

        if ($this->studentId !== null) {
            $sessionId = app(SchoolContext::class)->sessionId();
            $student = Student::query()->with(['enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass', 'section'])])->find($this->studentId);
            $returnable = $this->returnable();
        }

        $losingLoan = $this->losing ? StockLoan::query()->with(['variant.item.unit', 'staff', 'department'])->find($this->losing) : null;

        return view('livewire.inventory.returns', [
            'stores' => $stores,
            'holders' => $holders,
            'staffHolders' => collect($holders)->filter(fn ($n, $k) => str_starts_with((string) $k, 'staff:'))
                ->mapWithKeys(fn ($n, $k) => [(int) substr((string) $k, 6) => $n])->all(),
            'departmentHolders' => collect($holders)->filter(fn ($n, $k) => str_starts_with((string) $k, 'department:'))
                ->mapWithKeys(fn ($n, $k) => [substr((string) $k, 11) => $n])->all(),
            'loans' => $loans,
            'holderLoans' => $this->showTakeBack ? $this->holderLoans() : collect(),
            'losingLoan' => $losingLoan,
            'classes' => $this->source === self::STUDENT ? app(ClassSectionOptions::class)->classes() : [],
            'sections' => $this->source === self::STUDENT ? app(ClassSectionOptions::class)->sections($this->class) : [],
            'matches' => $this->source === self::STUDENT ? $this->studentMatches() : collect(),
            'student' => $student,
            'returnable' => $returnable,
            'exchangeOptions' => $this->exchangeOptions($returnable),
            'modes' => $student ? $lookups->options('payment_mode') : [],
            'vendors' => $this->showVendor ? $masters->vendorOptions() : [],
            'today' => $this->todayRows($stock),
            'trim' => fn ($q) => self::trim((string) $q),
        ]);
    }
}
