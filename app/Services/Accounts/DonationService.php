<?php

namespace App\Services\Accounts;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\Donation;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\User;
use App\Services\DocumentNumberService;
use App\Support\Accounts\ListSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Donations received (M10-27).
 *
 * A donation is a receipt voucher - Dr the cash or bank it came into, Cr the
 * ledger it belongs to: "Donations" for a general gift, or a fund such as
 * the building fund when the donor earmarks it - plus a row with the donor's
 * details and the donation receipt's own number, DON/2026-27/0001, one
 * series per financial year (ADR-010, taken in the same transaction).
 *
 * Undo is cancelling the voucher: the receipt then prints "Cancelled" and
 * keeps its number.
 */
class DonationService
{
    public const SERIES = 'ACC-DON';

    /** Fund ledgers a donation may not go to: they are the books' own balancing figures. */
    private const NOT_FOR_DONATIONS = ['surplus', 'opening_difference'];

    public function __construct(
        private readonly PostingService $posting,
        private readonly FinancialYearService $years,
        private readonly DocumentNumberService $numbers,
    ) {}

    /**
     * Where a donation may be credited: income ledgers and fund ledgers
     * (building fund, capital fund...), "Donations" first.
     *
     * @return Collection<int, Ledger>
     */
    public function creditLedgers(): Collection
    {
        app(ChartOfAccountsService::class)->ensureInstalled();

        return Ledger::query()->active()->ofNature(AccountGroup::INCOME, AccountGroup::FUND)
            ->where(fn ($q) => $q->whereNull('system_key')->orWhereNotIn('system_key', self::NOT_FOR_DONATIONS))
            ->where(fn ($q) => $q->whereNull('system_key')->orWhere('system_key', 'not like', 'fee_head:%'))
            ->orderByRaw("system_key = 'donation' DESC")
            ->orderByRaw("system_key = 'building_fund' DESC")
            ->orderBy('name')
            ->get();
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'donor_name' => ['required', 'string', 'max:150'],
            'donor_pan' => ['nullable', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'donor_address' => ['nullable', 'string', 'max:300'],
            'purpose' => ['nullable', 'string', 'max:200'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'ledger_id' => ['required', 'integer'],
            'through_id' => ['required', 'integer'],
            'reference' => ['nullable', 'string', 'max:60'],
            'is_80g' => ['boolean'],
            'registration_80g' => ['nullable', 'required_if:is_80g,true', 'string', 'max:60'],
        ];
    }

    /**
     * Record a donation: the receipt voucher and the donor row, one
     * transaction, one receipt number.
     *
     * @param  array<string, mixed>  $data  validated against rules()
     *
     * @throws DomainRefusal
     */
    public function record(array $data, User $user): Donation
    {
        if (! $user->can('accounts.donations:add')) {
            throw new DomainRefusal(__('Recording a donation needs the “Enter income and expenses” permission.'));
        }

        $credit = $this->creditLedgers()->firstWhere('id', (int) $data['ledger_id'])
            ?? throw DomainRefusal::forField('ledger_id', __('Choose where the donation goes from the list.'));
        $through = Ledger::query()->active()->ofKind(Ledger::CASH, Ledger::BANK)->whereKey((int) $data['through_id'])->first()
            ?? throw DomainRefusal::forField('through_id', __('Choose a cash or bank account from the list.'));

        $is80g = (bool) ($data['is_80g'] ?? false);
        $pan = $this->blank($data['donor_pan'] ?? null);
        if ($is80g && $pan === null) {
            throw DomainRefusal::forField('donor_pan', __('An 80G receipt needs the donor’s PAN.'));
        }

        $amount = PostingService::amount($data['amount']);
        $name = trim((string) $data['donor_name']);

        return DB::transaction(function () use ($data, $user, $credit, $through, $is80g, $pan, $amount, $name) {
            $year = $this->years->assertOpen($data['date']);
            $n = $this->numbers->next(self::SERIES, $year->id);
            $receiptNo = self::formatNumber($year->name, $n);

            $voucher = $this->posting->income($credit->id, $amount, $through->id, $data['date'], Str::limit(implode(' · ', array_filter([
                __('Donation :no from :name', ['no' => $receiptNo, 'name' => $name]),
                $this->blank($data['purpose'] ?? null),
                ($ref = $this->blank($data['reference'] ?? null)) !== null ? __('Ref.').' '.$ref : null,
            ])), 497), [
                'created_by' => $user->id,
                'source_key' => 'donation:'.$receiptNo,
                'source_type' => 'donation',
            ]);

            return Donation::query()->create([
                'voucher_id' => $voucher->id,
                'receipt_no' => $receiptNo,
                'donor_name' => $name,
                'donor_pan' => $pan !== null ? strtoupper($pan) : null,
                'donor_address' => $this->blank($data['donor_address'] ?? null),
                'purpose' => $this->blank($data['purpose'] ?? null),
                'is_80g' => $is80g,
                'registration_80g' => $is80g ? $this->blank($data['registration_80g'] ?? null) : null,
                'created_by' => $user->id,
            ]);
        });
    }

    /**
     * Cancel a donation: its voucher is reversed (PostingService::cancel);
     * the receipt keeps its number and prints "Cancelled".
     *
     * @throws DomainRefusal
     */
    public function cancel(Donation $donation, string $reason, User $user): Voucher
    {
        if (! $user->can('accounts.approve')) {
            throw new DomainRefusal(__('Cancelling a donation needs the “Approve entries” permission.'));
        }

        $voucher = $donation->voucher ?? throw new DomainRefusal(__('This donation has no voucher.'));

        return $this->posting->cancel($voucher, $reason, $user->id);
    }

    /**
     * The donations list, newest first. The search box matches the donor's
     * name or PAN, the purpose, the receipt number, and the voucher: its
     * number, narration (which carries the cheque / UTR number), ledgers
     * and amount (Voucher::scopeSearch).
     *
     * @return Builder<Donation>
     */
    public function listQuery(?string $search = null): Builder
    {
        $term = ListSearch::clean($search);

        return Donation::query()->with('voucher:id,number,voucher_date,total_amount,status')
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = ListSearch::like($term);

                $q->where(fn (Builder $w) => $w->where('donor_name', 'like', $like)
                    ->orWhere('receipt_no', 'like', $like)
                    ->orWhere('donor_pan', 'like', $like)
                    ->orWhere('purpose', 'like', $like)
                    ->orWhereHas('voucher', fn (Builder $v) => $v->search($term)));
            })
            ->orderByDesc('id');
    }

    /** 'DON/2026-27/0001' */
    public static function formatNumber(string $yearName, int $n): string
    {
        return sprintf('DON/%s/%04d', $yearName, $n);
    }

    private function blank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
