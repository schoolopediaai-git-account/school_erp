<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A cheque received or issued, in the cheque register (M10-22).
 *
 * The money is in `voucher`; the row only tracks where the paper is. A fee
 * cheque also names its fee receipt by id (a plain id: accounts never reads
 * fee tables, ADR-008 - the bounce goes through FeeCollectionService).
 *
 * The bank is a row of the school's Banks list: `bank_code` reads and writes
 * `bank_id` (HasLookups, ADR-017), and the name shown is always the list's,
 * so renaming a bank on Settings -> Lists renames it on every cheque.
 *
 * @property int $id
 * @property string $direction
 * @property ?string $instrument_no
 * @property ?int $bank_id
 * @property Carbon $instrument_date
 * @property string $amount
 * @property ?string $party
 * @property string $status
 * @property ?int $voucher_id
 * @property ?int $fee_receipt_id
 * @property ?Carbon $deposited_on
 * @property ?Carbon $cleared_on
 * @property ?Carbon $bounced_on
 * @property ?string $bounce_reason
 */
class Cheque extends Model
{
    use BelongsToCompany, BelongsToSchool, HasLookups;

    public const RECEIVED = 'received';

    public const ISSUED = 'issued';

    public const DIRECTIONS = [self::RECEIVED, self::ISSUED];

    public const IN_HAND = 'in_hand';

    public const DEPOSITED = 'deposited';

    public const CLEARED = 'cleared';

    public const BOUNCED = 'bounced';

    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::IN_HAND, self::DEPOSITED, self::CLEARED, self::BOUNCED, self::CANCELLED];

    /** Still on its way: the bank has not said yes or no. */
    public const OPEN = [self::IN_HAND, self::DEPOSITED];

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['bank_code' => ['bank', 'bank_id']];
    }

    /** The bank's name from the Banks list - never stored text. */
    public function bankName(): ?string
    {
        return $this->lookupLabel('bank_code');
    }

    protected function casts(): array
    {
        return [
            'instrument_date' => 'date',
            'deposited_on' => 'date',
            'cleared_on' => 'date',
            'bounced_on' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function isFeeCheque(): bool
    {
        return $this->fee_receipt_id !== null;
    }

    /** @param Builder<Cheque> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', self::OPEN);
    }
}
