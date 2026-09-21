<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SchoolClass extends Model
{
    use BelongsToSchool, HasFactory, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $table = 'school_classes';

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return ['stream_code' => ['stream', 'stream_id']];
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** @return BelongsToMany<Section, $this> */
    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(Section::class, 'school_class_section')
            ->withPivot(['id', 'capacity', 'room_id', 'is_active'])
            ->withTimestamps()
            ->orderBy('sections.name');
    }

    /**
     * The subjects this class runs, with its weekly load and whether students
     * choose it. Marks are not on this row any more - they belong to exam
     * setup (M11-02).
     *
     * @return BelongsToMany<Subject, $this>
     */
    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'class_subject')
            ->withPivot([
                'id', 'is_active',
                // Its weekly load in this class, for the timetable.
                'periods_per_week', 'double_periods', 'max_per_day', 'room_kind_id', 'prefer',
                // Chosen by the student rather than taken by all, and the
                // choice it belongs to ("Third language").
                'is_optional', 'option_group',
            ])
            ->withTimestamps()
            ->orderBy('subjects.sort_order')
            ->orderBy('subjects.name');
    }

    /**
     * Its own bell, when it runs on a different timing from the rest of the
     * school (the pre-primary wing). Null follows the school default.
     *
     * @return BelongsTo<BellSchedule, $this>
     */
    public function bellSchedule(): BelongsTo
    {
        return $this->belongsTo(BellSchedule::class);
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
