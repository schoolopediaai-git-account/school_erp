<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\OpeningBillService;
use App\Services\Accounts\VendorService;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * A vendor's pending bill, in three steps (owner, 2026-10-11: "non accounts
 * person vi easyly samjhe vendor ka pending bill kaha entry hoga"): who gave
 * it, what it says, check and save.
 *
 * The same booking as Vendors' Record bill (VendorService::recordBill), with
 * the one accounting choice there made for the person: a bill from a closed
 * year, a locked month or before go-live is booked today against Prior
 * period expense, keeping its own date. A bill from before go-live that the
 * opening balances already counted is not booked at all - it belongs on
 * Opening bills, and the page says so.
 *
 * Its words are the common accounting ones office staff already use -
 * vendor, bill no., expense head, opening balance - never Dr/Cr or journal.
 */
class SupplierBill extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;

    /** Booked on its own date. */
    public const ON_ITS_DATE = 'on_its_date';

    /** Booked today against Prior period expense. */
    public const AS_OLD = 'as_old';

    /** Already in the opening balances: Opening bills, not here. */
    public const IN_OPENING = 'in_opening';

    public int $step = 1;

    /** 'list' or 'new'. */
    public string $who = 'list';

    public string $vendorId = '';

    public string $newName = '';

    public string $newPhone = '';

    public string $billNo = '';

    public string $billDate = '';

    public string $amount = '';

    public string $ledgerId = '';

    public string $note = '';

    /** Only asked for a bill from before go-live: 'yes' it was counted then, 'no' it was left out. */
    public string $inOpening = '';

    /** The bill just saved, for the last screen. */
    public ?int $savedId = null;

    public function mount(ChartOfAccountsService $chart): void
    {
        abort_unless(Gate::allows('accounts.supplier-bill'), 403);

        $chart->ensureInstalled();
        $this->billDate = app(AccountsSessionWindow::class)->defaultDate();
    }

    public function next(): void
    {
        if ($this->step === 1) {
            $this->checkWho();
            $this->step = 2;

            return;
        }

        if ($this->step === 2) {
            $this->checkBill();
            $this->step = 3;
        }
    }

    public function back(): void
    {
        $this->resetValidation();
        $this->step = max(1, $this->step - 1);
    }

    public function goToStep(int $step): void
    {
        // Forward only through the checks; back any time.
        if ($step < $this->step) {
            $this->resetValidation();
            $this->step = max(1, $step);
        }
    }

    public function save(VendorService $vendors): void
    {
        abort_unless(Gate::allows('accounts.supplier-bill:add'), 403);

        $this->checkWho();
        $this->checkBill();

        $way = $this->way();
        if ($way === self::IN_OPENING) {
            return;
        }

        try {
            // A new name is made here, then chosen, so a refused bill does
            // not make it twice.
            if ($this->who === 'new') {
                $vendor = $vendors->createVendor(['name' => trim($this->newName), 'phone' => trim($this->newPhone)]);
                $this->who = 'list';
                $this->vendorId = (string) $vendor->id;
                $this->newName = $this->newPhone = '';
            }

            $old = $way === self::AS_OLD;
            $ledger = $old ? Ledger::query()->where('system_key', 'prior_period_expense')->value('id') : (int) $this->ledgerId;
            $what = $this->ledgerName();

            $item = $vendors->recordBill((int) $this->vendorId, [
                'bill_no' => trim($this->billNo),
                'bill_date' => $this->billDate,
                'voucher_date' => $this->postOn($way),
                'narration' => trim($this->note),
                'lines' => [['ledger_id' => $ledger, 'amount' => $this->amount, 'narration' => $old ? $what : null]],
            ]);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $this->savedId = $item->id;
        $this->toast(__('Bill saved.'));
    }

    /** After saving: the same three steps again, empty. */
    public function another(): void
    {
        $this->reset(['step', 'who', 'vendorId', 'newName', 'newPhone', 'billNo', 'amount', 'ledgerId', 'note', 'inOpening', 'savedId']);
        $this->billDate = app(AccountsSessionWindow::class)->defaultDate();
        $this->resetValidation();
    }

    #[Layout('components.layouts.app')]
    public function render(VendorService $vendors, OpeningBillService $opening)
    {
        $saved = $this->savedId ? OpenItem::query()->with('voucher')->find($this->savedId) : null;

        return view('livewire.accounts.supplier-bill', [
            'vendorOptions' => $vendors->vendors()->orderBy('name')->pluck('name', 'id')->all(),
            'ledgerOptions' => $vendors->billLedgers()->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', '!=', 'prior_period_expense'))->pluck('name', 'id')->all(),
            'goLiveOn' => $opening->goLiveOn(),
            'askOpening' => $this->asksAboutOpening(),
            'way' => $this->step === 3 ? $this->way() : null,
            'postOn' => $this->step === 3 && $this->validDate($this->billDate) ? $this->postOn($this->way()) : null,
            'shopName' => $this->shopName(),
            'what' => $this->ledgerName(),
            'saved' => $saved,
            'savedVendor' => $saved?->party_ledger_id,
            'canOpening' => Gate::allows('accounts.opening-bills:edit'),
        ]);
    }

    // ------------------------------------------------------------ internal

    private function checkWho(): void
    {
        if ($this->who === 'new') {
            $this->validate(
                ['newName' => ['required', 'string', 'max:120'], 'newPhone' => ['nullable', 'digits:10']],
                ['newName.required' => __('Enter the vendor name.'), 'newPhone.digits' => __('Mobile number must be 10 digits.')],
            );

            // VendorService refuses a name twice; say it before step 2.
            $taken = Ledger::query()->where('name', trim($this->newName))->first();
            if ($taken) {
                $inList = app(VendorService::class)->vendors()->whereKey($taken->id)->exists();
                $message = $inList
                    ? __('This vendor already exists. Select it under Existing vendor.')
                    : __('This name is already used for another ledger. Add the city or a detail to make it different.');
                throw ValidationException::withMessages(['newName' => $message]);
            }

            return;
        }

        $this->who = 'list';
        $this->validate(
            ['vendorId' => ['required', 'integer']],
            ['vendorId.required' => __('Select a vendor.'), 'vendorId.integer' => __('Select a vendor.')],
        );
    }

    private function checkBill(): void
    {
        $this->validate([
            'billNo' => ['required', 'string', 'max:60'],
            'billDate' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'ledgerId' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:300'],
            'inOpening' => [$this->asksAboutOpening() ? 'required' : 'nullable', 'in:yes,no'],
        ], [
            'billNo.required' => __('Enter the bill number.'),
            'billDate.required' => __('Select the bill date.'),
            'billDate.before_or_equal' => __('Bill date cannot be in the future.'),
            'amount.required' => __('Enter the bill amount.'),
            'amount.numeric' => __('Enter a valid amount, e.g. 1500 or 1500.50.'),
            'amount.gt' => __('Amount must be greater than zero.'),
            'amount.regex' => __('Enter a valid amount, e.g. 1500 or 1500.50.'),
            'ledgerId.required' => __('Select the expense ledger.'),
            'inOpening.required' => __('Select Yes or No.'),
        ]);

        // A bill posted on its own date is a voucher typed here: that date
        // falls inside the top-bar session. An old bill posts on postOn().
        if ($this->way() === self::ON_ITS_DATE) {
            try {
                app(AccountsSessionWindow::class)->assertContains($this->billDate, 'billDate');
            } catch (DomainRefusal $refusal) {
                throw ValidationException::withMessages(['billDate' => $refusal->getMessage()]);
            }
        }
    }

    /**
     * The voucher's date: the bill date when it posts on its own date; an old
     * bill (closed month or year, or before go-live) posts on the day a new
     * voucher starts in the top-bar session - today inside it.
     */
    private function postOn(string $way): string
    {
        return $way === self::AS_OLD ? app(AccountsSessionWindow::class)->defaultDate() : $this->billDate;
    }

    /**
     * Whether to ask "was it counted on the first day?": only for a bill from
     * before go-live of a shop the opening balances say the school owed.
     */
    private function asksAboutOpening(): bool
    {
        $goLive = app(OpeningBillService::class)->goLiveOn();

        if ($goLive === null || $this->who !== 'list' || ! ctype_digit($this->vendorId) || ! $this->validDate($this->billDate)) {
            return false;
        }

        return CarbonImmutable::parse($this->billDate)->lt($goLive)
            && bccomp(app(OpeningBillService::class)->openingFor((int) $this->vendorId), '0', 2) > 0;
    }

    /** How the bill will be saved: on its own date, as an old bill today, or not here at all. */
    private function way(): string
    {
        if (! $this->validDate($this->billDate)) {
            return self::ON_ITS_DATE;
        }

        $date = CarbonImmutable::parse($this->billDate);
        $goLive = app(OpeningBillService::class)->goLiveOn();

        if ($goLive !== null && $date->lt($goLive)) {
            return $this->asksAboutOpening() && $this->inOpening === 'yes' ? self::IN_OPENING : self::AS_OLD;
        }

        $years = app(FinancialYearService::class);

        return $years->forDate($date)->status === FinancialYear::CLOSED || $years->isMonthLocked($date)
            ? self::AS_OLD
            : self::ON_ITS_DATE;
    }

    private function shopName(): string
    {
        if ($this->who === 'new') {
            return trim($this->newName);
        }

        return ctype_digit($this->vendorId) ? (string) Ledger::query()->whereKey((int) $this->vendorId)->value('name') : '';
    }

    private function ledgerName(): string
    {
        return ctype_digit($this->ledgerId) ? (string) Ledger::query()->whereKey((int) $this->ledgerId)->value('name') : '';
    }

    private function validDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;
    }

    public static function rupees(string|float $amount): string
    {
        return Money::rupees((float) $amount);
    }
}
