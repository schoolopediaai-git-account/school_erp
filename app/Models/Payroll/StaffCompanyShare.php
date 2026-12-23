<?php

namespace App\Models\Payroll;

use App\Models\Accounts\AccountCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One company's percent of a split salary (multi-company plan §5.5). The
 * rows of one person add up to exactly 100.00 (StaffCompanyService). Not
 * money - a setting - so changing the split replaces the rows; a sheet
 * already paid keeps its own snapshot (PayrollLineCompanyShare).
 *
 * @property int $id
 * @property int $school_id
 * @property int $staff_id
 * @property int $company_id
 * @property string $percent
 */
class StaffCompanyShare extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['percent' => 'decimal:2'];
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /** @return BelongsTo<AccountCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(AccountCompany::class, 'company_id');
    }
}
