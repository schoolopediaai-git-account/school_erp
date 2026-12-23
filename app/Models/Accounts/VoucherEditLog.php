<?php

namespace App\Models\Accounts;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Alter of a voucher (M10-69): who, when, why, and the voucher before
 * and after. Written by PostingService::alter() in the same transaction as
 * the reversal and the corrected voucher.
 *
 * Append-only, like the voucher lines it describes: never updated, never
 * deleted.
 *
 * @property int $id
 * @property int $voucher_id
 * @property int $original_voucher_id
 * @property string $number
 * @property ?int $user_id
 * @property ?string $reason
 * @property array<string, mixed> $old_values
 * @property array<string, mixed> $new_values
 * @property Carbon $created_at
 */
class VoucherEditLog extends Model
{
    use BelongsToCompany, BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LedgerIsAppendOnly('An edit log row cannot be changed.');
        });

        static::deleting(function () {
            throw new LedgerIsAppendOnly('An edit log row cannot be deleted.');
        });
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Voucher, $this> */
    public function original(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'original_voucher_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
