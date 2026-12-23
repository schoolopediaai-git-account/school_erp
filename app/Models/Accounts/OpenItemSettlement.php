<?php

namespace App\Models\Accounts;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How much of an open item one payment cleared (M10-40).
 *
 * Append-only, like a voucher line: a cancelled payment writes a negative
 * settlement against the same item - never an edit, never a delete.
 *
 * @property int $id
 * @property int $open_item_id
 * @property ?int $voucher_id
 * @property Carbon $settled_on
 * @property string $amount
 */
class OpenItemSettlement extends Model
{
    use BelongsToCompany, BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['settled_on' => 'date', 'amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LedgerIsAppendOnly('A settlement cannot be changed. Cancel the payment instead.');
        });

        static::deleting(function () {
            throw new LedgerIsAppendOnly('A settlement cannot be deleted. Cancel the payment instead.');
        });
    }

    /** @return BelongsTo<OpenItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(OpenItem::class, 'open_item_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }
}
