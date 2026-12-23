<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A donation received (M10-27): the donor's details and the donation
 * receipt's number. The amount, the date and whether it still stands are
 * the voucher's.
 *
 * @property int $id
 * @property int $voucher_id
 * @property string $receipt_no
 * @property string $donor_name
 * @property ?string $donor_pan
 * @property ?string $donor_address
 * @property ?string $purpose
 * @property bool $is_80g
 * @property ?string $registration_80g
 * @property ?int $created_by
 */
class Donation extends Model
{
    use BelongsToCompany, BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_80g' => 'boolean'];
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
