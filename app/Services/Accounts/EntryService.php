<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The office's entry forms, turned into vouchers (M10-05, M10-24).
 *
 * Income, expense, transfer and journal are four shapes of one thing: the
 * form speaks the clerk's language ("paid ₹840 for diesel from cash") and this
 * class turns it into Dr/Cr lines for PostingService - the one door into the
 * books. The screens call this and nothing else; so would an API or a console
 * command.
 *
 * It is also where the limits live (M10-24). PostingService does not check
 * who is posting; this does:
 *
 *   - a cashier (entry, but neither approve nor journal) may not pay out more
 *     than the cashier limit at all - refused, with the limit named;
 *   - anyone without accounts.approve paying out more than the approval limit
 *     posts the voucher as *pending*: it has its number, but counts in no
 *     balance until somebody with accounts.approve passes it;
 *   - accounts.approve posts directly, whatever the amount.
 *
 * Only payments (PV) are limited. Money coming in, and money moving between
 * the school's own cash and bank, are not spending.
 */
class EntryService
{
    public const INCOME = 'income';

    public const EXPENSE = 'expense';

    public const TRANSFER = 'transfer';

    public const JOURNAL = 'journal';

    public const KINDS = [self::INCOME, self::EXPENSE, self::TRANSFER, self::JOURNAL];

    public function __construct(private readonly PostingService $posting) {}

    /** The ability a kind of entry needs. */
    public static function abilityFor(string $kind): string
    {
        return $kind === self::JOURNAL ? 'accounts.journal' : 'accounts.entry';
    }

    /**
     * Validation rules for one kind of entry - the one list both the screen
     * and any other caller validates against.
     *
     * @return array<string, mixed>
     */
    public static function rules(string $kind): array
    {
        $common = [
            'date' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:60'],
            'narration' => ['nullable', 'string', 'max:300'],
        ];

        return $common + match ($kind) {
            self::INCOME => [
                'ledgerId' => ['required', 'integer'],
                'throughId' => ['required', 'integer'],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
                'party' => ['nullable', 'string', 'max:120'],
            ],
            self::EXPENSE => [
                'ledgerId' => ['required', 'integer'],
                'throughId' => ['required', 'integer'],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
                'party' => ['nullable', 'string', 'max:120'],
            ],
            self::TRANSFER => [
                'fromId' => ['required', 'integer'],
                'toId' => ['required', 'integer', 'different:fromId'],
                'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            ],
            self::JOURNAL => [
                'lines' => ['required', 'array', 'min:2', 'max:30'],
                'lines.*.ledger_id' => ['required', 'integer'],
                'lines.*.side' => ['required', 'in:Dr,Cr'],
                'lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            ],
            default => throw DomainRefusal::forField('kind', __('Unknown kind of entry.')),
        };
    }

    /**
     * Post one entry. $data holds the validated fields of rules($kind).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainRefusal
     */
    public function record(string $kind, array $data, User $user): Voucher
    {
        if (! $user->can(self::abilityFor($kind))) {
            throw new DomainRefusal(__('You may not post this kind of entry.'));
        }

        return match ($kind) {
            self::INCOME => $this->income($data, $user),
            self::EXPENSE => $this->expense($data, $user),
            self::TRANSFER => $this->transfer($data, $user),
            self::JOURNAL => $this->journal($data, $user),
            default => throw DomainRefusal::forField('kind', __('Unknown kind of entry.')),
        };
    }

    /**
     * Posted, pending, or refused - for a payment of this amount by this user.
     *
     * @throws DomainRefusal
     */
    public function statusFor(string $type, string $amount, User $user): string
    {
        if ($type !== Voucher::PAYMENT || $user->can('accounts.approve')) {
            return Voucher::POSTED;
        }

        $settings = AccountSetting::current();
        $cashierLimit = PostingService::amount($settings->cashier_limit_amount ?? '0');
        $approvalLimit = PostingService::amount($settings->approval_limit_amount ?? '0');

        if (! $user->can('accounts.journal') && bccomp($amount, $cashierLimit, 2) > 0) {
            throw DomainRefusal::forField('amount', __('A cashier may pay up to :limit. Ask the accountant to post this one.', [
                'limit' => '₹'.number_format((float) $cashierLimit, 2),
            ]));
        }

        return bccomp($amount, $approvalLimit, 2) > 0 ? Voucher::PENDING : Voucher::POSTED;
    }

    /** @param array<string, mixed> $data */
    private function income(array $data, User $user): Voucher
    {
        $income = $this->pick((int) $data['ledgerId'], 'ledgerId', fn ($q) => $q->ofNature('income'), __('Choose an income head from the list.'));

        if ($income->system_key === VoucherEntryService::RTE_LEDGER) {
            throw DomainRefusal::forField('ledgerId', __('Enter money from the government for RTE in Vouchers → Receipt, so you can choose which session it is for.'));
        }
        $through = $this->money((int) $data['throughId'], 'throughId');
        $amount = PostingService::amount($data['amount']);

        return $this->posting->income($income->id, $amount, $through->id, $data['date'], $this->narration([
            $this->filled($data['party'] ?? null, __('Received from')),
            $this->filled($data['reference'] ?? null, __('Ref.')),
            $data['narration'] ?? null,
        ]), ['created_by' => $user->id]);
    }

    /** @param array<string, mixed> $data */
    private function expense(array $data, User $user): Voucher
    {
        $expense = $this->pick((int) $data['ledgerId'], 'ledgerId', fn ($q) => $q->ofNature('expense'), __('Choose an expense type from the list.'));
        $through = $this->money((int) $data['throughId'], 'throughId');
        $amount = PostingService::amount($data['amount']);

        return $this->posting->expense($expense->id, $amount, $through->id, $data['date'], $this->narration([
            $this->filled($data['party'] ?? null, __('Paid to')),
            $this->filled($data['reference'] ?? null, __('Bill no.')),
            $data['narration'] ?? null,
        ]), [
            'status' => $this->statusFor(Voucher::PAYMENT, $amount, $user),
            'created_by' => $user->id,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function transfer(array $data, User $user): Voucher
    {
        $from = $this->money((int) $data['fromId'], 'fromId');
        $to = $this->money((int) $data['toId'], 'toId');

        if ($from->id === $to->id) {
            throw DomainRefusal::forField('toId', __('Money cannot move from an account into the same account.'));
        }

        return $this->posting->transfer($from->id, $to->id, PostingService::amount($data['amount']), $data['date'], $this->narration([
            $this->filled($data['reference'] ?? null, __('Ref.')),
            $data['narration'] ?? null,
        ]), ['created_by' => $user->id]);
    }

    /** @param array<string, mixed> $data */
    private function journal(array $data, User $user): Voucher
    {
        $lines = [];
        $debit = '0.00';
        $credit = '0.00';

        foreach (array_values($data['lines']) as $i => $line) {
            $this->pick((int) $line['ledger_id'], "lines.{$i}.ledger_id", fn ($q) => $q, __('Choose a ledger from the list.'));
            $amount = PostingService::amount($line['amount']);

            if ($line['side'] === 'Dr') {
                $debit = bcadd($debit, $amount, 2);
                $lines[] = ['ledger_id' => (int) $line['ledger_id'], 'debit' => $amount];
            } else {
                $credit = bcadd($credit, $amount, 2);
                $lines[] = ['ledger_id' => (int) $line['ledger_id'], 'credit' => $amount];
            }
        }

        if (bccomp($debit, $credit, 2) !== 0) {
            throw DomainRefusal::forField('lines', __('Debits (:dr) and credits (:cr) must be equal.', [
                'dr' => number_format((float) $debit, 2), 'cr' => number_format((float) $credit, 2),
            ]));
        }

        return $this->posting->post([
            'type' => Voucher::JOURNAL,
            'voucher_date' => $data['date'],
            'narration' => $this->narration([$this->filled($data['reference'] ?? null, __('Ref.')), $data['narration'] ?? null]),
            'created_by' => $user->id,
        ], $lines);
    }

    /**
     * A live, active ledger of this school that passes $where; refused on
     * $field otherwise. The id comes from the browser, so it is checked
     * against the same list the dropdown was built from.
     *
     * @param  callable(Builder<Ledger>): mixed  $where
     */
    private function pick(int $id, string $field, callable $where, string $message): Ledger
    {
        $query = Ledger::query()->active()->whereKey($id);
        $where($query);

        return $query->first() ?? throw DomainRefusal::forField($field, $message);
    }

    /** A cash or bank ledger. */
    private function money(int $id, string $field): Ledger
    {
        return $this->pick($id, $field, fn ($q) => $q->ofKind(Ledger::CASH, Ledger::BANK), __('Choose a cash or bank account from the list.'));
    }

    private function filled(?string $value, string $label): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $label.' '.$value;
    }

    /** @param list<string|null> $parts */
    private function narration(array $parts): ?string
    {
        $text = implode(' · ', array_filter(array_map(fn ($p) => trim((string) $p), $parts), fn ($p) => $p !== ''));

        return $text === '' ? null : Str::limit($text, 497);
    }
}
