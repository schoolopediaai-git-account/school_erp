<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SchoolClass extends Model
{
    use BelongsToSchool, HasFactory;

    protected $table = 'school_classes';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsToMany<Section, $this> */
    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(Section::class, 'school_class_section')
            ->withPivot(['id', 'capacity', 'is_active'])
            ->withTimestamps()
            ->orderBy('sections.name');
    }

    /**
     * The subjects this class runs. The pivot may override the subject's own
     * marks scheme, because Class X English is 80 + 20 and Class VI English is
     * out of 100.
     *
     * @return BelongsToMany<Subject, $this>
     */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'class_subject')
            ->withPivot([
                'id', 'is_active',
                'theory_max', 'theory_pass',
                'practical_max', 'practical_pass',
                'internal_max', 'internal_pass',
            ])
            ->withTimestamps()
            ->orderBy('subjects.sort_order')
            ->orderBy('subjects.name');
    }

    /** @return HasMany<Enrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    /**
     * @param  Builder<SchoolClass>  $query
     * @return Builder<SchoolClass>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sequence')->orderBy('code');
    }
}
