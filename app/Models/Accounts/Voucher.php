<?php

namespace App\Models\Accounts;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One balanced entry with a number (M10-03, ADR-009).
 *
 * Written only through Services\Accounts\PostingService. Once saved, only its
 * status columns may change (approved, rejected, cancelled) - the model
 * refuses any other change and every delete. Its lines never change at all.
 *
 * @property int $id
 * @property int $school_id
 * @property int $financial_year_id
 * @property string $type
 * @property string $number
 * @property Carbon $voucher_date
 * @property ?int $party_ledger_id
 * @property ?string $narration
 * @property string $total_amount
 * @property string $status
 * @property ?string $source_key
 * @property ?int $reversal_of_id
 * @property int $revision
 * @property ?int $altered_from_id
 * @property ?string $source_type
 * @property ?int $created_by
 */
class Voucher extends Model
{
    use BelongsToCompany, BelongsToSchool;

    /** Receipt: money in - fees, other income. */
    public const RECEIPT = 'RV';

    /** Payment: money out - expenses, salary, vendor payments. */
    public const PAYMENT = 'PV';

    /** Contra: cash to bank, bank to bank. */
    public const CONTRA = 'CV';

    /** Journal: no cash or bank - opening balances, corrections, depreciation. */
    public const JOURNAL = 'JV';

    /** Purchase: a vendor's bill. */
    public const PURCHASE = 'PU';

    /** Sales: the uniform and book counter. */
    public const SALES = 'SV';

    /** Debit Note: goods returned to a vendor, a rate cut - Dr the vendor (M10-70). */
    public const DEBIT_NOTE = 'DN';

    /** Credit Note: the other way - Cr the party (M10-70). */
    public const CREDIT_NOTE = 'CN';

    public const TYPES = [self::RECEIPT, self::PAYMENT, self::CONTRA, self::JOURNAL, self::PURCHASE, self::SALES, self::DEBIT_NOTE, self::CREDIT_NOTE];

    /** Tally's names for the types - the accountant's words (Tally plan §2). */
    public const LABELS = [
        self::CONTRA => 'Contra',
        self::PAYMENT => 'Payment',
        self::RECEIPT => 'Receipt',
        self::JOURNAL => 'Journal',
        self::SALES => 'Sales',
        self::PURCHASE => 'Purchase',
        self::CREDIT_NOTE => 'Credit Note',
        self::DEBIT_NOTE => 'Debit Note',
    ];

    public const POSTED = 'posted';

    /** Waiting for approval; counts in no balance until approved. */
    public const PENDING = 'pending';

    /** A pending voucher that was refused; never counted. */
    public const REJECTED = 'rejected';

    /** Undone by a reversal voucher; both count, and net to zero. */
    public const CANCELLED = 'cancelled';

    /** Statuses whose lines count in a balance. */
    public const COUNTED = [self::POSTED, self::CANCELLED];

    /** Entries of a deleted fee receipt are in no book (FeeVoucherRemovalService). */
    public const NOT_REMOVED = 'not_removed';

    /** The only columns that may change once a voucher is saved. */
    private const MUTABLE = [
        'status', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        'approved_by', 'approved_at', 'updated_at',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date',
            'total_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(Voucher::NOT_REMOVED, fn (Builder $query) => $query->whereNull($query->getModel()->qualifyColumn('removed_at')));

        static::updating(function (Voucher $voucher) {
            $changed = array_diff(array_keys($voucher->getDirty()), self::MUTABLE);

            if ($changed !== []) {
                throw new LedgerIsAppendOnly(
                    "Voucher {$voucher->number} cannot be changed (".implode(', ', $changed).'). Cancel it and post a new one.',
                );
            }
        });

        static::deleting(function (Voucher $voucher) {
            throw new LedgerIsAppendOnly("Voucher {$voucher->number} cannot be deleted. Cancel it instead.");
        });
    }

    /**
     * One search box for every Accounts list (owner, 2026-11-21): the voucher
     * number, the narration (the voucher's or a line's), the party, and the
     * name of any ledger on its lines - a person, a vendor, a bank - plus the
     * amount when a number is typed ("2500" or "2,500.00"). Names come from
     * the ledgers table through the foreign keys, never stored text.
     *
     * @param  Builder<Voucher>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.addcslashes($term, '%_\\').'%';
        $amount = preg_match('/^\d[\d,]*(\.\d{1,2})?$/', $term) ? str_replace(',', '', $term) : null;

        $query->where(function (Builder $q) use ($like, $amount) {
            $q->where($q->qualifyColumn('number'), 'like', $like)
                ->orWhere($q->qualifyColumn('narration'), 'like', $like)
                ->orWhereHas('party', fn (Builder $p) => $p->where('name', 'like', $like))
                ->orWhereHas('lines', fn (Builder $l) => $l->where('narration', 'like', $like)
                    ->orWhereHas('ledger', fn (Builder $g) => $g->where('name', 'like', $like)));

            if ($amount !== null) {
                $q->orWhere($q->qualifyColumn('total_amount'), $amount);
            }
        });
    }

    /** @return HasMany<VoucherLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VoucherLine::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'party_ledger_id');
    }

    /** @return BelongsTo<Voucher, $this> the voucher this one reverses */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'reversal_of_id');
    }

    /** @return HasOne<Voucher, $this> the reversal that cancelled this one */
    public function reversal(): HasOne
    {
        return $this->hasOne(Voucher::class, 'reversal_of_id')->withoutGlobalScope(self::NOT_REMOVED);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<Voucher, $this> the voucher this one replaced through Alter (M10-69) */
    public function alteredFrom(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'altered_from_id');
    }

    /** The type's Tally name, translated: "Payment", "Debit Note". */
    public static function label(string $type): string
    {
        return __(self::LABELS[$type] ?? $type);
    }

    public function isReversal(): bool
    {
        return $this->reversal_of_id !== null;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    /** @param Builder<Voucher> $query */
    public function scopeCounted(Builder $query): void
    {
        $query->whereIn('status', self::COUNTED);
    }
}
