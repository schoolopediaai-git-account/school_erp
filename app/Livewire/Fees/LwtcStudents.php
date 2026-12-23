<?php

namespace App\Livewire\Fees;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\LwtcReceipt;
use App\Models\LwtcStudent;
use App\Services\FeeCompanyService;
use App\Services\LwtcListQuery;
use App\Services\LwtcService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Fees\Money;
use App\Support\Lists\PageSizes;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fees -> LWTC students (Left Without TC, owner 2026-10-24).
 *
 * A student who took admission but neither pays nor comes is marked LWTC on
 * the Students list. Here the school types what each of them owes, records
 * money as it comes (part payments allowed, each with its own receipt),
 * prints or cancels a receipt, and makes a student active again.
 *
 * The page holds the filters and the open form; LwtcListQuery reads the list
 * and LwtcService makes every change. Each button asks for its own ability
 * on the server: students.lwtc for the due and Make active again (the page
 * itself), fees.lwtc.collect for Receive, fees.receipt.cancel for Cancel.
 */
class LwtcStudents extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $section = null;

    /** open, or reactivated (made active again). */
    #[Url]
    public string $state = LwtcListQuery::OPEN;

    #[Url]
    public string $sort = 'marked';

    #[Url]
    public string $dir = 'desc';

    #[Url]
    public int $perPage = PageSizes::DEFAULT;

    /** The row whose due is being typed (small modal). */
    public ?int $dueFor = null;

    public string $dueAmount = '';

    /** The row money is being received for (drawer). */
    public ?int $receiveFor = null;

    public string $amount = '';

    /** Y-m-d and H:i, put together as received_at. */
    public string $receivedOn = '';

    public string $receivedTime = '';

    public string $modeCode = 'CASH';

    public string $depositLedgerId = '';

    public string $reference = '';

    public string $note = '';

    /** The row whose receipts are open (drawer). */
    public ?int $historyFor = null;

    /** The receipt Cancel is asking about, and why. */
    public ?int $cancelReceipt = null;

    public string $cancelReason = '';

    /** The row Make active again is asking about. */
    public ?int $reactivateFor = null;

    public function mount(): void
    {
        $this->authorize('students.lwtc');

        $this->perPage = PageSizes::valid($this->perPage);
        $this->state = in_array($this->state, [LwtcListQuery::OPEN, LwtcListQuery::REACTIVATED], true) ? $this->state : LwtcListQuery::OPEN;
        $this->sort = in_array($this->sort, LwtcListQuery::SORTS, true) ? $this->sort : 'marked';
        $this->dir = $this->dir === 'asc' ? 'asc' : 'desc';

        if ($this->section && ! array_key_exists($this->section, app(ClassSectionOptions::class)->sections($this->class))) {
            $this->section = null;
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'perPage' && ! in_array($this->perPage, PageSizes::OPTIONS, true)) {
            $this->perPage = PageSizes::DEFAULT;
        }

        // A new class brings its own sections; the old one's is always dropped.
        if ($property === 'class') {
            $this->section = null;
        }

        if ($property === 'state' && ! in_array($this->state, [LwtcListQuery::OPEN, LwtcListQuery::REACTIVATED], true)) {
            $this->state = LwtcListQuery::OPEN;
        }

        if (in_array($property, ['search', 'class', 'section', 'state', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function sortOn(string $column): void
    {
        if (! in_array($column, LwtcListQuery::SORTS, true)) {
            return;
        }

        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'class', 'section']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->class !== null;
    }

    /**
     * The list as an Excel file: every student the filters and the tab
     * select (all pages, in the screen's order) and the totals line.
     */
    #[Can('students.lwtc')]
    public function export(): StreamedResponse
    {
        $name = $this->state === LwtcListQuery::REACTIVATED ? 'lwtc-students-made-active-again' : 'lwtc-students';

        return app(LwtcListQuery::class)->download($this->filters(), $name.'-'.now()->format('Y-m-d').'.xlsx');
    }

    // ------------------------------------------------------------- the due

    #[Can('students.lwtc')]
    public function editDue(int $id): void
    {
        $row = $this->row($id);

        if ($row === null) {
            return;
        }

        $this->resetErrorBag();
        $this->dueFor = $row->id;
        $this->dueAmount = (float) $row->due_amount > 0 ? number_format((float) $row->due_amount, 2, '.', '') : '';
    }

    #[Can('students.lwtc')]
    public function saveDue(): void
    {
        $row = $this->dueFor ? $this->row($this->dueFor) : null;

        if ($row === null) {
            $this->closeDue();

            return;
        }

        $this->resetErrorBag();
        $amount = trim(str_replace(',', '', $this->dueAmount));

        if ($amount === '' || ! is_numeric($amount)) {
            $this->addError('dueAmount', __('Type the amount the student owes, in rupees. Type 0 if nothing.'));

            return;
        }

        try {
            app(LwtcService::class)->setDue($row, $amount, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->addError('dueAmount', __($refusal->getMessage()));

            return;
        }

        $name = $row->student?->fullName() ?? '';
        $this->closeDue();
        $this->toast(__('Due for :name is now :amount.', ['name' => $name, 'amount' => Money::rupees((float) $amount)]));
    }

    public function closeDue(): void
    {
        $this->dueFor = null;
        $this->dueAmount = '';
        $this->resetErrorBag('dueAmount');
    }

    // ------------------------------------------------------------- receive

    #[Can('fees.lwtc.collect')]
    public function openReceive(int $id): void
    {
        $row = $this->row($id);

        if ($row === null) {
            return;
        }

        $this->resetErrorBag();
        $this->historyFor = null;
        $this->receiveFor = $row->id;
        $this->amount = '';
        $this->reference = '';
        $this->note = '';
        // Now, in the school's time; the cashier changes it for money taken earlier.
        $now = now('Asia/Kolkata');
        $this->receivedOn = $now->format('Y-m-d');
        $this->receivedTime = $now->format('H:i');

        if (! array_key_exists($this->modeCode, app(LwtcService::class)->paymentModes())) {
            $this->modeCode = 'CASH';
        }

        $this->updatedModeCode();
    }

    /**
     * Money that is not cash goes to a bank account: the one this payment
     * mode is set to land in (Accounts settings), until the cashier picks
     * another - the same as Collect fees.
     */
    public function updatedModeCode(): void
    {
        if ($this->modeCode === 'CASH') {
            $this->depositLedgerId = '';

            return;
        }

        // The student's own accounts company's bank accounts (multi-company plan §4.3).
        $studentId = $this->receiveStudentId();

        if ($this->depositLedgerId !== '' && array_key_exists((int) $this->depositLedgerId, app(LwtcService::class)->bankAccounts($studentId))) {
            return;
        }

        // No bank account yet: the field says where to add one.
        $ledgerId = app(FeeCompanyService::class)->defaultBankFor($studentId, $this->modeCode);
        $this->depositLedgerId = $ledgerId !== null ? (string) $ledgerId : '';
    }

    /** The student whose money the open Receive drawer takes. */
    private function receiveStudentId(): ?int
    {
        $row = $this->receiveFor ? $this->row($this->receiveFor) : null;

        return $row !== null ? (int) $row->student_id : null;
    }

    #[Can('fees.lwtc.collect')]
    public function saveReceive(): void
    {
        $row = $this->receiveFor ? $this->row($this->receiveFor) : null;

        if ($row === null) {
            $this->closeReceive();

            return;
        }

        $this->resetErrorBag();
        $amount = trim(str_replace(',', '', $this->amount));
        $modes = app(LwtcService::class)->paymentModes();
        $banks = app(LwtcService::class)->bankAccounts((int) $row->student_id);

        $problems = array_filter([
            'amount' => $amount === '' || ! is_numeric($amount) ? __('Type the amount received, in rupees.') : null,
            'receivedOn' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->receivedOn) !== 1 ? __('Pick the date the money was received.') : null,
            'receivedTime' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $this->receivedTime) !== 1 ? __('Type the time the money was received, like 10:30.') : null,
            'modeCode' => ! array_key_exists($this->modeCode, $modes) ? __('Pick how the money was paid.') : null,
            'depositLedgerId' => $this->modeCode !== 'CASH' && $this->depositLedgerId !== '' && ! array_key_exists((int) $this->depositLedgerId, $banks)
                ? __('Pick one of the school bank accounts.') : null,
            'reference' => mb_strlen($this->reference) > 100 ? __('The reference can be up to 100 letters.') : null,
            'note' => mb_strlen($this->note) > 500 ? __('The note can be up to 500 letters.') : null,
        ]);

        if ($problems !== []) {
            foreach ($problems as $field => $message) {
                $this->addError($field, $message);
            }

            return;
        }

        try {
            $receipt = app(LwtcService::class)->receive($row, [
                'amount' => $amount,
                'received_at' => $this->receivedOn.' '.$this->receivedTime,
                'mode_code' => $this->modeCode,
                'deposit_ledger_id' => $this->modeCode !== 'CASH' && $this->depositLedgerId !== '' ? (int) $this->depositLedgerId : null,
                'reference' => trim($this->reference) ?: null,
                'note' => trim($this->note) ?: null,
            ], (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, [
                'amount' => 'amount',
                'received_at' => 'receivedOn',
                'mode_code' => 'modeCode',
                'deposit_ledger_id' => 'depositLedgerId',
                'reference' => 'reference',
                'note' => 'note',
            ]);

            return;
        }

        $this->closeReceive();
        $this->toast(__('Receipt :no for :amount is saved.', ['no' => $receipt->receipt_no, 'amount' => Money::rupees((float) $receipt->amount)]));
    }

    public function closeReceive(): void
    {
        $this->receiveFor = null;
        $this->reset(['amount', 'reference', 'note']);
        $this->resetErrorBag();
    }

    // ------------------------------------------------------------- history

    public function openHistory(int $id): void
    {
        $row = $this->row($id);

        if ($row === null) {
            return;
        }

        $this->receiveFor = null;
        $this->historyFor = $row->id;
    }

    public function closeHistory(): void
    {
        $this->historyFor = null;
        $this->cancelReceipt = null;
        $this->cancelReason = '';
    }

    #[Can('fees.receipt.cancel')]
    public function askCancel(int $receiptId): void
    {
        $receipt = LwtcReceipt::query()->find($receiptId);

        if ($receipt === null || $receipt->isCancelled()) {
            return;
        }

        $this->resetErrorBag('cancelReason');
        $this->cancelReceipt = $receipt->id;
        $this->cancelReason = '';
    }

    public function closeCancel(): void
    {
        $this->cancelReceipt = null;
        $this->cancelReason = '';
        $this->resetErrorBag('cancelReason');
    }

    #[Can('fees.receipt.cancel')]
    public function confirmCancel(): void
    {
        $receipt = $this->cancelReceipt ? LwtcReceipt::query()->find($this->cancelReceipt) : null;

        if ($receipt === null) {
            $this->closeCancel();

            return;
        }

        $reason = trim($this->cancelReason);

        if ($reason === '' || mb_strlen($reason) > 300) {
            $this->addError('cancelReason', $reason === '' ? __('Type why this receipt is cancelled.') : __('The reason can be up to 300 letters.'));

            return;
        }

        try {
            app(LwtcService::class)->cancel($receipt, $reason, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->refused($refusal, ['reason' => 'cancelReason', 'cancel_reason' => 'cancelReason'], 'cancelReason');

            return;
        }

        $this->closeCancel();
        $this->toast(__('Receipt :no is cancelled. Its entry in Accounts is reversed.', ['no' => $receipt->receipt_no]));
    }

    // ----------------------------------------------------- make active again

    #[Can('students.lwtc')]
    public function askReactivate(int $id): void
    {
        $row = $this->row($id);

        if ($row === null || ! $row->isOpen()) {
            return;
        }

        $this->reactivateFor = $row->id;
    }

    public function closeReactivate(): void
    {
        $this->reactivateFor = null;
    }

    #[Can('students.lwtc')]
    public function confirmReactivate(): void
    {
        $row = $this->reactivateFor ? $this->row($this->reactivateFor) : null;
        $this->reactivateFor = null;

        if ($row === null) {
            return;
        }

        try {
            app(LwtcService::class)->reactivate($row, (int) auth()->id());
        } catch (DomainRefusal $refusal) {
            $this->toastError(__($refusal->getMessage()));

            return;
        }

        $this->historyFor = $this->historyFor === $row->id ? null : $this->historyFor;
        $this->toast(__(':name is active again and is back on the Students list.', ['name' => $row->student?->fullName() ?? '']));
    }

    // -------------------------------------------------------------- helpers

    private function row(int $id): ?LwtcStudent
    {
        return LwtcStudent::query()->with('student')->find($id);
    }

    /**
     * A refusal on the field it names, or a toast when it names none.
     *
     * @param  array<string, string>  $fields  the service's field => this form's property
     */
    private function refused(DomainRefusal $refusal, array $fields, ?string $fallback = null): void
    {
        $field = $refusal->field !== null ? ($fields[$refusal->field] ?? $fallback) : $fallback;

        if ($field !== null) {
            $this->addError($field, __($refusal->getMessage()));

            return;
        }

        $this->toastError(__($refusal->getMessage()));
    }

    /** @return array{state: string, search: string, class: int|null, section: int|null, sort: string, dir: string} */
    private function filters(): array
    {
        return [
            'state' => $this->state,
            'search' => $this->search,
            'class' => $this->class,
            'section' => $this->class ? $this->section : null,
            'sort' => $this->sort,
            'dir' => $this->dir,
        ];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $list = app(LwtcListQuery::class);
        $service = app(LwtcService::class);
        $filters = $this->filters();

        $history = $this->historyFor ? LwtcStudent::query()->with([
            'student',
            'receipts' => fn ($q) => $q->orderByDesc('received_at')->orderByDesc('id'),
            'receipts.receivedBy',
            'receipts.cancelledBy',
        ])->find($this->historyFor) : null;

        return view('livewire.fees.lwtc-students', [
            'rows' => $list->page($filters, $this->perPage, $this->getPage()),
            'totals' => $list->totals($filters),
            'counts' => $list->counts(),
            'classes' => app(ClassSectionOptions::class)->classes(),
            'sections' => app(ClassSectionOptions::class)->sections($this->class),
            'pageSizes' => PageSizes::labels(),
            'dueRow' => $this->dueFor ? $this->row($this->dueFor) : null,
            'receiveRow' => $this->receiveFor ? $this->row($this->receiveFor) : null,
            'historyRow' => $history,
            'cancelRow' => $this->cancelReceipt ? LwtcReceipt::query()->find($this->cancelReceipt) : null,
            'reactivateRow' => $this->reactivateFor ? $this->row($this->reactivateFor) : null,
            'modes' => $this->receiveFor || $this->historyFor ? $service->paymentModes() : [],
            'bankAccounts' => $this->receiveFor && $this->modeCode !== 'CASH' ? $service->bankAccounts($this->receiveStudentId()) : [],
            // The student's school (accounts company), shown only with two or more.
            'receiveCompany' => $this->receiveFor && ($sid = $this->receiveStudentId()) !== null ? app(FeeCompanyService::class)->chipFor($sid) : null,
            'canReceive' => Gate::allows('fees.lwtc.collect'),
            'canCancel' => Gate::allows('fees.receipt.cancel'),
        ]);
    }
}
