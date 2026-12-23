<?php

namespace App\Models\Payroll;

use App\Exceptions\LedgerIsAppendOnly;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One component's amount on one sheet row - what the payslip is printed from
 * (payroll design §16.1). Name, kind and code are snapshots. `full_amount`
 * is the month before any cut, `amount` what was paid or deducted;
 * `is_manual` marks an amount typed on the sheet.
 *
 * Changes only while its sheet is a draft.
 *
 * @property int $id
 * @property int $school_id
 * @property int $line_id
 * @property int $component_id
 * @property string $name
 * @property string $short_name
 * @property string $kind
 * @property string|null $system_code
 * @property string $full_amount
 * @property string $amount
 * @property bool $is_manual
 * @property int $sort_order
 */
class PayrollLineComponent extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'full_amount' => 'decimal:2',
            'amount' => 'decimal:2',
            'is_manual' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        $guard = function (PayrollLineComponent $row, string $what) {
            $status = PayrollRun::query()
                ->whereKey(PayrollLine::query()->whereKey($row->line_id)->select('run_id'))
                ->value('status');

            if ($status !== PayrollRun::STATUS_DRAFT) {
                throw new LedgerIsAppendOnly("An amount on an approved salary sheet cannot be {$what} (line component #{$row->id}). Reverse the sheet instead.");
            }
        };

        static::updating(fn (PayrollLineComponent $row) => $guard($row, 'changed'));
        static::deleting(fn (PayrollLineComponent $row) => $guard($row, 'deleted'));
    }

    public function isEarning(): bool
    {
        return $this->kind === SalaryComponent::KIND_EARNING;
    }

    /** @return BelongsTo<PayrollLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'line_id');
    }

    /** @return BelongsTo<SalaryComponent, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class, 'component_id');
    }
}
