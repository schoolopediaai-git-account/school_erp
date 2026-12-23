<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Lookup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which ledger a payment mode lands in (M10-15). Read through
 * ChartOfAccountsService::ledgerForPaymentMode, which falls back to a
 * default when a mode has no row.
 */
class PaymentModeLedger extends Model
{
    use BelongsToCompany, BelongsToSchool, RecordsActivity;

    protected $guarded = [];

    /** @return BelongsTo<Lookup, $this> */
    public function mode(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'lookup_id');
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }
}
