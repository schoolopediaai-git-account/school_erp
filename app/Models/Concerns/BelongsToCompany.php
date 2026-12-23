<?php

namespace App\Models\Concerns;

use App\Models\Accounts\AccountCompany;
use App\Support\Context\AccountsContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Every accounts row belongs to one company's books (accounts multi-company
 * contract §3), on top of BelongsToSchool. Every query is filtered to the
 * current company (AccountsContext), and a new row takes it.
 *
 * withoutGlobalScope('company') / withoutGlobalScopes() is allowed but every
 * call site needs a "// scope-exempt: <reason>" comment.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder) {
            $companyId = app(AccountsContext::class)->companyIdOrNull();

            if ($companyId !== null) {
                $builder->where($builder->getModel()->qualifyColumn('company_id'), $companyId);
            }
        });

        static::creating(function (Model $model) {
            if ($model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', app(AccountsContext::class)->companyIdOrNull());
            }
        });
    }

    /** @return BelongsTo<AccountCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(AccountCompany::class, 'company_id');
    }
}
