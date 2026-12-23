<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\PagesALedgerStatement;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Livewire\Concerns\PicksACard;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\VendorService;
use App\Support\Fees\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Vendors (M10-20): who the school buys from on credit, what is still owed
 * to each - bill by bill, across financial years - and paying them.
 *
 * Thin (ADR-002): every figure and every write is VendorService's. The list
 * stays on the page; a vendor, a new bill and a payment each open in the
 * side panel over it.
 */
class Vendors extends Component
{
    use InteractsWithToasts, PagesALedgerStatement, PicksACard, WithPagination;
    use UsesAccountsCompany;

    private const TABS = ['bills', 'statement', 'ageing'];

    #[Url(except: '')]
    public string $search = '';

    /** The vendor open in the side panel. */
    #[Url(as: 'vendor')]
    public ?int $vendorId = null;

    /** What the side panel shows: detail, form (add / edit), bill, pay. Null = closed. */
    #[Url(as: 'panel')]
    public ?string $drawer = null;

    #[Url(as: 'tab', except: 'bills')]
    public string $tab = 'bills';

    /** @var array<string, string> */
    public array $vendorForm = [];

    /** @var array<string, mixed> */
    public array $billForm = [];

    /** @var array<string, mixed> */
    public array $payForm = [];

    /** Bill amount per open item id, as typed: '' = not ticked. @var array<int|string, string> */
    public array $picks = [];

    public bool $confirmingRemove = false;

    public ?int $cancellingBillId = null;

    public string $cancelReason = '';

    public ?int $discountBillId = null;

    public string $discountReason = '';

    public function mount(): void
    {
        abort_unless(Gate::allows('accounts.vendors'), 403);

        app(ChartOfAccountsService::class)->ensureInstalled();

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'bills';
        }

        // A bookmarked panel opens the way its button does.
        match ($this->drawer) {
            'detail' => $this->vendorId ? $this->open($this->vendorId) : $this->close(),
            'form' => $this->vendorId ? $this->edit($this->vendorId) : $this->startAdding(),
            'bill' => $this->startBill($this->vendorId),
            'pay' => $this->startPay($this->vendorId),
            default => $this->drawer = null,
        };
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    // ------------------------------------------------------------ panels

    public function open(int $id): void
    {
        if (! $this->vendorOrNull($id)) {
            $this->close();

            return;
        }

        $this->resetPanels();
        $this->card = '';
        $this->vendorId = $id;
        $this->drawer = 'detail';
        $this->resetStatementRange();
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'bills';
        if ($this->tab !== 'bills') {
            $this->card = '';
        }
    }

    /**
     * The panel's "Pending bills" tile: the Bill-wise list shows only the
     * bills it counts, without the advances.
     *
     * @return array<string, string>
     */
    protected function cardLabels(): array
    {
        return ['bills' => __('Pending bills')];
    }

    /** The tile works from any tab of the panel: it opens Bill-wise first. */
    public function pickBills(): void
    {
        $this->tab = 'bills';
        $this->pickCard('bills');
    }

    /**
     * Overrides PicksACard's: the tile narrows the panel's list, so the
     * vendor list behind the panel keeps its page.
     */
    private function afterCardPicked(): void {}

    public function close(): void
    {
        $this->resetPanels();
        $this->drawer = null;
        $this->vendorId = null;
        $this->tab = 'bills';
        $this->card = '';
    }

    public function startAdding(): void
    {
        $this->resetPanels();
        $this->vendorId = null;
        $this->drawer = 'form';
        $this->vendorForm = ['name' => '', 'phone' => '', 'email' => '', 'address' => '', 'gstin' => '', 'pan' => '', 'tds_rate' => '', 'notes' => ''];
    }

    public function edit(int $id): void
    {
        $vendor = $this->vendorOrNull($id);
        if (! $vendor) {
            $this->close();

            return;
        }

        $profile = app(VendorService::class)->profile($vendor);
        $this->resetPanels();
        $this->vendorId = $vendor->id;
        $this->drawer = 'form';
        $this->vendorForm = [
            'name' => $vendor->name,
            'phone' => (string) $profile?->phone,
            'email' => (string) $profile?->email,
            'address' => (string) $profile?->address,
            'gstin' => (string) $profile?->gstin,
            'pan' => (string) $profile?->pan,
            'tds_rate' => $profile?->tds_rate !== null ? rtrim(rtrim((string) $profile->tds_rate, '0'), '.') : '',
            'notes' => (string) $profile?->notes,
        ];
    }

    public function startBill(?int $vendorId = null): void
    {
        $this->resetPanels();
        $this->vendorId = $vendorId && $this->vendorOrNull($vendorId) ? $vendorId : null;
        $this->drawer = 'bill';
        $this->billForm = [
            'vendor_id' => $this->vendorId ? (string) $this->vendorId : '',
            'bill_no' => '',
            'bill_date' => app(AccountsSessionWindow::class)->defaultDate(),
            'prior_period' => false,
            'narration' => '',
            'lines' => [['ledger_id' => '', 'amount' => '', 'narration' => '']],
        ];
    }

    public function addBillLine(): void
    {
        $this->billForm['lines'][] = ['ledger_id' => '', 'amount' => '', 'narration' => ''];
    }

    public function removeBillLine(int $index): void
    {
        unset($this->billForm['lines'][$index]);
        $this->billForm['lines'] = array_values($this->billForm['lines']);

        if ($this->billForm['lines'] === []) {
            $this->addBillLine();
        }
    }

    public function startPay(?int $vendorId = null): void
    {
        $this->resetPanels();
        $this->vendorId = $vendorId && $this->vendorOrNull($vendorId) ? $vendorId : null;
        $this->drawer = 'pay';

        $through = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderByRaw("system_key = 'bank' DESC")->orderBy('id')->value('id');

        $this->payForm = [
            'vendor_id' => $this->vendorId ? (string) $this->vendorId : '',
            'date' => app(AccountsSessionWindow::class)->defaultDate(),
            'through_ledger_id' => $through ? (string) $through : '',
            'amount' => '',
            'tds_amount' => '',
            'reference' => '',
            'narration' => '',
        ];
        $this->picks = [];
    }

    /** A different vendor on the pay panel brings its own bills. */
    public function updatedPayFormVendorId(): void
    {
        $this->vendorId = $this->payForm['vendor_id'] !== '' ? (int) $this->payForm['vendor_id'] : null;
        $this->picks = [];
        $this->payForm['amount'] = '';
        $this->payForm['tds_amount'] = '';
    }

    public function updatedBillFormVendorId(): void
    {
        $this->vendorId = $this->billForm['vendor_id'] !== '' ? (int) $this->billForm['vendor_id'] : null;
    }

    /** Tick a bill: the whole of what is left on it; untick: nothing. */
    public function toggleBill(int $itemId): void
    {
        if (($this->picks[$itemId] ?? '') !== '') {
            $this->picks[$itemId] = '';
        } else {
            $row = collect($this->openBills())->first(fn ($r) => $r['item']->id === $itemId);
            $this->picks[$itemId] = $row ? $row['remaining'] : '';
        }

        $this->syncPayAmount();
    }

    public function updatedPicks(): void
    {
        $this->syncPayAmount();
    }

    /** Fill TDS at the vendor's rate on the amount being paid. */
    public function applyTds(): void
    {
        $vendor = $this->vendorOrNull((int) ($this->payForm['vendor_id'] ?? 0));
        $rate = $vendor ? app(VendorService::class)->profile($vendor)?->tds_rate : null;
        $amount = Money::parse($this->payForm['amount'] ?? '') ?? 0.0;

        if ($rate === null || $amount <= 0) {
            $this->toastInfo(__('Set a TDS rate on the vendor and an amount first.'));

            return;
        }

        $this->payForm['tds_amount'] = number_format(round($amount * (float) $rate / 100, 2), 2, '.', '');
    }

    // ------------------------------------------------------------- saving

    public function saveVendor(): void
    {
        abort_unless(Gate::allows($this->vendorId ? 'accounts.vendors:edit' : 'accounts.vendors:add'), 403);

        $this->validate([
            'vendorForm.name' => ['required', 'string', 'max:120'],
            'vendorForm.phone' => ['nullable', 'digits:10'],
            'vendorForm.email' => ['nullable', 'email', 'max:120'],
            'vendorForm.address' => ['nullable', 'string', 'max:300'],
            'vendorForm.gstin' => ['nullable', 'regex:/^[0-9]{2}[A-Za-z0-9]{13}$/'],
            'vendorForm.pan' => ['nullable', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'vendorForm.tds_rate' => ['nullable', 'numeric', 'min:0', 'max:99.99'],
            'vendorForm.notes' => ['nullable', 'string', 'max:500'],
        ], [
            'vendorForm.gstin.regex' => __('A GSTIN is 15 characters, starting with the 2-digit state code.'),
            'vendorForm.pan.regex' => __('A PAN reads like ABCDE1234F.'),
        ], [
            'vendorForm.name' => __('name'), 'vendorForm.phone' => __('phone'), 'vendorForm.email' => __('email'),
            'vendorForm.tds_rate' => __('TDS rate'),
        ]);

        $service = app(VendorService::class);

        try {
            $vendor = $this->vendorId
                ? $service->updateVendor($service->vendor($this->vendorId), $this->vendorForm)
                : $service->createVendor($this->vendorForm);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'vendorForm');

            return;
        }

        $this->toast(__(':name saved.', ['name' => $vendor->name]));
        $this->open($vendor->id);
    }

    public function confirmRemove(): void
    {
        $this->confirmingRemove = true;
    }

    public function cancelRemove(): void
    {
        $this->confirmingRemove = false;
    }

    public function removeVendor(): void
    {
        abort_unless(Gate::allows('accounts.vendors:delete'), 403);

        $service = app(VendorService::class);
        $this->confirmingRemove = false;

        try {
            $vendor = $service->vendor((int) $this->vendorId);
            $service->removeVendor($vendor);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->toast(__(':name removed.', ['name' => $vendor->name]));
        $this->close();
    }

    public function saveBill(): void
    {
        abort_unless(Gate::allows('accounts.vendors:add'), 403);

        $this->validate([
            'billForm.vendor_id' => ['required', 'integer'],
            'billForm.bill_no' => ['required', 'string', 'max:60'],
            'billForm.bill_date' => ['required', 'date', 'before_or_equal:today'],
            'billForm.narration' => ['nullable', 'string', 'max:300'],
            'billForm.lines' => ['required', 'array', 'min:1'],
            'billForm.lines.*.ledger_id' => ['required', 'integer'],
            'billForm.lines.*.amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'billForm.lines.*.narration' => ['nullable', 'string', 'max:200'],
        ], [
            'billForm.lines.*.ledger_id.required' => __('Choose what this line was for.'),
            'billForm.lines.*.amount.required' => __('Enter the amount.'),
            'billForm.lines.*.amount.gt' => __('Enter an amount more than zero.'),
            'billForm.lines.*.amount.regex' => __('Rupees and up to two digits of paise.'),
        ], [
            'billForm.vendor_id' => __('vendor'), 'billForm.bill_no' => __('bill number'), 'billForm.bill_date' => __('bill date'),
        ]);

        $form = $this->billForm;
        $window = app(AccountsSessionWindow::class);
        // A prior-period bill posts on the day a new voucher starts in the
        // top-bar session; any other bill on its own date, which must fall
        // inside that session (a voucher typed here).
        $form['voucher_date'] = ! empty($form['prior_period']) ? $window->defaultDate() : $form['bill_date'];

        try {
            if (empty($form['prior_period'])) {
                $window->assertContains((string) $form['bill_date'], 'bill_date');
            }

            $item = app(VendorService::class)->recordBill((int) $form['vendor_id'], $form);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'billForm');

            return;
        }

        $this->toast(__('Bill :no booked — :amount (:voucher).', [
            'no' => $item->reference, 'amount' => Money::rupees((float) $item->amount), 'voucher' => $item->voucher?->number,
        ]));
        $this->open((int) $form['vendor_id']);
    }

    public function savePayment(): void
    {
        abort_unless(Gate::allows('accounts.vendors:add'), 403);

        $this->validate([
            'payForm.vendor_id' => ['required', 'integer'],
            'payForm.date' => ['required', 'date', 'before_or_equal:today'],
            'payForm.through_ledger_id' => ['required', 'integer'],
            'payForm.amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'payForm.tds_amount' => ['nullable', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'payForm.reference' => ['nullable', 'string', 'max:60'],
            'payForm.narration' => ['nullable', 'string', 'max:300'],
            'picks.*' => ['nullable', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,2})?$/'],
        ], [], [
            'payForm.vendor_id' => __('vendor'), 'payForm.date' => __('date'), 'payForm.through_ledger_id' => __('paid from'),
            'payForm.amount' => __('amount'), 'payForm.tds_amount' => __('TDS'), 'picks.*' => __('amount against the bill'),
        ]);

        $vendorId = (int) $this->payForm['vendor_id'];

        try {
            app(AccountsSessionWindow::class)->assertContains((string) $this->payForm['date']);

            $voucher = app(VendorService::class)->payVendor($vendorId, $this->payForm + [
                'allocations' => array_filter($this->picks, fn ($v) => $v !== '' && $v !== null),
            ]);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal, 'payForm');

            return;
        }

        $this->toast(__('Payment :number — :amount to :vendor.', [
            'number' => $voucher->number, 'amount' => Money::rupees((float) $voucher->total_amount), 'vendor' => $voucher->party?->name,
        ]));
        $this->open($vendorId);
    }

    public function askCancelBill(int $itemId): void
    {
        $this->cancellingBillId = $itemId;
        $this->cancelReason = '';
        $this->resetValidation();
    }

    public function cancelBill(): void
    {
        abort_unless(Gate::allows('accounts.vendors:delete'), 403);

        $this->validate(['cancelReason' => ['required', 'string', 'max:200']], [], ['cancelReason' => __('reason')]);

        $item = OpenItem::query()->where('party_ledger_id', $this->vendorId)->find($this->cancellingBillId);

        try {
            abort_if($item === null, 404);
            app(VendorService::class)->cancelBill($item, $this->cancelReason);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->cancellingBillId = null;
        $this->toast(__('Bill :no cancelled. A reversal voucher was posted.', ['no' => $item->reference]));
    }

    public function askDiscount(int $itemId): void
    {
        $this->discountBillId = $itemId;
        $this->discountReason = '';
        $this->resetValidation();
    }

    /** What is left on a bill, let go by the vendor (needs accounts.approve, M10-42). */
    public function settleDiscount(): void
    {
        abort_unless(Gate::allows('accounts.vendors:edit') && Gate::allows('accounts.approve'), 403);

        $this->validate(['discountReason' => ['required', 'string', 'max:200']], [], ['discountReason' => __('reason')]);

        $item = OpenItem::query()->where('party_ledger_id', $this->vendorId)->find($this->discountBillId);

        try {
            abort_if($item === null, 404);
            $voucher = app(VendorService::class)->settleWithDiscount($item, now(), $this->discountReason);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->discountBillId = null;
        $this->toast(__(':amount on bill :no settled as a discount (:voucher).', [
            'amount' => Money::rupees((float) $voucher->total_amount), 'no' => $item->reference, 'voucher' => $voucher->number,
        ]));
    }

    /** Set the vendor's advances against its oldest open bills. */
    public function applyAdvances(): void
    {
        abort_unless(Gate::allows('accounts.vendors:edit'), 403);

        try {
            $done = app(VendorService::class)->applyAdvances((int) $this->vendorId);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        bccomp($done, '0', 2) > 0
            ? $this->toast(__(':amount of advance set against the oldest bills.', ['amount' => Money::rupees((float) $done)]))
            : $this->toastInfo(__('There was no open bill to set the advance against.'));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(VendorService::class);

        $vendors = $service->listQuery($this->search)->paginate(25);

        $ids = collect($vendors->items())->map(fn (Ledger $l) => $l->id)->all();
        $vendor = $this->vendorId ? $this->vendorOrNull($this->vendorId) : null;
        // The statement opens on the top-bar session - its first day to
        // today, or to its last day when it is over - and pages from the
        // database (PagesALedgerStatement).
        $window = app(AccountsSessionWindow::class);
        [$statementFrom, $statementTo] = $this->statementRange();

        return view('livewire.accounts.vendors', [
            'vendors' => $vendors,
            'summaries' => $service->summaries($ids),
            'vendor' => $vendor,
            'profile' => $vendor ? $service->profile($vendor) : null,
            'balance' => $vendor ? $service->balance($vendor->id) : null,
            'outstanding' => $vendor && $this->drawer === 'detail' ? $service->outstanding($vendor->id) : [],
            'statement' => $vendor && $this->drawer === 'detail' && $this->tab === 'statement'
                ? $service->statementPage($vendor->id, $statementFrom, $statementTo, $this->statementSearch, self::STATEMENT_PER_PAGE, self::STATEMENT_PAGE_NAME)
                : null,
            'ageing' => $vendor && $this->drawer === 'detail' && $this->tab === 'ageing' ? $service->ageing($vendor->id) : null,
            'openBills' => $this->drawer === 'pay' ? $this->openBills() : [],
            'vendorOptions' => in_array($this->drawer, ['bill', 'pay'], true) ? $service->vendors()->orderBy('name')->pluck('name', 'id')->all() : [],
            'billLedgers' => $this->drawer === 'bill' ? $service->billLedgers()->pluck('name', 'id')->all() : [],
            'moneyLedgers' => $this->drawer === 'pay' ? Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->orderBy('name')->pluck('name', 'id')->all() : [],
            'currentYear' => $window->bounds()[2],
            'statementRangeFrom' => $statementFrom,
            'statementRangeTo' => $statementTo,
            'billTotal' => $this->drawer === 'bill' ? $this->billTotal() : 0.0,
            'canDiscount' => Gate::allows('accounts.approve'),
        ]);
    }

    // ------------------------------------------------------------ internal

    private function vendorOrNull(int $id): ?Ledger
    {
        try {
            return app(VendorService::class)->vendor($id);
        } catch (DomainRefusal) {
            return null;
        }
    }

    /** @return list<array<string, mixed>> */
    private function openBills(): array
    {
        $id = (int) ($this->payForm['vendor_id'] ?? 0);

        if ($id === 0) {
            return [];
        }

        return array_values(array_filter(
            app(VendorService::class)->outstanding($id),
            fn ($row) => $row['item']->kind === OpenItem::BILL,
        ));
    }

    private function syncPayAmount(): void
    {
        $sum = '0.00';
        foreach ($this->picks as $value) {
            if (is_numeric($value) && (float) $value > 0) {
                $sum = bcadd($sum, number_format((float) $value, 2, '.', ''), 2);
            }
        }

        $this->payForm['amount'] = bccomp($sum, '0', 2) > 0 ? $sum : '';
    }

    private function billTotal(): float
    {
        return array_reduce($this->billForm['lines'] ?? [], fn (float $sum, $line) => $sum + (is_numeric($line['amount'] ?? null) ? (float) $line['amount'] : 0.0), 0.0);
    }

    private function refuse(DomainRefusal $refusal, string $form): void
    {
        $field = match ($refusal->field) {
            null => null,
            'allocations' => 'picks',
            default => $form.'.'.$refusal->field,
        };

        $field ? $this->addError($field, $refusal->getMessage()) : $this->toastError($refusal->getMessage());

        if ($field) {
            $this->toastError($refusal->getMessage());
        }
    }

    private function resetPanels(): void
    {
        $this->confirmingRemove = false;
        $this->cancellingBillId = null;
        $this->discountBillId = null;
        $this->picks = [];
        $this->resetValidation();
    }
}
