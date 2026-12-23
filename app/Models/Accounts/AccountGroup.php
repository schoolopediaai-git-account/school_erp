<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A group in the chart of accounts (M10-02): "Fee income" under Tally's
 * "Direct Incomes" (docs/design/accounts-tally-plan.md §3.2).
 *
 * `nature` is copied from the root, so every report knows a ledger's side
 * from its group alone. System groups (is_system) are the installer's and
 * cannot be removed; the school may rename them.
 *
 * @property int $id
 * @property ?int $parent_id
 * @property string $name
 * @property string $nature
 * @property ?string $system_key
 * @property bool $is_system
 * @property ?string $tally_name Tally's own name; the Tally XML border only (links stay by id)
 * @property bool $affects_gross Sales / Purchase / Direct groups: before the gross surplus
 * @property bool $is_primary One of Tally's 28 predefined groups: not renamed or removed
 * @property ?Carbon $group_checked_at The accountant confirmed its Tally group (school groups only)
 */
class AccountGroup extends Model
{
    use BelongsToCompany, BelongsToSchool, RecordsActivity, SoftDeletesKeepingKeys;

    public const ASSET = 'asset';

    public const LIABILITY = 'liability';

    public const INCOME = 'income';

    public const EXPENSE = 'expense';

    public const FUND = 'fund';

    public const NATURES = [self::ASSET, self::LIABILITY, self::INCOME, self::EXPENSE, self::FUND];

    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'affects_gross' => 'boolean', 'is_primary' => 'boolean', 'group_checked_at' => 'datetime'];
    }

    /** @return BelongsTo<AccountGroup, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(AccountGroup::class, 'parent_id');
    }

    /** @return HasMany<AccountGroup, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(AccountGroup::class, 'parent_id')->orderBy('sort_order');
    }

    /** @return HasMany<Ledger, $this> */
    public function ledgers(): HasMany
    {
        return $this->hasMany(Ledger::class);
    }
}
