<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What a vendor ledger has no column for (M10-19): contact, GSTIN, PAN, the
 * TDS rate. One per vendor ledger; the vendor's balance lives in the books,
 * never here.
 *
 * @property int $id
 * @property int $ledger_id
 * @property ?string $phone
 * @property ?string $email
 * @property ?string $address
 * @property ?string $gstin
 * @property ?string $pan
 * @property ?string $tds_rate
 * @property ?string $notes
 */
class VendorProfile extends Model
{
    use BelongsToCompany, BelongsToSchool, SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['tds_rate' => 'decimal:2'];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }
}
