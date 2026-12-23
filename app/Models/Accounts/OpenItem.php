<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A vendor's bill or an advance paid to a vendor, open until settled
 * (M10-40, plan §5.9). Not tied to a financial year: it carries across the
 * year end by itself, and is aged from its own date.
 *
 * What is paid is the sum of its settlements; only `status` ever changes on
 * the row (open -> settled, open -> cancelled, settled -> open when a payment
 * is cancelled).
 *
 * @property int $id
 * @property int $party_ledger_id
 * @property int $voucher_id
 * @property string $kind
 * @property Carbon $item_date
 * @property ?string $reference
 * @property string $amount
 * @property string $status
 */
class OpenItem extends Model
{
    use BelongsToCompany, BelongsToSchool;

    public const BILL = 'bill';

    public const ADVANCE = 'advance';

    public const OPEN = 'open';

    public const SETTLED = 'settled';

    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['item_date' => 'date', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'party_ledger_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return HasMany<OpenItemSettlement, $this> */
    public function settlements(): HasMany
    {
        return $this->hasMany(OpenItemSettlement::class);
    }

    /** @param Builder<OpenItem> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }
}
