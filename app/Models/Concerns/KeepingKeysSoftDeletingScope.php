<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Laravel's soft-delete scope, plus one thing: a delete run as a query
 * (`Holiday::query()->whereDate(...)->delete()`) also takes the rows out of
 * their unique key by setting `alive` to NULL. A model delete does the same
 * through SoftDeletesKeepingKeys; without this, a mass delete would leave the
 * removed rows holding their codes and dates.
 */
class KeepingKeysSoftDeletingScope extends SoftDeletingScope
{
    public function extend(Builder $builder)
    {
        parent::extend($builder);

        $builder->onDelete(function (Builder $builder) {
            $column = $this->getDeletedAtColumn($builder);
            $values = [$column => $builder->getModel()->freshTimestampString()];

            if (method_exists($builder->getModel(), 'hasAliveColumn') && $builder->getModel()->hasAliveColumn()) {
                $values['alive'] = null;
            }

            return $builder->update($values);
        });
    }
}
