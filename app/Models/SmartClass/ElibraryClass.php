<?php

namespace App\Models\SmartClass;

use App\Models\Concerns\SoftDeletesKeepingKeys;
use Database\Factories\SmartClass\ElibraryClassFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An E-library class (docs/design/smart-class-elibrary-plan.md 3.3): the
 * school's own class list for Smart class, typed by hand - not the ERP's
 * classes, and with no link to them. Class subjects belong to one of these;
 * games and quizzes will hang on the same list.
 *
 * Every reader sees every E-library class; anyone with elibrary.manage
 * manages every one (Support\Access\ElibraryScope).
 *
 * @property int $id
 * @property string $name
 * @property int $sort_order
 * @property bool $is_active
 * @property ?int $created_by
 * @property ?int $updated_by
 * @property ?int $alive
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 * @property ?Carbon $deleted_at
 */
class ElibraryClass extends Model
{
    /** @use HasFactory<ElibraryClassFactory> */
    use HasFactory, SoftDeletesKeepingKeys;

    /** The name is unique among rows not removed (alive). */
    protected bool $keepsKeysAlive = true;

    protected $connection = 'smartclass';

    protected $table = 'sc_classes';

    protected $guarded = ['id', 'alive'];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'alive' => 'integer',
        ];
    }

    /** @return HasMany<Subject, $this> the class subjects of this class */
    public function subjects(): HasMany
    {
        return $this->hasMany(Subject::class, 'sc_class_id');
    }

    /**
     * Shown to readers.
     *
     * @param  Builder<ElibraryClass>  $query
     * @return Builder<ElibraryClass>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<ElibraryClass>  $query
     * @return Builder<ElibraryClass>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
