<?php

namespace App\Models\Payroll;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * One company's part of a payroll payment split between accounts companies
 * (multi-company plan §5.5): the cash or bank ledger it was paid from, the
 * amount and, once posted, the voucher. Only `voucher_id` is ever filled in
 * after the row is written.
 *
 * @property int $id
 * @property int $school_id
 * @property string $source_type
 * @property int $source_id
 * @property int $company_id
 * @property int $through_ledger_id
 * @property string $amount
 * @property int|null $voucher_id
 */
class PayrollCompanyPayment extends Model
{
    use BelongsToSchool;

    public const RUN = 'payroll_run';

    public const RELEASE = 'payroll_release';

    public const STATUTORY = 'statutory';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(function (PayrollCompanyPayment $row) {
            if (array_keys($row->getDirty()) !== ['voucher_id'] && array_diff(array_keys($row->getDirty()), ['voucher_id', 'updated_at']) !== []) {
                throw new \LogicException('Only the voucher of a company payment is filled in later.');
            }
        });
    }

    /**
     * company id => through ledger id, for one source.
     *
     * @return array<int, int>
     */
    public static function ledgersFor(string $type, int $sourceId): array
    {
        return self::query()->where('source_type', $type)->where('source_id', $sourceId)
            ->orderBy('id')->pluck('through_ledger_id', 'company_id')
            ->mapWithKeys(fn ($l, $c) => [(int) $c => (int) $l])->all();
    }
}
