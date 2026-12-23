<?php

namespace App\Models\Payroll;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Accounts\Ledger;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * PF, ESI, PT or TDS deposited with the government for one salary month
 * (M16-12, payroll design §7, §17 Phase 2B).
 *
 * Append-only (ADR-009). After it is written the only changes allowed are
 * linking its voucher once, and moving posted -> reversed with the reversal's
 * who, when, why and voucher. It is never deleted. Written only through
 * StatutoryService.
 *
 * @property int $id
 * @property int $school_id
 * @property string $kind
 * @property int $year
 * @property int $month
 * @property string $amount
 * @property Carbon $paid_on
 * @property int $through_ledger_id
 * @property string|null $challan_no
 * @property string|null $note
 * @property bool $exceeds_due
 * @property int|null $voucher_id
 * @property string $status
 * @property int|null $reversal_voucher_id
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property string|null $reversal_reason
 * @property int|null $created_by
 */
class StatutoryPayment extends Model
{
    use BelongsToSchool;

    public const PF = 'PF';

    public const ESI = 'ESI';

    public const PT = 'PT';

    public const TDS = 'TDS';

    /** In the order the screen shows them. Each is a SalaryComponent system code too. */
    public const KINDS = [self::PF, self::ESI, self::PT, self::TDS];

    /** The accounts ledger (system key) each kind is held in until it is deposited - the ledgers PayrollPoster credits. */
    public const PAYABLE_LEDGER = [
        self::PF => 'pf_payable',
        self::ESI => 'esi_payable',
        self::PT => 'pt_payable',
        self::TDS => 'tds_payable',
    ];

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    /** What may change on a posted row when it is reversed. */
    private const REVERSAL_COLUMNS = ['status', 'reversal_voucher_id', 'reversed_by', 'reversed_at', 'reversal_reason', 'updated_at'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'amount' => 'decimal:2',
            'paid_on' => 'date',
            'exceeds_due' => 'boolean',
            'reversed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (StatutoryPayment $p) {
            $dirty = array_diff(array_keys($p->getDirty()), ['updated_at']);

            // Linking the voucher, once, right after the row is written.
            if ($dirty === ['voucher_id'] && $p->getOriginal('voucher_id') === null) {
                return;
            }

            $reversing = $p->getOriginal('status') === self::STATUS_POSTED
                && $p->status === self::STATUS_REVERSED
                && array_diff($dirty, self::REVERSAL_COLUMNS) === [];

            if (! $reversing) {
                throw new LedgerIsAppendOnly("A statutory payment cannot be changed (#{$p->id}). Reverse it and record it again.");
            }
        });

        static::deleting(function (StatutoryPayment $p) {
            throw new LedgerIsAppendOnly("A statutory payment cannot be deleted (#{$p->id}). Reverse it instead.");
        });
    }

    /** @param Builder<StatutoryPayment> $query */
    public function scopePosted(Builder $query): void
    {
        $query->where('status', self::STATUS_POSTED);
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    /** "October 2026" - the salary month it is for. */
    public function monthLabel(): string
    {
        return Carbon::create($this->year, $this->month, 1)->translatedFormat('F Y');
    }

    /**
     * The (first) cash or bank ledger it was paid from - in whichever accounts
     * company the deposit was made (multi-company plan §5.5).
     *
     * @return BelongsTo<Ledger, $this>
     */
    public function throughLedger(): BelongsTo
    {
        // scope-exempt: the deposit's ledger may be in any company of the school; the school scope still applies.
        return $this->belongsTo(Ledger::class, 'through_ledger_id')->withoutGlobalScope('company');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }
}
