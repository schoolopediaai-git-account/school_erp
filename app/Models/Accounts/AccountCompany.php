<?php

namespace App\Models\Accounts;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use App\Models\FeeChart;
use App\Models\Lookup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One set of books inside the school (accounts multi-company plan §3.1):
 * two merged schools in one ERP each keep their own ledgers, vouchers and
 * financial years as a company. Every other accounts model belongs to one
 * (BelongsToCompany); this one is school scoped only.
 *
 * Exactly one company of a school is the default (AccountCompanyService):
 * the books every older entry belongs to, and where anything posts that does
 * not name a company.
 *
 * @property int $id
 * @property int $school_id
 * @property string $name
 * @property string $short_name
 * @property bool $is_default
 * @property bool $is_active
 * @property string $chart
 * @property string $receipt_series
 */
class AccountCompany extends Model
{
    use BelongsToSchool, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    /** Which ready chart a new company is given (ChartOfAccountsService). */
    public const CHART_SCHOOL = 'school';

    public const CHART_TALLY = 'tally';

    public const SERIES_SHARED = 'shared';

    public const SERIES_OWN = 'own';

    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'own_letterhead' => 'boolean',
            'books_from' => 'date',
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['kind_code' => ['account_company_kind', 'kind_id']];
    }

    /** Users ticked for this company. Super admin and admin need no row. @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'account_company_user', 'company_id', 'user_id')->withTimestamps();
    }

    /** Boards whose students post here. @return BelongsToMany<Lookup, $this> */
    public function boards(): BelongsToMany
    {
        return $this->belongsToMany(Lookup::class, 'account_company_boards', 'company_id', 'lookup_id')
            ->withPivot('school_id')->withTimestamps();
    }

    /** Fee charts whose students post here. @return BelongsToMany<FeeChart, $this> */
    public function feeCharts(): BelongsToMany
    {
        return $this->belongsToMany(FeeChart::class, 'account_company_fee_charts', 'company_id', 'fee_chart_id')
            ->withPivot('school_id')->withTimestamps();
    }

    /** @param  Builder<AccountCompany>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function isDefault(): bool
    {
        return (bool) $this->is_default;
    }

    public function displayName(): string
    {
        return trim((string) $this->short_name) !== '' ? (string) $this->short_name : (string) $this->name;
    }
}
