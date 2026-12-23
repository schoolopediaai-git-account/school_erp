<?php

namespace App\Livewire\Accounts;

use App\Exceptions\DomainRefusal;
use App\Livewire\Accounts\Concerns\UsesAccountsCompany;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Services\Accounts\AccountsSessionWindow;
use App\Services\Accounts\DayBookService;
use App\Services\Accounts\LedgerBalanceService;
use App\Services\Accounts\PostingService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The day book (M10-05): every voucher of a date range, newest first.
 *
 * The range is explicit - from and to, today and today by default - so the
 * reader always knows which days the list covers. A row opens a drawer with
 * the voucher in plain words, an "Accountant view" with its Dr/Cr lines, and
 * the actions: print, cancel (a reversal voucher - nothing is edited or
 * deleted), and approve or reject one that waits for approval (M10-24).
 * Cancelled vouchers stay in the list, marked.
 */
class DayBook extends Component
{
    use InteractsWithToasts;
    use UsesAccountsCompany;
    use WithPagination;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $type = '';

    /** Voucher no., a person's or vendor's name, narration or amount (Voucher::scopeSearch). */
    #[Url(except: '')]
    public string $search = '';

    #[Url]
    public ?int $ledger = null;

    #[Url]
    public string $status = '';

    #[Url]
    public ?int $by = null;

    /** The voucher open in the drawer. */
    #[Url]
    public ?int $open = null;

    /** Which reason box is showing in the drawer: 'cancel', 'reject' or null. */
    public ?string $asking = null;

    public string $reason = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('accounts.daybook'), 403);

        // One day: today, or the session's own day when another session is picked.
        $today = app(AccountsSessionWindow::class)->defaultDate();
        $this->from = $this->validDate($this->from) ? $this->from : $today;
        $this->to = $this->validDate($this->to) ? $this->to : $this->from;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['from', 'to', 'type', 'ledger', 'status', 'by', 'search'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['type', 'ledger', 'status', 'by', 'search']);
        $this->resetPage();
    }

    #[On('voucher-posted')]
    public function refreshList(): void {}

    public function show(int $id): void
    {
        $this->open = $id;
        $this->asking = null;
        $this->reason = '';
        $this->resetValidation();
    }

    public function closeVoucher(): void
    {
        $this->open = null;
        $this->asking = null;
        $this->reason = '';
    }

    public function ask(string $what): void
    {
        $this->asking = in_array($what, ['cancel', 'reject'], true) ? $what : null;
        $this->reason = '';
        $this->resetValidation();
    }

    public function cancelVoucher(): void
    {
        if (! $this->mayApprove() || ($voucher = $this->current()) === null) {
            return;
        }

        if (($owner = self::ownedElsewhere($voucher)) !== null) {
            $this->toastError($owner['message']);

            return;
        }

        $this->validate(['reason' => ['required', 'string', 'max:200']], [], ['reason' => __('reason')]);

        try {
            $reversal = app(PostingService::class)->cancel($voucher, $this->reason);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal);

            return;
        }

        $this->asking = null;
        $this->toast(__(':number cancelled. Reversal :reversal posted on :date.', [
            'number' => $voucher->number, 'reversal' => $reversal->number, 'date' => $reversal->voucher_date->format('d/m/Y'),
        ]));
    }

    public function approveVoucher(): void
    {
        if (! $this->mayApprove() || ($voucher = $this->current()) === null) {
            return;
        }

        try {
            app(PostingService::class)->approve($voucher);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal);

            return;
        }

        $this->toast(__(':number approved and posted.', ['number' => $voucher->number]));
    }

    public function rejectVoucher(): void
    {
        if (! $this->mayApprove() || ($voucher = $this->current()) === null) {
            return;
        }

        $this->validate(['reason' => ['required', 'string', 'max:200']], [], ['reason' => __('reason')]);

        try {
            app(PostingService::class)->reject($voucher, $this->reason);
        } catch (DomainRefusal $refusal) {
            $this->refuse($refusal);

            return;
        }

        $this->asking = null;
        $this->toast(__(':number rejected.', ['number' => $voucher->number]));
    }

    private function mayApprove(): bool
    {
        if (Gate::allows('accounts.approve')) {
            return true;
        }

        $this->toastError(__('Cancelling, approving and rejecting vouchers needs the “Approve vouchers” permission.'));

        return false;
    }

    /**
     * A voucher another screen posted is cancelled on that screen, never here:
     * cancelling a fee receipt's voucher from the day book would leave the
     * receipt standing, and a vendor bill's would leave its open item unpaid
     * forever. Null when the day book may cancel it (a hand-made entry).
     *
     * @return array{message: string, route: ?string}|null
     */
    public static function ownedElsewhere(Voucher $voucher): ?array
    {
        if ($voucher->source_type === null) {
            return null;
        }

        return match ($voucher->source_type) {
            'fee_receipt', 'fee_refund' => [
                'message' => __('Posted from Fees. Cancel the receipt or refund in Fees; the reversal follows here.'),
                'route' => Route::has('fees.collect') ? route('fees.collect') : null,
            ],
            'vendor_bill', 'vendor_payment', 'vendor_discount' => [
                'message' => __('Posted from a Purchase bill or vendor payment. Cancel it on the Vendors page, so the bill-wise balance stays right.'),
                'route' => Route::has('accounts.vendors') ? route('accounts.vendors') : null,
            ],
            // Voucher entry keeps bill-wise details with the voucher (M10-68):
            // it is altered or cancelled there, so the bills stay right.
            'voucher_entry' => [
                'message' => __('Entered on Voucher entry. Alter or cancel it there, so its bill-wise references stay right.'),
                'route' => Route::has('accounts.voucher') ? route('accounts.voucher', ['alter' => $voucher->id]) : null,
            ],
            'opening_balances' => [
                'message' => __('Opening Balance voucher. Change it on the Opening Balance page.'),
                'route' => Route::has('accounts.opening-balances') ? route('accounts.opening-balances') : null,
            ],
            default => [
                'message' => __('Posted automatically by another screen; cancel it there.'),
                'route' => null,
            ],
        };
    }

    private function current(): ?Voucher
    {
        return $this->open ? Voucher::query()->find($this->open) : null;
    }

    private function refuse(DomainRefusal $refusal): void
    {
        if ($refusal->field === 'reason') {
            $this->addError('reason', $refusal->getMessage());
        } else {
            $this->toastError($refusal->getMessage());
        }
    }

    private function validDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $book = app(DayBookService::class);

        $filters = [
            'from' => $this->from, 'to' => $this->to, 'type' => $this->type ?: null,
            'ledger' => $this->ledger, 'status' => $this->status ?: null, 'by' => $this->by,
            'search' => $this->search,
        ];

        $query = $book->vouchers($filters);
        $total = (clone $query)->where('status', Voucher::POSTED)->whereNull('reversal_of_id')->sum('total_amount');

        $voucher = $this->open
            ? Voucher::query()->with(['lines.ledger', 'creator:id,name', 'approver:id,name', 'canceller:id,name', 'reverses', 'reversal', 'party'])->find($this->open)
            : null;

        return view('livewire.accounts.day-book', [
            'vouchers' => $query->paginate(25),
            'total' => LedgerBalanceService::grouped((string) $total),
            'voucher' => $voucher,
            'ledgers' => Ledger::query()->orderBy('name')->pluck('name', 'id')->all(),
            'people' => $book->enteredBy()->all(),
            'canApprove' => Gate::allows('accounts.approve'),
            // Excel and Print carry every voucher these filters leave (DayBookExportController).
            'excel' => route('accounts.daybook.export', ['format' => 'xlsx'] + array_filter($filters, fn ($v) => $v !== null && $v !== '')),
            'pdf' => route('accounts.daybook.export', ['format' => 'pdf'] + array_filter($filters, fn ($v) => $v !== null && $v !== '')),
        ]);
    }
}
