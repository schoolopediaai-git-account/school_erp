<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a grade scale applies: a subject kind - which is a report card part - (a lookup), a class, both,
 * or - with neither - everywhere a more particular scale does not.
 */
class GradeScaleUse extends Model
{
    use BelongsToSchool;

    protected $guarded = [];

    /** @return BelongsTo<GradeScale, $this> */
    public function scale(): BelongsTo
    {
        return $this->belongsTo(GradeScale::class, 'grade_scale_id');
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    /** @return BelongsTo<Lookup, $this> */
    public function part(): BelongsTo
    {
        return $this->belongsTo(Lookup::class, 'report_card_part_id');
    }
}
