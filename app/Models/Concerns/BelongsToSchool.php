<?php

namespace App\Models\Concerns;

use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every business model carries school_id, and every query is filtered by it
 * (ADR-012). MySQL has no row-level security, so this trait plus the scoping
 * test suite is the whole defence - R-7.
 *
 * withoutGlobalScopes() is allowed but every call site needs a
 * "// scope-exempt: <reason>" comment.
 */
trait BelongsToSchool
{
    public static function bootBelongsToSchool(): void
    {
        static::addGlobalScope('school', function (Builder $builder) {
            $schoolId = app(SchoolContext::class)->schoolId();

            if ($schoolId !== null) {
                $builder->where($builder->getModel()->qualifyColumn('school_id'), $schoolId);
            }
        });

        static::creating(function (Model $model) {
            if ($model->getAttribute('school_id') === null) {
                $model->setAttribute('school_id', app(SchoolContext::class)->schoolId());
            }
        });
    }
}
