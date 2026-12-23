<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksACard;
use App\Livewire\Concerns\ReportsProgress;
use App\Models\Accounts\BankStatementLine;
use App\Models\Accounts\Cheque;
use App\Models\Accounts\Ledger;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\BankReconciliationService;
use App\Services\Accounts\CashClosingService;
use App\Services\Accounts\ChequeService;
use App\Support\Access\AccountsAbilities;
use App\Support\Access\PageActions;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\NotImported;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bank and cash (M10-21, M10-22, M10-23): the day's cash count, the petty
 * cash float, the cheque register and the bank reconciliation, one tab each.
 *
 * Thin (ADR-002): every figure and every write belongs to CashClosingService,
 * ChequeService or BankReconciliationService. Forms open in the side panel.
 *
 * Uploading a statement shows real steps on the busy cover (ReportsProgress):
 * reading the statement, checking the lines, saving them, matching them
 * with the books - each with its count.
 */
class Bank extends Component
{
    use InteractsWithToasts, PicksACard, ReportsProgress, WithFileUploads, WithPagination;
    use UsesAccountsCompany;

    public const TABS = ['closing', 'petty', 'cheques', 'reconcile'];

    #[Url(except: 'closing')]
    public string $tab = 'closing';

    /** Explicit date range for the closing list and the cheque register. */
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    // ------------------------------------------------------------ closing

    #[Url(as: 'cash')]
    public ?int $cashLedgerId = null;

    /** @var array<string, mixed> */
    public array $closeForm = [];

    // ------------------------------------------------------------ petty

    /** @var array<string, string> */
    public array $topUpForm = [];

    // ------------------------------------------------------------ cheques

    #[Url(as: 'direction', except: '')]
    public string $direction = '';

    #[Url(as: 'status', except: '')]
    public string $chequeStatus = '';

    /**
     * The search box on every list of the page: closings, petty cash lines,
     * the cheque register and both reconciliation lists.
     */
    #[Url(except: '')]
    public string $search = '';

    /** @var array<string, string> */
    public array $chequeForm = [];

    public ?int $chequeId = null;

    /** deposit | clear | bounce | cancel */
    public ?string $chequeAction = null;

    public string $actionDate = '';

    public string $actionReason = '';

    // ------------------------------------------------------------ reconcile

    #[Url(as: 'bank')]
    public ?int $bankLedgerId = null;

    #[Url(as: 'asof')]
    public string $asOf = '';

    /** The bank's closing balance as typed; blank = read from the statement. */
    public string $statementClosing = '';

    /** A statement line picked to match the next book line ticked. */
    public ?int $pickedStatementLine = null;

    public string $clearOn = '';

    public ?TemporaryUploadedFile $statementFile = null;

    /** Where the uploaded statement waits for its columns to be confirmed (private disk, relative). */
    #[Locked]
    public ?string $statementPath = null;

    #[Locked]
    public int $headerRow = 0;

    /** @var list<string> */
    #[Locked]
    public array $headings = [];

    /** @var list<list<string>> */
    #[Locked]
    public array $preview = [];

    /** @var array<string, string> column => position on the sheet, '' = none */
    public array $mapping = [];

    /**
     * After an upload that left lines out: what it did, and the "not
     * imported" workbook of those lines (NotImported's id). The upload
     * panel stays open on it.
     *
     * @var array{imported: int, matched: int, left_out: int, file: ?string}|null
     */
    #[Locked]
    public ?array $uploaded = null;

    /** What the side panel shows: close, cheque, cheque-action, upload. Null = closed. */
    public ?string $drawer = null;

    public function mount(): void
    {
        $open = $this->openTabs();
        abort_if($open === [], 403);

        if (! in_array($this->tab, $open, true)) {
            $this->tab = $open[0];
        }

        // Opens on the session in the top bar: the month of its own day
        // (today, or the session's last/first day), never before it starts.
        $window = app(AccountsSessionWindow::class);
        [$sessionStart] = $window->bounds();
        $today = CarbonImmutable::parse($window->defaultDate());
        $monthStart = $today->startOfMonth()->max($sessionStart);
        $this->from = $this->validDate($this->from) ? $this->from : $monthStart->toDateString();
        $this->to = $this->validDate($this->to) ? $this->to : $today->toDateString();
        $this->asOf = $this->validDate($this->asOf) ? $this->asOf : $today->toDateString();
        $this->clearOn = $this->asOf;

        $cash = app(CashClosingService::class)->cashLedgers();
        if ($this->cashLedgerId !== null && ! $cash->contains('id', $this->cashLedgerId)) {
            $this->cashLedgerId = null;
        }

        $banks = app(BankReconciliationService::class)->bankLedgers();
        if ($this->bankLedgerId === null || ! $banks->contains('id', $this->bankLedgerId)) {
            $this->bankLedgerId = $banks->first()?->id;
        }

        $this->topUpForm = [
            'from_ledger_id' => (string) (Ledger::query()->active()->where('system_key', 'cash')->value('id') ?? ''),
            'date' => $today->toDateString(),
        ];
    }

    public function showTab(string $tab): void
    {
        $open = $this->openTabs();
        $this->tab = in_array($tab, $open, true) ? $tab : ($open[0] ?? 'closing');
        $this->search = '';
        $this->card = '';
        $this->closePanel();
        $this->resetPage();
    }

    /**
     * The two cheque tiles narrow the register to the open cheques they add
     * up: every date, one direction. The search box still narrows them.
     *
     * @return array<string, string>
     */
    protected function cardLabels(): array
    {
        return [
            Cheque::RECEIVED => __('Received, not yet cleared'),
            Cheque::ISSUED => __('Issued, not yet presented'),
        ];
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['from', 'to', 'direction', 'chequeStatus', 'search', 'cashLedgerId'], true)) {
            $this->resetPage();
        }

        // A date, direction or status pick is the register's own filter; the
        // tile (open cheques of every date) no longer describes the list.
        if (in_array($property, ['from', 'to', 'direction', 'chequeStatus'], true)) {
            $this->card = '';
        }

        if ($property === 'search') {
            $this->pickedStatementLine = null;
        }

        if ($property === 'bankLedgerId' || $property === 'asOf') {
            $this->pickedStatementLine = null;
            $this->statementClosing = '';
            if ($property === 'asOf' && $this->validDate($this->asOf)) {
                $this->clearOn = $this->asOf;
            }
        }
    }

    public function closePanel(): void
    {
        $this->drawer = null;
        $this->chequeId = null;
        $this->chequeAction = null;
        $this->statementFile = null;
        $this->resetValidation();
    }

    // ============================================================ cash closing

    public function startClosing(?int $ledgerId = null): void
    {
        $this->authorizeBank('closing');

        $ledgerId ??= $this->cashLedgerId ?? app(CashClosingService::class)->cashLedgers()->first()?->id;
        $this->resetValidation();
        $this->drawer = 'close';
        $this->closeForm = [
            'ledger_id' => $ledgerId ? (string) $ledgerId : '',
            'closing_date' => app(AccountsSessionWindow::class)->defaultDate(),
            'counted_amount' => '',
            'denominations' => array_fill_keys(CashClosingService::DENOMINATIONS, ''),
            'reason' => '',
        ];
    }

    public function saveClosing(): void
    {
        $this->authorizeBank('closing');

        $this->validate([
            'closeForm.ledger_id' => ['required', 'integer'],
            'closeForm.closing_date' => ['required', 'date', 'before_or_equal:today'],
            'closeForm.counted_amount' => ['nullable', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'closeForm.denominations.*' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'closeForm.reason' => ['nullable', 'string', 'max:300'],
        ], [
            'closeForm.denominations.*.integer' => __('A whole number of notes or coins.'),
        ], [
            'closeForm.ledger_id' => __('account'), 'closeForm.closing_date' => __('date'),
            'closeForm.counted_amount' => __('cash counted'), 'closeForm.reason' => __('reason'),
        ]);

        $form = $this->closeForm;

        try {
            // A short/over voucher is posted on this typed date: it must sit in the session.
            app(AccountsSessionWindow::class)->assertContains($form['closing_date'], 'closing_date');
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'closeForm');

            return;
        }

        $denominations = array_filter($form['denominations'] ?? [], fn ($c) => $c !== '' && $c !== null);

        try {
            $closing = app(CashClosingService::class)->close(
                (int) $form['ledger_id'],
                $form['closing_date'],
                $form['counted_amount'] !== '' ? $form['counted_amount'] : null,
                $denominations !== [] ? $denominations : null,
                $form['reason'] ?? null,
            );
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'closeForm');

            return;
        }

        $difference = (float) $closing->difference_amount;
        $this->toast(match (true) {
            $difference < 0 => __('Closed. :amount short, posted to :voucher.', ['amount' => Money::rupees(abs($difference)), 'voucher' => $closing->voucher?->number]),
            $difference > 0 => __('Closed. :amount over, posted to :voucher.', ['amount' => Money::rupees($difference), 'voucher' => $closing->voucher?->number]),
            default => __('Closed. The cash matches the books.'),
        });
        $this->closePanel();
    }

    // ============================================================ petty cash

    public function topUp(): void
    {
        $this->authorizeBank('petty');

        $this->validate([
            'topUpForm.from_ledger_id' => ['required', 'integer'],
            'topUpForm.date' => ['required', 'date', 'before_or_equal:today'],
        ], [], ['topUpForm.from_ledger_id' => __('from'), 'topUpForm.date' => __('date')]);

        try {
            app(AccountsSessionWindow::class)->assertContains($this->topUpForm['date'], 'date');
            $voucher = app(CashClosingService::class)->topUp((int) $this->topUpForm['from_ledger_id'], $this->topUpForm['date']);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'topUpForm');

            return;
        }

        $this->toast(__('Petty cash topped up with :amount (:voucher).', ['amount' => Money::rupees((float) $voucher->total_amount), 'voucher' => $voucher->number]));
    }

    // ============================================================ cheques

    public function startCheque(?int $id = null): void
    {
        $this->authorizeBank('cheques');
        $this->resetValidation();
        $this->chequeId = null;

        if ($id !== null) {
            $cheque = Cheque::query()->find($id);
            if ($cheque === null) {
                return;
            }

            $this->chequeId = $cheque->id;
            $this->chequeForm = [
                'direction' => $cheque->direction,
                'instrument_no' => (string) $cheque->instrument_no,
                'bank_code' => (string) $cheque->bank_code,
                'instrument_date' => $cheque->instrument_date->toDateString(),
                'amount' => (string) $cheque->amount,
                'party' => (string) $cheque->party,
                'voucher_number' => '',
            ];
        } else {
            $this->chequeForm = [
                'direction' => $this->direction !== '' ? $this->direction : Cheque::RECEIVED,
                'instrument_no' => '', 'bank_code' => '',
                'instrument_date' => app(AccountsSessionWindow::class)->defaultDate(),
                'amount' => '', 'party' => '', 'voucher_number' => '',
            ];
        }

        $this->drawer = 'cheque';
    }

    public function saveCheque(): void
    {
        $this->authorizeBank('cheques');

        $this->validate([
            'chequeForm.direction' => ['required', 'in:'.implode(',', Cheque::DIRECTIONS)],
            'chequeForm.instrument_no' => [$this->chequeId ? 'nullable' : 'required', 'string', 'max:30'],
            'chequeForm.bank_code' => ['nullable', 'string', Rule::in(app(LookupCatalogue::class)->codes('bank'))],
            'chequeForm.instrument_date' => ['required', 'date'],
            'chequeForm.amount' => [$this->chequeId ? 'nullable' : 'required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'chequeForm.party' => ['nullable', 'string', 'max:150'],
            'chequeForm.voucher_number' => ['nullable', 'string', 'max:30'],
        ], [], [
            'chequeForm.instrument_no' => __('cheque number'), 'chequeForm.instrument_date' => __('cheque date'),
            'chequeForm.amount' => __('amount'), 'chequeForm.party' => __('party'), 'chequeForm.bank_code' => __('bank'),
        ]);

        $service = app(ChequeService::class);

        try {
            if ($this->chequeId !== null) {
                $cheque = $service->updateDetails(Cheque::query()->findOrFail($this->chequeId), $this->chequeForm);
            } else {
                $cheque = $service->register($this->chequeForm);
            }
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'chequeForm');

            return;
        }

        $this->toast(__('Cheque :no saved.', ['no' => $cheque->instrument_no ?? '']));
        $this->closePanel();
    }

    public function askCheque(int $id, string $action): void
    {
        $this->authorizeBank('cheques');

        if (! in_array($action, ['deposit', 'clear', 'bounce', 'cancel'], true) || Cheque::query()->find($id) === null) {
            return;
        }

        $this->resetValidation();
        $this->chequeId = $id;
        $this->chequeAction = $action;
        $this->actionDate = app(AccountsSessionWindow::class)->defaultDate();
        $this->actionReason = '';
        $this->drawer = 'cheque-action';
    }

    public function applyCheque(): void
    {
        $this->authorizeBank('cheques');

        $needsReason = in_array($this->chequeAction, ['bounce', 'cancel'], true);
        $this->validate([
            'actionDate' => ['required', 'date', 'before_or_equal:today'],
            'actionReason' => [$needsReason ? 'required' : 'nullable', 'string', 'max:200'],
        ], [], ['actionDate' => __('date'), 'actionReason' => __('reason')]);

        $cheque = Cheque::query()->find($this->chequeId);
        if ($cheque === null) {
            $this->closePanel();

            return;
        }

        $service = app(ChequeService::class);

        try {
            match ($this->chequeAction) {
                'deposit' => $service->deposit($cheque, $this->actionDate),
                'clear' => $service->clear($cheque, $this->actionDate),
                'bounce' => $service->bounce($cheque, $this->actionDate, $this->actionReason),
                'cancel' => $service->cancel($cheque, $this->actionReason),
                default => null,
            };
        } catch (DomainRefusal $refusal) {
            $field = match ($refusal->field) {
                'reason' => 'actionReason',
                'deposited_on', 'cleared_on', 'bounced_on' => 'actionDate',
                default => null,
            };
            $field ? $this->addError($field, $refusal->getMessage()) : null;
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(match ($this->chequeAction) {
            'deposit' => __('Cheque :no marked deposited.', ['no' => $cheque->instrument_no]),
            'clear' => __('Cheque :no cleared.', ['no' => $cheque->instrument_no]),
            'bounce' => $cheque->fee_receipt_id
                ? __('Cheque :no bounced. The fee receipt was cancelled; the fee is due again.', ['no' => $cheque->instrument_no])
                : __('Cheque :no bounced. Its voucher was reversed.', ['no' => $cheque->instrument_no]),
            default => __('Cheque :no cancelled.', ['no' => $cheque->instrument_no]),
        });
        $this->closePanel();
    }

    // ============================================================ reconciliation

    public function startUpload(): void
    {
        $this->authorizeBank('reconcile');
        $this->resetValidation();
        $this->statementFile = null;
        $this->statementPath = null;
        $this->headings = [];
        $this->preview = [];
        $this->mapping = [];
        $this->uploaded = null;
        $this->drawer = 'upload';
    }

    /** The file arrives: kept on the private disk and its columns guessed. */
    public function updatedStatementFile(): void
    {
        $this->authorizeBank('reconcile');
        $this->uploaded = null;

        $this->validate([
            'statementFile' => ['required', 'file', 'max:5120', 'extensions:csv,xlsx'],
        ], ['statementFile.extensions' => __('Upload the statement as a CSV or an Excel (.xlsx) file.')], ['statementFile' => __('statement')]);

        /** @var TemporaryUploadedFile $file */
        $file = $this->statementFile;
        $extension = strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx';
        $relative = $file->storeAs('bank-statements', Str::ulid()->toString().'.'.$extension, 'local');

        try {
            $read = app(BankReconciliationService::class)->inspect(Storage::disk('local')->path((string) $relative));
        } catch (\Throwable $e) {
            report($e);
            Storage::disk('local')->delete((string) $relative);
            $this->addError('statementFile', __('The file could not be read. Save it again from the bank as CSV or .xlsx.'));

            return;
        }

        $this->statementPath = (string) $relative;
        $this->headerRow = $read['header_row'];
        $this->headings = array_map(fn ($h) => mb_substr($h, 0, 60), $read['headings']);
        $this->preview = array_map(fn ($row) => array_map(fn ($c) => mb_substr($c, 0, 40), $row), $read['preview']);
        $this->mapping = array_map(fn ($p) => $p === null ? '' : (string) $p, $read['mapping']);
    }

    public function importStatement(): void
    {
        $this->authorizeBank('reconcile');

        if ($this->statementPath === null || ! Storage::disk('local')->exists($this->statementPath)) {
            $this->addError('statementFile', __('Upload the statement first.'));

            return;
        }

        $service = app(BankReconciliationService::class);

        // Saving comes before matching: the match works on the saved lines.
        $this->progressSteps([
            ['label' => __('Reading the statement'), 'unit' => __('lines read'), 'weight' => 2],
            ['label' => __('Checking the lines'), 'unit' => __('lines'), 'weight' => 3],
            ['label' => __('Saving the lines'), 'unit' => __('lines'), 'weight' => 3],
            ['label' => __('Matching with the books'), 'unit' => __('lines'), 'weight' => 3],
        ]);

        try {
            $result = $service->import(
                (int) $this->bankLedgerId,
                Storage::disk('local')->path($this->statementPath),
                $this->headerRow,
                $this->mapping,
                null,
                $this->progressReporter(['read' => 1, 'check' => 2, 'save' => 3]),
            );
            $this->progress(4);
            $matched = $service->autoMatch((int) $this->bankLedgerId, null, $this->progressReporter(4));
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, '');

            return;
        }

        $this->progressDone();
        Storage::disk('local')->delete($this->statementPath);
        $this->statementPath = null;

        $message = __(':n lines read, :m matched to the books.', ['n' => $result['imported'], 'm' => $matched]);
        if ($result['duplicates'] > 0) {
            $message .= ' '.__(':d already uploaded were skipped.', ['d' => $result['duplicates']]);
        }
        $this->toast($message);

        if ($result['left_out'] === []) {
            if ($result['problems'] !== []) {
                $this->toastInfo(implode(' ', array_slice($result['problems'], 0, 3)));
            }

            $this->closePanel();

            return;
        }

        // Lines were left out: the panel stays open on what happened, with
        // those lines to download as they were on the statement.
        $this->uploaded = [
            'imported' => (int) $result['imported'],
            'matched' => $matched,
            'left_out' => count($result['left_out']),
            'file' => NotImported::keep('Statement', array_map(fn ($cell) => (string) Sheet::text($cell), $result['headings']), array_map(
                fn (array $l) => [$l['cells'], NotImported::reason($l['line'], $l['reason'])],
                $result['left_out'],
            )),
        ];
        $this->statementFile = null;
        $this->headings = [];
        $this->preview = [];
    }

    /** The statement lines that did not go in, with why (NotImported). */
    public function downloadNotImported(): ?BinaryFileResponse
    {
        $this->authorizeBank('reconcile', false);

        $download = NotImported::download($this->uploaded['file'] ?? null, 'bank-statement');

        if ($download === null) {
            $this->toastError(__('The list is no longer there. Upload the statement again.'));
        }

        return $download;
    }

    public function autoMatch(): void
    {
        $this->authorizeBank('reconcile');

        try {
            $matched = app(BankReconciliationService::class)->autoMatch((int) $this->bankLedgerId);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $matched > 0
            ? $this->toast(trans_choice('{1}1 statement line matched.|[2,*]:count statement lines matched.', $matched, ['count' => $matched]))
            : $this->toastInfo(__('Nothing more matched by amount and date. Tick the rest by hand.'));
    }

    public function pickStatementLine(int $id): void
    {
        $this->pickedStatementLine = $this->pickedStatementLine === $id ? null : $id;

        if ($this->pickedStatementLine !== null) {
            $line = BankStatementLine::query()->find($id);
            $this->clearOn = $line?->txn_date->toDateString() ?? $this->clearOn;
        }
    }

    public function clearLine(int $voucherLineId): void
    {
        $this->authorizeBank('reconcile');

        if (! $this->validDate($this->clearOn)) {
            $this->addError('clearOn', __('Choose the date the bank passed it.'));

            return;
        }

        try {
            app(BankReconciliationService::class)->clear($voucherLineId, $this->clearOn, $this->pickedStatementLine);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->pickedStatementLine = null;
        $this->toast(__('Marked cleared on :date.', ['date' => CarbonImmutable::parse($this->clearOn)->format('d/m/Y')]));
    }

    public function unclearLine(int $voucherLineId): void
    {
        $this->authorizeBank('reconcile');
        app(BankReconciliationService::class)->unclear($voucherLineId);
        $this->toast(__('The cleared mark was taken off.'));
    }

    public function postStatementLine(int $id): void
    {
        $this->authorizeBank('reconcile');

        try {
            $voucher = app(BankReconciliationService::class)->postFromStatement($id);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':voucher posted for :amount and matched.', ['voucher' => $voucher->number, 'amount' => Money::rupees((float) $voucher->total_amount)]));
    }

    public function downloadBrs(): ?StreamedResponse
    {
        $this->authorizeBank('reconcile', false);

        try {
            $brs = app(BankReconciliationService::class)->brs((int) $this->bankLedgerId, $this->asOf, $this->statementClosing !== '' ? $this->statementClosing : null);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return null;
        }

        $school = app(SchoolContext::class)->school();
        $pdf = Pdf::loadView('pdf.accounts.brs', ['brs' => $brs, 'school' => $school, 'letterhead' => Letterhead::lines($school)])->setPaper('a4');

        // Opens as a printable page first: paper, orientation, then Print or PDF.
        $this->redirect($pdf->printLater('brs-'.Str::slug($brs['ledger']->name).'-'.$brs['as_of'].'.pdf'));

        return null;
    }

    // ============================================================ render

    #[Layout('components.layouts.app')]
    public function render()
    {
        $data = ['tab' => $this->tab, 'canEdit' => Gate::allows(PageActions::ability(AccountsAbilities::bankTab($this->tab) ?? '', PageActions::EDIT))];

        if ($this->tab === 'closing' || $this->drawer === 'close') {
            $closings = app(CashClosingService::class);
            $data['cashLedgers'] = $closings->cashLedgers()->pluck('name', 'id')->all();
            if ($this->tab === 'closing' && $this->validDate($this->from) && $this->validDate($this->to)) {
                $data['closings'] = $closings->closings($this->from, $this->to, $this->cashLedgerId, $this->search);
            }
            if ($this->drawer === 'close') {
                $data['closePreview'] = $this->closePreview();
            }
        }

        if ($this->tab === 'petty') {
            $service = app(CashClosingService::class);
            $petty = $service->pettyCash();
            $data['petty'] = $petty;
            $data['topUpFrom'] = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->whereKeyNot($petty['ledger']->id)->orderBy('name')->pluck('name', 'id')->all();
            $data['pettyStatement'] = $this->validDate($this->from) && $this->validDate($this->to)
                ? $service->pettyStatement($this->from, $this->to, $this->search)
                : null;
        }

        if ($this->tab === 'cheques') {
            $cheques = app(ChequeService::class);
            $data['cheques'] = $this->card !== ''
                ? $cheques->openRegisterQuery($this->card, $this->search)->paginate(25)
                : ($this->validDate($this->from) && $this->validDate($this->to)
                ? $cheques->registerQuery($this->direction ?: null, $this->chequeStatus ?: null, $this->from, $this->to, $this->search)->paginate(25)
                : null);
            $data['openTotals'] = $cheques->openTotals();
        }

        if ($this->drawer === 'cheque') {
            $data['banks'] = app(LookupCatalogue::class)->options('bank');
        }

        if (in_array($this->drawer, ['cheque-action'], true) && $this->chequeId) {
            $data['actionCheque'] = Cheque::query()->find($this->chequeId);
        }

        if ($this->tab === 'reconcile' || $this->drawer === 'upload') {
            $reco = app(BankReconciliationService::class);
            $data['bankLedgers'] = $reco->bankLedgers()->pluck('name', 'id')->all();

            if ($this->tab === 'reconcile' && $this->bankLedgerId !== null && $this->validDate($this->asOf)) {
                $data['statementLines'] = $reco->statementLines($this->bankLedgerId, null, $this->asOf, onlyUnmatched: true, search: $this->search)->limit(300)->get();
                $data['unclearedLines'] = $reco->uncleared($this->bankLedgerId, $this->asOf, $this->search);
                $data['clearedLines'] = $reco->recentlyCleared($this->bankLedgerId, CarbonImmutable::parse($this->asOf)->subDays(45), $this->asOf, $this->search);

                try {
                    $data['brs'] = $reco->brs($this->bankLedgerId, $this->asOf, $this->statementClosing !== '' ? $this->statementClosing : null);
                } catch (DomainRefusal $refusal) {
                    $this->addError('statementClosing', $refusal->getMessage());
                    $data['brs'] = $reco->brs($this->bankLedgerId, $this->asOf);
                }
            }
        }

        return view('livewire.accounts.bank', $data);
    }

    // ============================================================ internal

    /** @return array{expected: string, counted: string, difference: string}|null */
    private function closePreview(): ?array
    {
        $ledgerId = (int) ($this->closeForm['ledger_id'] ?? 0);
        $date = (string) ($this->closeForm['closing_date'] ?? '');

        if ($ledgerId === 0 || ! $this->validDate($date)) {
            return null;
        }

        $service = app(CashClosingService::class);
        $expected = $service->expected($ledgerId, $date);

        try {
            $denominations = array_filter($this->closeForm['denominations'] ?? [], fn ($c) => $c !== '' && $c !== null);
            $counted = $denominations !== []
                ? CashClosingService::countOf($denominations)
                : (is_numeric($this->closeForm['counted_amount'] ?? null) ? number_format((float) $this->closeForm['counted_amount'], 2, '.', '') : null);
        } catch (DomainRefusal) {
            $counted = null;
        }

        return [
            'expected' => $expected,
            'counted' => $counted ?? '',
            'difference' => $counted !== null ? bcsub($counted, $expected, 2) : '',
        ];
    }

    /**
     * Each tab is its own page on Permissions, and changing anything on it
     * its Edit (owner, 2026-12-12; AccountsAbilities::BANK_TABS).
     */
    private function authorizeBank(string $tab, bool $edit = true): void
    {
        $page = AccountsAbilities::bankTab($tab);

        abort_unless($page !== null && Gate::allows($edit ? PageActions::ability($page, PageActions::EDIT) : $page), 403);
    }

    /** The tabs this person may open, in the screen's order. @return list<string> */
    private function openTabs(): array
    {
        return array_values(array_filter(self::TABS, fn (string $tab) => Gate::allows(AccountsAbilities::bankTab($tab))));
    }

    private function validDate(?string $value): bool
    {
        if ($value === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y);
    }

    private function refuse(DomainRefusal $refusal, string $form): void
    {
        if ($refusal->field !== null) {
            $this->addError($form !== '' ? $form.'.'.$refusal->field : $refusal->field, $refusal->getMessage());
        }

        $this->toastError($refusal->getMessage());
    }
}
