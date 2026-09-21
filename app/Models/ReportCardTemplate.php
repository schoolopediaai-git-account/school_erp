<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A report card design (M12-06): the blocks a card prints, in order, and the
 * look of its page. Written only through ReportCardTemplateService.
 */
class ReportCardTemplate extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'layout' => 'array',
            'settings' => 'array',
            'is_default' => 'boolean',
        ];
    }

    /** @return HasMany<ResultSetup, $this> */
    public function resultSetups(): HasMany
    {
        return $this->hasMany(ResultSetup::class);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('is_default')->orderBy('name');
    }
}
