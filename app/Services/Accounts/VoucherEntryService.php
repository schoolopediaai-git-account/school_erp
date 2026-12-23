<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\OpenItem;
use App\Models\Accounts\OpenItemSettlement;
use App\Models\Accounts\Voucher;
use App\Models\User;
use App\Support\Access\AccountsAbilities;
use App\Support\Access\PageActions;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The accountant's voucher entry, Tally's way (M10-66 to M10-70, Tally plan
 * §4.2-4.4): Contra, Payment, Receipt, Journal, Sales, Purchase, Credit
 * Note and Debit Note, with bill-wise details, Alter and cancel.
 *
 * The screen (Livewire\Accounts\VoucherEntry) holds the form and calls this;
 * an API or a console command would call the same methods. Every voucher
 * still goes through PostingService - the one door into the books - and
 * every bill-wise rupee through VendorService.
 *
 * $data, the voucher as entered, always in Dr/Cr lines (the screen turns its
 * single-entry mode into lines with singleEntryLines()):
 *
 *   type, date (Y-m-d), narration?, reference? (cheque / UTR no.),
 *   mode? (a payment_mode code), lines: [{ledger_id, side Dr|Cr, amount,
 *   narration?, academic_session_id?, refs?: [{kind agst|new|advance,
 *   open_item_id?, reference?, amount}]}]
 *
 * academic_session_id: on a Receipt, a line on the RTE fee income ledger
 * must say which session's RTE claim the government's money is for (RTE
 * claims plan §2); it is required there and dropped on every other line.
 *
 * Sales and Purchase are plain vouchers here (a party and a sales or
 * purchase ledger, Dr/Cr): no item-wise invoice. Purchase with the vendor on
 * the credit side opens the bill bill-wise, like Vendors' "Record bill".
 */
class VoucherEntryService
{
    /** What a voucher made on this screen carries as its source_type. */
    public const SOURCE_TYPE = 'voucher_entry';

    /** The type tabs, in Tally's key order: F4 F5 F6 F7 F8 F9, Ctrl+F8, Ctrl+F9. */
    public const ORDER = [
        Voucher::CONTRA, Voucher::PAYMENT, Voucher::RECEIPT, Voucher::JOURNAL,
        Voucher::SALES, Voucher::PURCHASE, Voucher::CREDIT_NOTE, Voucher::DEBIT_NOTE,
    ];

    /** The key that opens each type. */
    public const KEYS = [
        Voucher::CONTRA => 'F4', Voucher::PAYMENT => 'F5', Voucher::RECEIPT => 'F6', Voucher::JOURNAL => 'F7',
        Voucher::SALES => 'F8', Voucher::PURCHASE => 'F9', Voucher::CREDIT_NOTE => 'Ctrl+F8', Voucher::DEBIT_NOTE => 'Ctrl+F9',
    ];

    /** Types that may be entered in single-entry mode (account on top, particulars below). */
    public const SINGLE_ENTRY = [Voucher::PAYMENT, Voucher::RECEIPT, Voucher::CONTRA];

    /** Types that move no cash or bank: a cash or bank ledger is refused on them. */
    private const NO_MONEY = [Voucher::JOURNAL, Voucher::DEBIT_NOTE, Voucher::CREDIT_NOTE];

    /** The ledger whose Receipt lines carry the RTE claim session (system_key, never the name). */
    public const RTE_LEDGER = 'rte_fee_income';

    /** Vouchers this screen may alter and cancel: hand-made ones. */
    private const HAND_MADE = [null, self::SOURCE_TYPE];

    public function __construct(
        private readonly PostingService $posting,
        private readonly VendorService $vendors,
        private readonly EntryService $entries,
        private readonly LedgerBalanceService $balances,
        private readonly LookupCatalogue $lookups,
    ) {}

    /**
     * The page a type is (owner, 2026-12-12): each voucher type its own tick,
     * with its own Add, Edit and Delete - pass the action for those.
     */
    public static function abilityFor(string $type, ?string $action = null): string
    {
        return $action === null ? AccountsAbilities::voucher($type) : AccountsAbilities::voucherAction($type, $action);
    }

    /**
     * The shape of $data - the one list the screen and any other caller
     * validate against. The books' own rules (balance, ledgers, months) are
     * checked by post().
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'type' => ['required', 'in:'.implode(',', self::ORDER)],
            'date' => ['required', 'date_format:Y-m-d'],
            'narration' => ['nullable', 'string', 'max:300'],
            'reference' => ['nullable', 'string', 'max:40'],
            'mode' => ['nullable', 'string', 'max:40'],
            'lines' => ['required', 'array', 'min:2', 'max:40'],
            'lines.*.ledger_id' => ['required', 'integer'],
            'lines.*.side' => ['required', 'in:Dr,Cr'],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'lines.*.narration' => ['nullable', 'string', 'max:200'],
            'lines.*.academic_session_id' => ['nullable', 'integer'],
            'lines.*.refs' => ['nullable', 'array', 'max:50'],
            'lines.*.refs.*.kind' => ['required', 'in:agst,new,advance'],
            'lines.*.refs.*.open_item_id' => ['nullable', 'integer'],
            'lines.*.refs.*.reference' => ['nullable', 'string', 'max:60'],
            'lines.*.refs.*.amount' => ['required', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
        ];
    }

    /**
     * Single entry to Dr/Cr lines. Payment and Contra: the account on top is
     * credited (the money left it), each particular debited. Receipt: the
     * account is debited, each particular credited.
     *
     * @param  list<array<string, mixed>>  $particulars  [{ledger_id, amount, narration?, refs?}]
     * @return list<array<string, mixed>>
     */
    public static function singleEntryLines(string $type, ?int $accountId, array $particulars): array
    {
        $accountSide = $type === Voucher::RECEIPT ? 'Dr' : 'Cr';
        $otherSide = $accountSide === 'Dr' ? 'Cr' : 'Dr';
        $lines = [];
        $total = '0.00';

        foreach ($particulars as $p) {
            if (empty($p['ledger_id']) && ! is_numeric($p['amount'] ?? null)) {
                continue;
            }
            $lines[] = ['side' => $otherSide] + $p;
            if (is_numeric($p['amount'] ?? null)) {
                $total = bcadd($total, PostingService::amount(self::plain((string) $p['amount'])), 2);
            }
        }

        array_unshift($lines, ['ledger_id' => $accountId, 'side' => $accountSide, 'amount' => $total, 'narration' => null, 'refs' => []]);

        return $lines;
    }

    /**
     * Post a new voucher.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function post(array $data, User $user): Voucher
    {
        $type = (string) ($data['type'] ?? '');
        $this->assertMay($type, $user);

        [$header, $lines, $party] = $this->prepare($type, $data, $user);

        return DB::transaction(function () use ($header, $lines, $party) {
            $voucher = $this->posting->post($header, $this->plainLines($lines));
            $this->applyBillwise($voucher, $lines, $party);

            return $voucher;
        });
    }

    /**
     * Alter a voucher (M10-69): cancel it and post the corrected one with the
     * same number, and the edit log - one transaction, through
     * PostingService::alter(). Its bill-wise details are undone and done
     * again with it.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function alter(Voucher $voucher, array $data, User $user, ?string $reason = null): Voucher
    {
        $this->assertMayChange($voucher, $user, PageActions::EDIT, __('Altering a :type voucher needs its Edit permission.', ['type' => Voucher::label($voucher->type)]));
        $this->posting->assertAlterableDate($voucher);

        [$header, $lines, $party] = $this->prepare($voucher->type, ['type' => $voucher->type] + $data, $user);

        return DB::transaction(function () use ($voucher, $header, $lines, $party, $reason, $user) {
            $this->vendors->assertBillwiseReleasable($voucher);

            $altered = $this->posting->alter($voucher, $header, $this->plainLines($lines), $reason, $user->id);

            $reversal = Voucher::query()->where('reversal_of_id', $voucher->id)->firstOrFail();
            $this->vendors->releaseBillwise($voucher, $reversal);
            $this->applyBillwise($altered, $lines, $party);

            return $altered;
        });
    }

    /**
     * Cancel a voucher made by hand (Alt+X): its reversal, and its bill-wise
     * details undone.
     *
     * @throws DomainRefusal
     */
    public function cancel(Voucher $voucher, string $reason, User $user): Voucher
    {
        $this->assertMayChange($voucher, $user, PageActions::DELETE, __('Cancelling a :type voucher needs its Delete permission.', ['type' => Voucher::label($voucher->type)]));

        if (trim($reason) === '') {
            throw DomainRefusal::forField('reason', __('Say why the voucher is being cancelled.'));
        }

        return DB::transaction(function () use ($voucher, $reason, $user) {
            $this->vendors->assertBillwiseReleasable($voucher);
            $reversal = $this->posting->cancel($voucher, $reason, $user->id);
            $this->vendors->releaseBillwise($voucher, $reversal);

            return $reversal;
        });
    }

    /**
     * Why this voucher cannot be altered or cancelled on this screen, with
     * where to go instead - or null when it can.
     *
     * @return array{message: string, route: ?string}|null
     */
    public function refusal(Voucher $voucher): ?array
    {
        if (in_array($voucher->source_type, self::HAND_MADE, true) && ! $voucher->isReversal()) {
            if ($voucher->status === Voucher::CANCELLED) {
                return ['message' => __(':number is cancelled. A cancelled voucher stays as it is.', ['number' => $voucher->number]), 'route' => null];
            }
            if ($voucher->status !== Voucher::POSTED) {
                return ['message' => __(':number waits for approval. Approve or reject it in the Day book.', ['number' => $voucher->number]), 'route' => self::route('accounts.daybook')];
            }

            return null;
        }

        if ($voucher->isReversal()) {
            return ['message' => __('This is the reversal of a cancelled voucher. It cannot be changed.'), 'route' => null];
        }

        return match ($voucher->source_type) {
            'fee_receipt', 'fee_refund', 'fee_rte' => ['message' => __('This entry came from Fees; cancel the receipt there.'), 'route' => self::route('fees.collect')],
            'payroll_run', 'payroll_line', 'staff_advance', 'statutory_payment' => ['message' => __('This entry came from Payroll; change it there.'), 'route' => self::route('payroll.index')],
            'stock_entry' => ['message' => __('This entry came from the Store; cancel the stock entry there.'), 'route' => self::route('inventory.entries')],
            'vendor_bill', 'vendor_payment', 'vendor_discount' => ['message' => __('This entry came from Vendors; cancel the bill or payment there.'), 'route' => self::route('accounts.vendors')],
            OpeningBalanceService::SOURCE_TYPE => ['message' => __('These are the opening balances; change them on the Opening balances page.'), 'route' => self::route('accounts.opening-balances')],
            'donation' => ['message' => __('This entry came from Donations; cancel the receipt there.'), 'route' => self::route('accounts.donations')],
            'fixed_asset', 'depreciation' => ['message' => __('This entry came from Fixed assets; change it there.'), 'route' => self::route('accounts.assets')],
            default => ['message' => __('This entry was posted automatically by another screen; change it there.'), 'route' => null],
        };
    }

    /**
     * A posted voucher as the form holds it - for Alter and for Alt+2
     * (duplicate). Bill-wise details go on the first line of each vendor.
     *
     * @return array{type: string, date: string, narration: string, lines: list<array<string, mixed>>}
     */
    public function form(Voucher $voucher): array
    {
        $voucher->loadMissing('lines');

        $settled = OpenItemSettlement::query()->where('voucher_id', $voucher->id)->with('item')->get();
        $opened = OpenItem::query()->where('voucher_id', $voucher->id)->where('status', '!=', OpenItem::CANCELLED)->get();

        $refsByParty = [];
        foreach ($settled as $s) {
            if ($s->item === null || bccomp((string) $s->amount, '0', 2) <= 0) {
                continue;
            }
            $refsByParty[$s->item->party_ledger_id][] = ['kind' => 'agst', 'open_item_id' => $s->item->id, 'reference' => (string) $s->item->reference, 'amount' => bcadd((string) $s->amount, '0', 2)];
        }
        foreach ($opened as $item) {
            $own = $item->reference === $voucher->number ? '' : (string) $item->reference;
            $refsByParty[$item->party_ledger_id][] = ['kind' => $item->kind === OpenItem::ADVANCE ? 'advance' : 'new', 'open_item_id' => null, 'reference' => $own, 'amount' => bcadd((string) $item->amount, '0', 2)];
        }

        $lines = [];
        foreach ($voucher->lines as $line) {
            $debit = bccomp((string) $line->debit_amount, '0', 2) > 0;
            $lines[] = [
                'ledger_id' => $line->ledger_id,
                'side' => $debit ? 'Dr' : 'Cr',
                'amount' => bcadd((string) ($debit ? $line->debit_amount : $line->credit_amount), '0', 2),
                'narration' => (string) $line->narration,
                'academic_session_id' => $line->academic_session_id !== null ? (int) $line->academic_session_id : null,
                'refs' => $refsByParty[$line->ledger_id] ?? [],
            ];
            unset($refsByParty[$line->ledger_id]);
        }

        return [
            'type' => $voucher->type,
            'date' => $voucher->voucher_date->toDateString(),
            'narration' => (string) $voucher->narration,
            'lines' => $lines,
        ];
    }

    /** The school's RTE fee income ledger, by system key; null when it is missing or switched off. */
    public function rteLedgerId(): ?int
    {
        $id = Ledger::query()->active()->where('system_key', self::RTE_LEDGER)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Whether a line on this ledger, in this type of voucher, must say which
     * session's RTE claim it pays: a Receipt line on RTE fee income.
     */
    public function needsSession(string $type, ?int $ledgerId): bool
    {
        return $type === Voucher::RECEIPT && $ledgerId !== null && $ledgerId > 0 && $ledgerId === $this->rteLedgerId();
    }

    /**
     * The school's academic sessions for "RTE claim for session", newest first.
     *
     * @return array<int, string> id => name
     */
    public function sessionOptions(): array
    {
        return AcademicSession::query()
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->pluck('name', 'id')
            ->mapWithKeys(fn ($name, $id) => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * Each ledger's current balance as Tally shows it: "45,000.00 Dr".
     *
     * @param  list<int>|null  $ledgerIds
     * @return array<int, string>
     */
    public function currentBalances(?array $ledgerIds = null): array
    {
        return array_map(fn (string $b) => self::drCr($b), $this->balances->balances($ledgerIds));
    }

    /** A debit-positive balance as "45,000.00 Dr" / "1,20,000.00 Cr" (LedgerBalanceService::drCr). */
    public static function drCr(string $balance): string
    {
        return LedgerBalanceService::drCr($balance);
    }

    /** "120000.50" -> "1,20,000.50", without a float (LedgerBalanceService::grouped). */
    public static function grouped(string $amount): string
    {
        return LedgerBalanceService::grouped($amount);
    }

    // ------------------------------------------------------------ internal

    /**
     * Check $data and build the voucher header and the lines.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array<int, true>}
     */
    private function prepare(string $type, array $data, User $user): array
    {
        if (empty($data['date'])) {
            throw DomainRefusal::forField('date', __('A voucher needs a date.'));
        }

        $lines = [];
        $debit = '0.00';
        foreach (array_values((array) ($data['lines'] ?? [])) as $i => $line) {
            $amount = PostingService::amount(self::plain((string) ($line['amount'] ?? '')));
            $side = ($line['side'] ?? '') === 'Cr' ? 'Cr' : 'Dr';
            $lines[] = [
                'ledger_id' => (int) ($line['ledger_id'] ?? 0),
                'side' => $side,
                'amount' => $amount,
                'narration' => trim((string) ($line['narration'] ?? '')),
                'academic_session_id' => is_numeric($line['academic_session_id'] ?? null) && (int) $line['academic_session_id'] > 0 ? (int) $line['academic_session_id'] : null,
                'refs' => array_values((array) ($line['refs'] ?? [])),
                'index' => $i,
            ];
            if ($side === 'Dr') {
                $debit = bcadd($debit, $amount, 2);
            }
        }

        $ids = array_values(array_unique(array_column($lines, 'ledger_id')));
        $ledgers = Ledger::query()->active()->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($lines as $line) {
            if (! $ledgers->has($line['ledger_id'])) {
                throw DomainRefusal::forField("lines.{$line['index']}.ledger_id", __('Line :n: choose a ledger from the list.', ['n' => $line['index'] + 1]));
            }
        }

        $this->assertShape($type, $lines, $ledgers->all());
        $lines = $this->withSessions($type, $lines, $ledgers->all());

        // Bill-wise is kept for vendors; the first vendor is the voucher's party.
        $party = [];
        foreach ($ids as $id) {
            if ($ledgers->get($id)?->kind === Ledger::PARTY && $this->vendors->isVendor($id)) {
                $party[$id] = true;
            }
        }
        $partyId = array_key_first($party) ?? ($ledgers->first(fn (Ledger $l) => $l->kind === Ledger::PARTY)?->id);

        $status = $this->entries->statusFor($type, $debit, $user);
        if ($status === Voucher::PENDING && $party !== []) {
            throw DomainRefusal::forField('lines', __('This payment needs approval, and a vendor payment cannot wait half-done. Ask someone who approves vouchers to post it.'));
        }

        $header = [
            'type' => $type,
            'voucher_date' => (string) $data['date'],
            'party_ledger_id' => $partyId,
            'narration' => $this->narration($data),
            'status' => $status,
            'source_type' => self::SOURCE_TYPE,
            'created_by' => $user->id,
        ];

        return [$header, $lines, $party];
    }

    /**
     * What each type may hold, in Tally's sense.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<int, Ledger>  $ledgers
     */
    private function assertShape(string $type, array $lines, array $ledgers): void
    {
        $money = fn (array $line) => $ledgers[$line['ledger_id']]->isMoney();

        if ($type === Voucher::CONTRA) {
            foreach ($lines as $line) {
                if (! $money($line)) {
                    throw DomainRefusal::forField("lines.{$line['index']}.ledger_id", __('Contra moves money between cash and bank only. Use Payment or Receipt for :name.', ['name' => $ledgers[$line['ledger_id']]->name]));
                }
            }
        }

        if (in_array($type, self::NO_MONEY, true)) {
            foreach ($lines as $line) {
                if ($money($line)) {
                    throw DomainRefusal::forField("lines.{$line['index']}.ledger_id", __(':type moves no cash or bank. Use Payment, Receipt or Contra for :name.', ['type' => Voucher::label($type), 'name' => $ledgers[$line['ledger_id']]->name]));
                }
            }
        }

        if ($type === Voucher::PAYMENT && ! collect($lines)->contains(fn ($l) => $l['side'] === 'Cr' && $money($l))) {
            throw DomainRefusal::forField('lines', __('A Payment is credited to a cash or bank account. Choose where the money was paid from.'));
        }

        if ($type === Voucher::RECEIPT && ! collect($lines)->contains(fn ($l) => $l['side'] === 'Dr' && $money($l))) {
            throw DomainRefusal::forField('lines', __('A Receipt is debited to a cash or bank account. Choose where the money came in.'));
        }
    }

    /**
     * A Receipt line on RTE fee income must name one of the school's
     * sessions; every other line carries none.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<int, Ledger>  $ledgers
     * @return list<array<string, mixed>>
     */
    private function withSessions(string $type, array $lines, array $ledgers): array
    {
        $sessions = null;

        foreach ($lines as $k => $line) {
            $ledger = $ledgers[$line['ledger_id']];

            if ($type !== Voucher::RECEIPT || $ledger->system_key !== self::RTE_LEDGER) {
                $lines[$k]['academic_session_id'] = null;

                continue;
            }

            $field = "lines.{$line['index']}.academic_session_id";
            if ($line['academic_session_id'] === null) {
                throw DomainRefusal::forField($field, __("Choose which session's RTE claim this money is for."));
            }

            $sessions ??= $this->sessionOptions();
            if (! isset($sessions[$line['academic_session_id']])) {
                throw DomainRefusal::forField($field, __('Choose a session from the list.'));
            }
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<int, true>  $party
     */
    private function applyBillwise(Voucher $voucher, array $lines, array $party): void
    {
        if ($voucher->status !== Voucher::POSTED) {
            return;
        }

        foreach ($lines as $line) {
            if (isset($party[$line['ledger_id']])) {
                $this->vendors->applyBillwise($voucher, $line['ledger_id'], $line['side'], $line['amount'], $line['refs']);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function plainLines(array $lines): array
    {
        return array_map(fn (array $l) => [
            'ledger_id' => $l['ledger_id'],
            $l['side'] === 'Dr' ? 'debit' : 'credit' => $l['amount'],
            'narration' => $l['narration'] !== '' ? $l['narration'] : null,
            'academic_session_id' => $l['academic_session_id'],
        ], $lines);
    }

    /** @param array<string, mixed> $data */
    private function narration(array $data): ?string
    {
        $mode = trim((string) ($data['mode'] ?? ''));
        $modeLabel = $mode !== '' ? ($this->lookups->labelFor('payment_mode', $mode) ?? $mode) : '';
        $reference = trim((string) ($data['reference'] ?? ''));

        $parts = array_filter([
            trim((string) ($data['narration'] ?? '')),
            trim($modeLabel.($reference !== '' ? ' '.__('No.').' '.$reference : '')),
        ], fn ($p) => $p !== '');

        return $parts === [] ? null : Str::limit(implode(' · ', $parts), 497);
    }

    private function assertMay(string $type, User $user): void
    {
        if (! in_array($type, self::ORDER, true)) {
            throw DomainRefusal::forField('type', __('Unknown voucher type “:type”.', ['type' => $type]));
        }

        if (! $user->can(self::abilityFor($type, PageActions::ADD))) {
            throw new DomainRefusal(__('You may not post a :type voucher.', ['type' => Voucher::label($type)]));
        }
    }

    private function assertMayChange(Voucher $voucher, User $user, string $action, string $message): void
    {
        if (! in_array($voucher->type, self::ORDER, true) || ! $user->can(self::abilityFor($voucher->type, $action))) {
            throw new DomainRefusal($message);
        }

        if (($why = $this->refusal($voucher)) !== null) {
            throw new DomainRefusal($why['message']);
        }
    }

    /** "1,20,000.50" typed with commas -> "120000.50". */
    private static function plain(string $amount): string
    {
        return str_replace([',', '₹', ' '], '', trim($amount));
    }

    private static function route(string $name): ?string
    {
        return Route::has($name) ? route($name) : null;
    }
}
