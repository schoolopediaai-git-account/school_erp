<?php

namespace App\Models\Concerns;

use App\Exceptions\DomainRefusal;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Remove is a soft delete: the row stays, marked removed, and every query
 * that goes through the model stops seeing it.
 *
 * On a table whose code or name is unique, `alive` goes to NULL as the row
 * is removed, which takes it out of the unique key (a unique index never
 * compares NULLs) - so "VI" can be added again without renaming the old one.
 * See the migration 2026_09_21_160000_soft_delete_what_pages_remove.
 */
trait SoftDeletesKeepingKeys
{
    use SoftDeletes;

    /**
     * Replaces SoftDeletes' own boot: the same scope, but a delete run as a
     * query frees the unique key too (KeepingKeysSoftDeletingScope).
     */
    public static function bootSoftDeletes(): void
    {
        static::addGlobalScope(new KeepingKeysSoftDeletingScope);
    }

    public static function bootSoftDeletesKeepingKeys(): void
    {
        static::softDeleted(function ($model) {
            if ($model->hasAliveColumn()) {
                // Straight to the table: no events, no timestamps, nothing else.
                static::withTrashed()->whereKey($model->getKey())->toBase()->update(['alive' => null]);
                $model->setAttribute('alive', null)->syncOriginalAttribute('alive');
            }
        });

        static::restoring(function ($model) {
            if ($model->hasAliveColumn()) {
                $model->setAttribute('alive', 1);
            }
        });
    }

    /** Whether this table's unique key carries `alive`. Set per model. */
    public function hasAliveColumn(): bool
    {
        return property_exists($this, 'keepsKeysAlive') && $this->keepsKeysAlive;
    }

    /**
     * Bring a removed row back - refused, with a sentence, when a live row
     * has taken its code or name since.
     */
    public function restoreOrRefuse(): bool
    {
        try {
            return (bool) $this->restore();
        } catch (UniqueConstraintViolationException) {
            throw new DomainRefusal(__('Something with the same name or code has been added since. Rename one of them first.'));
        }
    }
}
