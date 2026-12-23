<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherEditLog;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\LedgerMasterService;
use App\Services\Accounts\PostingService;
use App\Services\Accounts\VendorService;
use App\Services\Accounts\VoucherEntryService;
use App\Support\Access\AccountsAbilities;
use App\Support\Access\PageActions;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Voucher entry, the Tally way (M10-66 to M10-70, Tally plan §4.2-4.4).
 *
 * Type tabs on top (F4 Contra, F5 Payment, F6 Receipt, F7 Journal, F8 Sales,
 * F9 Purchase, Ctrl+F8 Credit Note, Ctrl+F9 Debit Note); the voucher card
 * (date, account, mode, cheque / UTR, narration); the lines; pending bills
 * of the vendor on the left and the accounting entry it makes on the right.
 * The keys live in Alpine on the view; every key has a button too.
 *
 * Two modes, as in Tally: single entry for Payment, Receipt and Contra
 * (the cash or bank account on top, the particulars below) and Dr/Cr lines
 * (By / To) for everything. In Dr/Cr mode the difference left over fills the
 * next line by itself.
 *
 * ?alter={id} opens a posted voucher for Alter - cancel and repost with the
 * same number, with an edit log (M10-69). A voucher Fees, Payroll or the
 * store posted is not altered here; the screen says where to go.
 *
 * The component holds the form and nothing else: VoucherEntryService posts,
 * alters and cancels, through PostingService and VendorService.
 */
class VoucherEntry extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    #[Url]
    public string $type = Voucher::PAYMENT;

    /** The voucher open for Alter. */
    #[Url(as: 'alter')]
    public ?int $alterId = null;

    public string $date = '';

    public string $narration = '';

    /** Cheque / UTR no. */
    public string $reference = '';

    /** A payment_mode code (Cash, Cheque, NEFT...), from the school's list. */
    public string $mode = '';

    /** Single-entry mode (Payment, Receipt, Contra) or Dr/Cr lines. */
    public bool $single = true;

    /** Single entry: the cash or bank account on top. */
    public ?int $accountId = null;

    /**
     * The lines. In single-entry mode the particulars (side ignored).
     * academic_session_id: "RTE claim for session", on a Receipt line on the
     * RTE fee income ledger only.
     *
     * @var list<array{ledger_id: ?int, side: string, amount: string, narration: string, auto: bool, allocs: array<int|string, string>, billNo: string, academic_session_id: ?int}>
     */
    public array $lines = [];

    /** The line whose pending bills the left panel shows. */
    public ?int $activeLine = null;

    /** The voucher just posted: Alt+2 duplicates it, Alt+X cancels it. */
    public ?int $lastVoucherId = null;

    /** Optional, on Alter: why it changed - kept in the edit log. */
    public string $alterReason = '';

    // Alt+C: a new ledger without leaving the voucher.
    public bool $creatingLedger = false;

    /** The line the new ledger goes to; -1 for the account on top. */
    public ?int $ledgerFor = null;

    public string $newLedgerName = '';

    public ?int $newLedgerGroup = null;

    // Alt+X: cancel with a reason.
    public bool $cancelling = false;

    public string $cancelReason = '';

    public bool $showLog = false;

    public function mount(): void
    {
        abort_unless(Gate::any(array_values(AccountsAbilities::VOUCHERS)), 403);

        app(ChartOfAccountsService::class)->ensureInstalled();

        $this->date = app(AccountsSessionWindow::class)->defaultDate();

        if (! in_array($this->type, VoucherEntryService::ORDER, true) || ! Gate::allows(VoucherEntryService::abilityFor($this->type))) {
            $this->type = $this->firstAllowedType();
        }

        if ($this->alterId !== null) {
            $this->openAlter($this->alterId);

            return;
        }

        $this->freshForm();
    }

    // ----------------------------------------------------------- the keys

    /** F4-F9, Ctrl+F8, Ctrl+F9 and the tabs. */
    public function switchType(string $type): void
    {
        if (! in_array($type, VoucherEntryService::ORDER, true)) {
            return;
        }

        if ($this->alterId !== null) {
            $this->toastError(__('Alter keeps the voucher type. Press Esc to leave Alter first.'));

            return;
        }

        if (! Gate::allows(VoucherEntryService::abilityFor($type))) {
            $this->toastError(__(':type vouchers need the “Post journal entries” permission. Ask the admin.', ['type' => Voucher::label($type)]));

            return;
        }

        $this->type = $type;
        $this->freshForm();
    }

    /** Single entry on / off (Payment, Receipt, Contra only). */
    public function toggleSingle(): void
    {
        if (! in_array($this->type, VoucherEntryService::SINGLE_ENTRY, true)) {
            $this->single = false;

            return;
        }

        $built = $this->builtLines();
        $this->single = ! $this->single;

        if ($this->single) {
            $accountSide = $this->type === Voucher::RECEIPT ? 'Dr' : 'Cr';
            $account = collect($built)->first(fn ($l) => $l['side'] === $accountSide && $this->isMoney((int) $l['ledger_id']));
            $this->accountId = $account['ledger_id'] ?? $this->accountId;
            $this->lines = array_values(array_map(
                fn ($l) => $this->formLine($l),
                array_filter($built, fn ($l) => $l !== $account),
            ));
        } else {
            $this->lines = array_map(fn ($l) => $this->formLine($l), $built);
        }

        $this->ensureLines();
    }

    /** Alt+2: a copy of the voucher just posted (or the one open), as a new voucher. */
    public function duplicate(): void
    {
        $id = $this->alterId ?? $this->lastVoucherId;
        $voucher = $id ? Voucher::query()->find($id) : null;

        if ($voucher === null) {
            $this->toastInfo(__('Nothing to duplicate yet. Post a voucher, or open one for Alter, then press Alt+2.'));

            return;
        }

        if (! Gate::allows(VoucherEntryService::abilityFor($voucher->type))) {
            $this->toastError(__('You may not post a :type voucher.', ['type' => Voucher::label($voucher->type)]));

            return;
        }

        $form = app(VoucherEntryService::class)->form($voucher);
        $date = $this->date;

        $this->alterId = null;
        $this->type = $voucher->type;
        $this->loadForm($form);
        $this->date = $date;

        // A duplicate pays the same ledgers, not the same bills again.
        foreach ($this->lines as $i => $line) {
            $this->lines[$i]['allocs'] = [];
            $this->lines[$i]['billNo'] = '';
        }

        $this->toastInfo(__('Copied :number. Check the date and amounts, then save.', ['number' => $voucher->number]));
    }

    /** Esc in Alter: back to a new voucher of the same type. */
    public function leaveAlter(): void
    {
        $this->alterId = null;
        $this->alterReason = '';
        $this->showLog = false;
        $this->freshForm();
    }

    // ---------------------------------------------------------- the lines

    public function addLine(): void
    {
        if (count($this->lines) < 40) {
            $this->lines[] = $this->blankLine($this->nextSide());
        }
    }

    public function removeLine(int $index): void
    {
        if (! isset($this->lines[$index]) || count($this->lines) <= ($this->single ? 1 : 2)) {
            return;
        }

        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->activeLine = null;
        $this->pickActiveLine();
    }

    /** Show this line's pending bills on the left. */
    public function focusLine(int $index): void
    {
        if (isset($this->lines[$index])) {
            $this->activeLine = $index;
        }
    }

    public function updated(string $property): void
    {
        if (! str_starts_with($property, 'lines.')) {
            return;
        }

        $parts = explode('.', $property);
        $index = (int) ($parts[1] ?? -1);
        $field = $parts[2] ?? '';

        if (! isset($this->lines[$index])) {
            return;
        }

        if ($field === 'ledger_id') {
            // The browser sends the id as a string; the view compares strictly.
            $id = (int) $this->lines[$index]['ledger_id'];
            $this->lines[$index]['ledger_id'] = $id > 0 ? $id : null;
            $this->lines[$index]['allocs'] = [];
            $this->lines[$index]['billNo'] = '';
            if (! app(VoucherEntryService::class)->needsSession($this->type, $this->lines[$index]['ledger_id'])) {
                $this->lines[$index]['academic_session_id'] = null;
            }
            if ($this->isVendor((int) $this->lines[$index]['ledger_id'])) {
                $this->activeLine = $index;
            }
            $this->pickActiveLine();
        }

        if ($field === 'amount') {
            $this->lines[$index]['auto'] = false;
            $this->lines[$index]['amount'] = $this->cleanAmount($this->lines[$index]['amount']);
            $this->fillDifference($index);
        }

        if ($field === 'allocs') {
            $this->growToAllocations($index);
        }

        if ($field === 'academic_session_id') {
            $id = (int) $this->lines[$index]['academic_session_id'];
            $this->lines[$index]['academic_session_id'] = $id > 0 ? $id : null;
        }

        if ($field === 'side') {
            $this->lines[$index]['allocs'] = [];
            $this->fillDifference($index);
        }
    }

    /** Tick or untick a pending bill (or advance) for the active line. */
    public function toggleBill(int $itemId): void
    {
        $i = $this->activeLine;
        if ($i === null || ! isset($this->lines[$i])) {
            return;
        }

        $allocs = $this->lines[$i]['allocs'];
        if (isset($allocs[$itemId])) {
            unset($allocs[$itemId]);
            $this->lines[$i]['allocs'] = $allocs;

            return;
        }

        $pending = collect($this->pendingFor($i))->firstWhere('id', $itemId)['pending'] ?? null;
        if ($pending === null) {
            return;
        }

        $amount = $this->money($this->lines[$i]['amount']);
        $unallocated = bcsub($amount, $this->allocated($i), 2);

        if (bccomp($unallocated, $pending, 2) >= 0) {
            $take = $pending;
        } elseif (bccomp($unallocated, '0', 2) > 0) {
            $take = $unallocated;
        } else {
            // Ticking bills builds the amount up, as in Tally.
            $take = $pending;
        }

        $allocs[$itemId] = $take;
        $this->lines[$i]['allocs'] = $allocs;
        $this->growToAllocations($i);
    }

    // --------------------------------------------------------- the ledger

    /** Alt+C: open the new-ledger drawer for a line (-1: the account on top). */
    public function startLedger(?int $for = null): void
    {
        if (! Gate::allows('accounts.ledgers:add')) {
            $this->toastError(__('Adding ledgers needs the “Accounts settings” permission. Ask the accountant.'));

            return;
        }

        $this->ledgerFor = $for ?? $this->activeLine ?? (count($this->lines) - 1);
        $this->newLedgerName = '';
        $this->newLedgerGroup = null;
        $this->resetValidation(['newLedgerName', 'newLedgerGroup']);
        $this->creatingLedger = true;
    }

    public function closeLedger(): void
    {
        $this->creatingLedger = false;
    }

    public function saveLedger(): void
    {
        abort_unless(Gate::allows('accounts.ledgers:add'), 403);

        $this->validate([
            'newLedgerName' => ['required', 'string', 'max:120'],
            'newLedgerGroup' => ['required', 'integer'],
        ], [], ['newLedgerName' => __('name'), 'newLedgerGroup' => __('group')]);

        $group = AccountGroup::query()->find($this->newLedgerGroup);
        if ($group === null) {
            $this->addError('newLedgerGroup', __('Choose a group from the list.'));

            return;
        }

        try {
            $vendors = app(VendorService::class);
            $ledger = $group->id === app(ChartOfAccountsService::class)->group('vendors')->id
                ? $vendors->createVendor(['name' => $this->newLedgerName])
                : app(LedgerMasterService::class)->saveLedger(null, [
                    'account_group_id' => $group->id,
                    'name' => trim($this->newLedgerName),
                    'kind' => Ledger::GENERAL,
                    'is_active' => true,
                ]);
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'account_group_id' ? 'newLedgerGroup' : 'newLedgerName', $refusal->getMessage());

            return;
        }

        if ($this->ledgerFor === -1) {
            $this->accountId = $ledger->id;
        } elseif ($this->ledgerFor !== null && isset($this->lines[$this->ledgerFor])) {
            $this->lines[$this->ledgerFor]['ledger_id'] = $ledger->id;
            $this->lines[$this->ledgerFor]['allocs'] = [];
        }

        $this->creatingLedger = false;
        $this->toast(__('Ledger “:name” added.', ['name' => $ledger->name]));
    }

    // -------------------------------------------------------------- save

    /** Ctrl+A, "Post voucher" and "Save & print". */
    public function save(bool $print = false): void
    {
        if (! Gate::allows(VoucherEntryService::abilityFor($this->type, $this->alterId !== null ? PageActions::EDIT : PageActions::ADD))) {
            $this->toastError($this->alterId !== null
                ? __('Altering a :type voucher needs its Edit permission.', ['type' => Voucher::label($this->type)])
                : __('You may not post a :type voucher.', ['type' => Voucher::label($this->type)]));

            return;
        }

        $this->resetValidation();

        $data = [
            'type' => $this->type,
            'date' => $this->date,
            'narration' => $this->narration,
            'reference' => $this->reference,
            'mode' => $this->mode,
            'lines' => $this->payloadLines(),
        ];

        if ($this->single && $this->accountId === null) {
            $this->addError('accountId', $this->type === Voucher::RECEIPT ? __('Choose the cash or bank account the money came into.') : __('Choose the cash or bank account the money was paid from.'));

            return;
        }

        try {
            validator($data, VoucherEntryService::rules(), [
                'lines.min' => __('A voucher needs at least one debit and one credit.'),
                'lines.*.amount.gt' => __('Enter an amount more than zero.'),
                'lines.*.amount.required' => __('Enter an amount.'),
                'lines.*.ledger_id.required' => __('Choose a ledger.'),
            ], ['date' => __('date')])->validate();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($this->formField($field), $messages[0]);
            }

            return;
        }

        $service = app(VoucherEntryService::class);
        $altering = $this->alterId !== null ? Voucher::query()->find($this->alterId) : null;

        try {
            // A voucher typed here (new or altered) falls inside the top-bar
            // session; system postings go through the service unchecked.
            app(AccountsSessionWindow::class)->assertContains($this->date);

            $voucher = $altering !== null
                ? $service->alter($altering, $data, auth()->user(), $this->alterReason)
                : $service->post($data, auth()->user());
        } catch (DomainRefusal $refusal) {
            $field = $refusal->field === null ? null : $this->formField($refusal->field === 'voucher_date' ? 'date' : $refusal->field);

            if ($field !== null && $field !== 'form') {
                $this->addError($field, $refusal->getMessage());
            }
            $this->toastError($refusal->getMessage());

            return;
        }

        $amount = Money::rupees((float) $voucher->total_amount);
        if ($altering !== null) {
            $this->toast(__(':number altered · :amount. The old entry is cancelled and kept in the edit log.', ['number' => $voucher->number, 'amount' => $amount]));
        } elseif ($voucher->status === Voucher::PENDING) {
            $this->toastInfo(__(':number for :amount is saved and waits for approval. It counts in no balance until it is approved.', ['number' => $voucher->number, 'amount' => $amount]));
        } else {
            $this->toast(__(':number posted · :amount', ['number' => $voucher->number, 'amount' => $amount]));
        }

        $this->lastVoucherId = $voucher->id;
        $this->alterId = null;
        $this->alterReason = '';
        $this->showLog = false;

        $date = $this->date;
        $this->freshForm();
        // Tally keeps the date for the next voucher: a day's entries go in together.
        $this->date = $date;

        if ($print && Gate::allows('accounts.view')) {
            $this->js('window.open('.json_encode(route('accounts.voucher.print', $voucher)).', "_blank")');
        }
    }

    // ------------------------------------------------------------ cancel

    /** Alt+X: ask for the reason first. */
    public function askCancel(): void
    {
        $voucher = $this->cancellable();
        if ($voucher === null) {
            return;
        }

        $this->cancelReason = '';
        $this->resetValidation('cancelReason');
        $this->cancelling = true;
    }

    public function closeCancel(): void
    {
        $this->cancelling = false;
    }

    public function confirmCancel(): void
    {
        $voucher = $this->cancellable();
        if ($voucher === null) {
            $this->cancelling = false;

            return;
        }

        $this->validate(['cancelReason' => ['required', 'string', 'max:200']], [], ['cancelReason' => __('reason')]);

        try {
            $reversal = app(VoucherEntryService::class)->cancel($voucher, $this->cancelReason, auth()->user());
        } catch (DomainRefusal $refusal) {
            if ($refusal->field === 'reason') {
                $this->addError('cancelReason', $refusal->getMessage());
            } else {
                $this->toastError($refusal->getMessage());
            }

            return;
        }

        $this->cancelling = false;
        $this->toast(__(':number cancelled. Reversal :reversal posted on :date.', [
            'number' => $voucher->number, 'reversal' => $reversal->number, 'date' => $reversal->voucher_date->format('d/m/Y'),
        ]));

        if ($this->alterId === $voucher->id) {
            $this->leaveAlter();
        }
        $this->lastVoucherId = null;
    }

    public function toggleLog(): void
    {
        $this->showLog = ! $this->showLog;
    }

    // ---------------------------------------------------------- internal

    private function openAlter(int $id): void
    {
        $voucher = Voucher::query()->find($id);

        if ($voucher === null) {
            $this->alterId = null;
            $this->freshForm();
            $this->toastError(__('There is no such voucher.'));

            return;
        }

        $this->type = $voucher->type;

        if (! Gate::allows(VoucherEntryService::abilityFor($voucher->type, PageActions::EDIT)) || app(VoucherEntryService::class)->refusal($voucher) !== null) {
            // The view explains why, with the way out; the form stays empty.
            $this->freshForm();

            return;
        }

        $this->loadForm(app(VoucherEntryService::class)->form($voucher));
    }

    /** @param array{type: string, date: string, narration: string, lines: list<array<string, mixed>>} $form */
    private function loadForm(array $form): void
    {
        $this->type = $form['type'];
        $this->date = $form['date'];
        $this->narration = $form['narration'];
        $this->reference = '';
        $this->mode = '';
        $this->single = false;
        $this->accountId = null;
        $this->activeLine = null;

        $this->lines = array_map(function (array $l) {
            $allocs = [];
            $billNo = '';
            foreach ($l['refs'] as $ref) {
                if ($ref['kind'] === 'agst' && $ref['open_item_id'] !== null) {
                    $allocs[(int) $ref['open_item_id']] = $ref['amount'];
                } elseif ($ref['reference'] !== '') {
                    $billNo = $ref['reference'];
                }
            }

            return [
                'ledger_id' => (int) $l['ledger_id'],
                'side' => $l['side'],
                'amount' => $l['amount'],
                'narration' => $l['narration'],
                'auto' => false,
                'allocs' => $allocs,
                'billNo' => $billNo,
                'academic_session_id' => isset($l['academic_session_id']) ? (int) $l['academic_session_id'] : null,
            ];
        }, $form['lines']);

        // Payment, Receipt and Contra open in single entry when they fit it.
        if (in_array($this->type, VoucherEntryService::SINGLE_ENTRY, true)) {
            $accountSide = $this->type === Voucher::RECEIPT ? 'Dr' : 'Cr';
            $accounts = array_filter($this->lines, fn ($l) => $l['side'] === $accountSide);
            $others = array_filter($this->lines, fn ($l) => $l['side'] !== $accountSide);

            if (count($accounts) === 1 && $this->isMoney((int) reset($accounts)['ledger_id'])) {
                $this->single = true;
                $this->accountId = (int) reset($accounts)['ledger_id'];
                $this->lines = array_values($others);
            }
        }

        $this->pickActiveLine();
    }

    private function freshForm(): void
    {
        $this->resetValidation();
        $this->narration = '';
        $this->reference = '';
        $this->mode = '';
        $this->activeLine = null;
        $this->single = in_array($this->type, VoucherEntryService::SINGLE_ENTRY, true);
        $this->accountId = $this->single ? $this->defaultAccount() : null;

        if ($this->single) {
            $this->lines = [$this->blankLine($this->type === Voucher::RECEIPT ? 'Cr' : 'Dr')];
        } else {
            $this->lines = [$this->blankLine('Dr'), $this->blankLine('Cr')];
        }
    }

    private function ensureLines(): void
    {
        $min = $this->single ? 1 : 2;
        while (count($this->lines) < $min) {
            $this->lines[] = $this->blankLine($this->nextSide());
        }
    }

    /** @return array{ledger_id: ?int, side: string, amount: string, narration: string, auto: bool, allocs: array<int|string, string>, billNo: string, academic_session_id: ?int} */
    private function blankLine(string $side): array
    {
        return ['ledger_id' => null, 'side' => $side, 'amount' => '', 'narration' => '', 'auto' => false, 'allocs' => [], 'billNo' => '', 'academic_session_id' => null];
    }

    /**
     * A built line back as a form line: its own values win, the blank line
     * fills what it lacks (auto, allocs, billNo). Bill-wise ticks are not
     * carried across a mode switch.
     *
     * @param  array<string, mixed>  $line
     * @return array{ledger_id: ?int, side: string, amount: string, narration: string, auto: bool, allocs: array<int|string, string>, billNo: string, academic_session_id: ?int}
     */
    private function formLine(array $line): array
    {
        $blank = $this->blankLine((string) $line['side']);

        return [
            'ledger_id' => $line['ledger_id'] !== null ? (int) $line['ledger_id'] : null,
            'side' => (string) $line['side'],
            'amount' => (string) ($line['amount'] ?? ''),
            'narration' => (string) ($line['narration'] ?? ''),
            'academic_session_id' => isset($line['academic_session_id']) ? (int) $line['academic_session_id'] : null,
        ] + $blank;
    }

    /** The side that would balance the lines so far (Dr when they balance). */
    private function nextSide(): string
    {
        if ($this->single) {
            return $this->type === Voucher::RECEIPT ? 'Cr' : 'Dr';
        }

        [$dr, $cr] = $this->sides();

        return bccomp($dr, $cr, 2) > 0 ? 'Cr' : 'Dr';
    }

    /**
     * Dr/Cr mode: the difference left over goes on the next line - a line
     * added for it, or an empty one already there, or one filled by this
     * same rule earlier and not touched since.
     */
    private function fillDifference(int $changed): void
    {
        if ($this->single) {
            return;
        }

        [$dr, $cr] = $this->sides(true);
        $diff = bcsub($dr, $cr, 2);

        $target = null;
        foreach ($this->lines as $i => $line) {
            if ($i !== $changed && ($line['auto'] || ($line['ledger_id'] === null && trim($line['amount']) === ''))) {
                $target = $i;
                break;
            }
        }

        if (bccomp($diff, '0', 2) === 0) {
            if ($target !== null && $this->lines[$target]['auto']) {
                $this->lines[$target]['amount'] = '';
                $this->lines[$target]['auto'] = false;
            }

            return;
        }

        if ($target === null) {
            if (count($this->lines) >= 40) {
                return;
            }
            $this->lines[] = $this->blankLine('Dr');
            $target = count($this->lines) - 1;
        }

        $this->lines[$target]['side'] = bccomp($diff, '0', 2) > 0 ? 'Cr' : 'Dr';
        $this->lines[$target]['amount'] = ltrim($diff, '-');
        $this->lines[$target]['auto'] = true;
    }

    /**
     * Debit and credit totals of the lines.
     *
     * @return array{0: string, 1: string}
     */
    private function sides(bool $skipAuto = false): array
    {
        $dr = '0.00';
        $cr = '0.00';
        foreach ($this->lines as $line) {
            if ($skipAuto && $line['auto']) {
                continue;
            }
            $amount = $this->money($line['amount']);
            if ($line['side'] === 'Cr') {
                $cr = bcadd($cr, $amount, 2);
            } else {
                $dr = bcadd($dr, $amount, 2);
            }
        }

        return [$dr, $cr];
    }

    /** What the bills ticked on a line add up to. */
    private function allocated(int $i): string
    {
        $sum = '0.00';
        foreach ($this->lines[$i]['allocs'] ?? [] as $amount) {
            $sum = bcadd($sum, $this->money((string) $amount), 2);
        }

        return $sum;
    }

    /** A line's amount never falls below the bills ticked on it. */
    private function growToAllocations(int $i): void
    {
        $allocated = $this->allocated($i);
        if (bccomp($allocated, $this->money($this->lines[$i]['amount']), 2) > 0) {
            $this->lines[$i]['amount'] = $allocated;
            $this->lines[$i]['auto'] = false;
            $this->fillDifference($i);
        }
    }

    /** The first vendor line, when none is picked. */
    private function pickActiveLine(): void
    {
        if ($this->activeLine !== null && isset($this->lines[$this->activeLine]) && $this->isVendor((int) $this->lines[$this->activeLine]['ledger_id'])) {
            return;
        }

        $this->activeLine = null;
        foreach ($this->lines as $i => $line) {
            if ($line['ledger_id'] !== null && $this->isVendor((int) $line['ledger_id'])) {
                $this->activeLine = $i;

                return;
            }
        }
    }

    /**
     * The voucher as Dr/Cr lines, with the single-entry account folded in.
     *
     * @return list<array<string, mixed>>
     */
    private function builtLines(): array
    {
        $particularSide = $this->type === Voucher::RECEIPT ? 'Cr' : 'Dr';
        $lines = array_map(function (array $l) use ($particularSide) {
            $side = $this->single ? $particularSide : $l['side'];

            return [
                'ledger_id' => $l['ledger_id'],
                'side' => $side,
                'amount' => $this->cleanAmount($l['amount']),
                'narration' => $l['narration'],
                'academic_session_id' => $l['academic_session_id'] ?? null,
                'refs' => $this->refs(['side' => $side] + $l),
            ];
        }, $this->lines);

        if (! $this->single) {
            return array_values(array_filter($lines, fn ($l) => $l['ledger_id'] !== null || trim($l['amount']) !== ''));
        }

        return VoucherEntryService::singleEntryLines($this->type, $this->accountId, $lines);
    }

    /** @return list<array<string, mixed>> */
    private function payloadLines(): array
    {
        return array_map(fn (array $l) => [
            'ledger_id' => $l['ledger_id'],
            'side' => $l['side'],
            'amount' => $l['amount'],
            'narration' => $l['narration'],
            'academic_session_id' => $l['academic_session_id'] ?? null,
            'refs' => $l['refs'] ?? [],
        ], $this->builtLines());
    }

    /**
     * A line's bill-wise details, for the service.
     *
     * @param  array<string, mixed>  $line
     * @return list<array<string, mixed>>
     */
    private function refs(array $line): array
    {
        $refs = [];
        foreach ($line['allocs'] ?? [] as $itemId => $amount) {
            if (bccomp($this->money((string) $amount), '0', 2) > 0) {
                $refs[] = ['kind' => 'agst', 'open_item_id' => (int) $itemId, 'reference' => null, 'amount' => $this->money((string) $amount)];
            }
        }

        $billNo = trim((string) ($line['billNo'] ?? ''));
        if ($billNo !== '') {
            $left = bcsub($this->money((string) $line['amount']), array_reduce(array_column($refs, 'amount'), fn ($s, $v) => bcadd($s, $v, 2), '0.00'), 2);
            if (bccomp($left, '0', 2) > 0) {
                $refs[] = ['kind' => $line['side'] === 'Cr' ? 'new' : 'advance', 'open_item_id' => null, 'reference' => $billNo, 'amount' => $left];
            }
        }

        return $refs;
    }

    /**
     * Pending items of a line's vendor that the line can settle: bills for
     * a debit, advances for a credit.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingFor(int $i): array
    {
        $line = $this->lines[$i] ?? null;
        if ($line === null || $line['ledger_id'] === null || ! $this->isVendor((int) $line['ledger_id'])) {
            return [];
        }

        $side = $this->single ? ($this->type === Voucher::RECEIPT ? 'Cr' : 'Dr') : $line['side'];
        $kind = $side === 'Dr' ? 'bill' : 'advance';

        return array_values(array_filter(
            app(VendorService::class)->pendingItems((int) $line['ledger_id'], $this->alterId),
            fn ($item) => $item['kind'] === $kind,
        ));
    }

    /** Which voucher Alt+X would cancel, or null with the reason said. */
    private function cancellable(): ?Voucher
    {
        $id = $this->alterId ?? $this->lastVoucherId;
        $voucher = $id ? Voucher::query()->find($id) : null;

        if ($voucher === null) {
            $this->toastInfo(__('Open a voucher for Alter (from the Day book), or post one, then press Alt+X to cancel it.'));

            return null;
        }

        if (! Gate::allows(VoucherEntryService::abilityFor($voucher->type, PageActions::DELETE))) {
            $this->toastError(__('Cancelling a :type voucher needs its Delete permission.', ['type' => Voucher::label($voucher->type)]));

            return null;
        }

        if (($why = app(VoucherEntryService::class)->refusal($voucher)) !== null) {
            $this->toastError($why['message']);

            return null;
        }

        return $voucher;
    }

    /** A service field name, as the form calls it. */
    private function formField(string $field): string
    {
        if (preg_match('/^lines\.(\d+)\.(\w+)/', $field, $m)) {
            $index = (int) $m[1];
            $name = $m[2] === 'refs' ? 'amount' : $m[2];

            if ($this->single) {
                if ($index === 0) {
                    return 'accountId';
                }
                $index--;
            } else {
                // Lines left empty are not sent: count the sent ones back.
                $sent = array_keys(array_filter($this->lines, fn ($l) => $l['ledger_id'] !== null || trim($l['amount']) !== ''));
                $index = $sent[$index] ?? $index;
            }

            return "lines.{$index}.{$name}";
        }

        return match ($field) {
            'date', 'narration', 'reference', 'mode' => $field,
            'lines', 'refs' => 'lines',
            default => 'form',
        };
    }

    private function isVendor(int $ledgerId): bool
    {
        return $ledgerId > 0 && app(VendorService::class)->isVendor($ledgerId);
    }

    private function isMoney(int $ledgerId): bool
    {
        return Ledger::query()->whereKey($ledgerId)->whereIn('kind', [Ledger::CASH, Ledger::BANK])->exists();
    }

    private function defaultAccount(): ?int
    {
        $ids = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->limit(2)->pluck('id');
        if ($ids->count() === 1) {
            return (int) $ids->first();
        }

        $cash = Ledger::query()->active()->where('system_key', 'cash')->value('id');

        return $cash !== null ? (int) $cash : null;
    }

    private function firstAllowedType(): string
    {
        foreach ([Voucher::PAYMENT, ...VoucherEntryService::ORDER] as $type) {
            if (Gate::allows(VoucherEntryService::abilityFor($type))) {
                return $type;
            }
        }

        return Voucher::PAYMENT;
    }

    private function money(string $value): string
    {
        $value = $this->cleanAmount($value);

        return is_numeric($value) && preg_match('/^\d+(\.\d{1,2})?$/', $value) ? bcadd($value, '0', 2) : '0.00';
    }

    private function cleanAmount(string $value): string
    {
        return str_replace([',', '₹', ' '], '', trim($value));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(VoucherEntryService::class);

        $ledgers = Ledger::query()->active()->orderBy('name')->get(['id', 'name', 'kind', 'account_group_id']);
        $balances = $service->currentBalances($ledgers->modelKeys());
        $label = fn (Ledger $l) => $l->name.' — '.__('Cur Bal').': '.($balances[$l->id] ?? '0.00 Dr');

        $money = $ledgers->filter(fn (Ledger $l) => $l->isMoney());
        $nonMoney = $ledgers->reject(fn (Ledger $l) => $l->isMoney());

        $lineLedgers = match (true) {
            $this->type === Voucher::CONTRA => $money,
            in_array($this->type, [Voucher::JOURNAL, Voucher::DEBIT_NOTE, Voucher::CREDIT_NOTE], true) => $nonMoney,
            $this->single => $nonMoney,
            default => $ledgers,
        };

        $altering = $this->alterId !== null ? Voucher::query()->with('creator:id,name')->find($this->alterId) : null;
        $blocked = null;
        if ($altering !== null) {
            $blocked = $service->refusal($altering)
                ?? (Gate::allows(VoucherEntryService::abilityFor($altering->type, PageActions::EDIT)) ? null : ['message' => __('Altering a :type voucher needs its Edit permission.', ['type' => Voucher::label($altering->type)]), 'route' => null]);
            if ($blocked === null) {
                try {
                    app(PostingService::class)->assertAlterableDate($altering);
                } catch (DomainRefusal $refusal) {
                    $blocked = ['message' => $refusal->getMessage(), 'route' => null];
                }
            }
        }

        $built = $this->builtLines();
        $preview = [];
        $dr = '0.00';
        $cr = '0.00';
        foreach ($built as $line) {
            $amount = $this->money((string) $line['amount']);
            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }
            $preview[] = [
                'name' => $ledgers->firstWhere('id', $line['ledger_id'])?->name ?? __('(choose a ledger)'),
                'side' => $line['side'],
                'amount' => $amount,
            ];
            $line['side'] === 'Dr' ? $dr = bcadd($dr, $amount, 2) : $cr = bcadd($cr, $amount, 2);
        }

        $active = $this->activeLine;
        $pending = $active !== null ? $this->pendingFor($active) : [];
        $activeSide = $active === null ? null : ($this->single ? ($this->type === Voucher::RECEIPT ? 'Cr' : 'Dr') : ($this->lines[$active]['side'] ?? 'Dr'));
        $activeAmount = $active !== null && isset($this->lines[$active]) ? $this->money($this->lines[$active]['amount']) : '0.00';
        $onAccount = $active !== null && isset($this->lines[$active]) ? bcsub($activeAmount, $this->allocated($active), 2) : '0.00';

        $vendorIds = $ledgers->filter(fn (Ledger $l) => $l->kind === Ledger::PARTY)->modelKeys();
        $vendorIds = $vendorIds === [] ? [] : app(VendorService::class)->vendors()->whereIn('id', $vendorIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $validDate = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date);
        $yearName = $validDate ? FinancialYearService::bounds($this->date)[2] : null;
        $monthLocked = $validDate && app(FinancialYearService::class)->isMonthLocked($this->date);

        return view('livewire.accounts.voucher-entry', [
            'types' => VoucherEntryService::ORDER,
            'keys' => VoucherEntryService::KEYS,
            'allowed' => collect(VoucherEntryService::ORDER)->mapWithKeys(fn ($t) => [$t => Gate::allows(VoucherEntryService::abilityFor($t))])->all(),
            'accountOptions' => $money->mapWithKeys(fn (Ledger $l) => [$l->id => $label($l)])->all(),
            'lineOptions' => $lineLedgers->mapWithKeys(fn (Ledger $l) => [$l->id => $label($l)])->all(),
            'balances' => $balances,
            'vendorIds' => $vendorIds,
            'modes' => app(LookupCatalogue::class)->options('payment_mode'),
            'groups' => $this->creatingLedger ? app(LedgerMasterService::class)->tree()->mapWithKeys(fn ($row) => [$row['group']->id => $row['path']])->all() : [],
            'preview' => $preview,
            'totalDr' => $dr,
            'totalCr' => $cr,
            'balanced' => bccomp($dr, $cr, 2) === 0 && bccomp($dr, '0', 2) > 0,
            'pending' => $pending,
            'activeSide' => $activeSide,
            'activeAmount' => $activeAmount,
            'onAccount' => $onAccount,
            'altering' => $altering,
            'blocked' => $blocked,
            'numberPrefix' => $altering?->number ?? ($yearName !== null ? $this->type.'/'.$yearName.'/' : null),
            'monthLocked' => $monthLocked,
            'editLog' => $this->showLog && $altering !== null
                ? VoucherEditLog::query()->where('number', $altering->number)->with('user:id,name')->orderByDesc('id')->get()
                : collect(),
            'lastVoucher' => $this->lastVoucherId ? Voucher::query()->find($this->lastVoucherId) : null,
            'canView' => Gate::allows('accounts.daybook'),
            'canPrint' => Gate::allows('accounts.view'),
            'canEdit' => Gate::allows(VoucherEntryService::abilityFor($this->type, PageActions::EDIT)),
            'canDelete' => Gate::allows(VoucherEntryService::abilityFor($this->type, PageActions::DELETE)),
            'canAddLedger' => Gate::allows('accounts.ledgers:add'),
            // "RTE claim for session" shows on a Receipt line on this ledger only.
            'rteLedgerId' => $this->type === Voucher::RECEIPT ? $service->rteLedgerId() : null,
            'sessionOptions' => $this->type === Voucher::RECEIPT ? $service->sessionOptions() : [],
        ]);
    }
}
