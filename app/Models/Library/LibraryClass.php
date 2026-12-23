<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A class served by a library. One class, one library - the unique key on
 * (school, class) holds it. Written only through LibrarySetupService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property int $school_class_id
 */
class LibraryClass extends Model
{
    use BelongsToSchool;

    protected $table = 'library_classes';

    protected $guarded = [];

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<SchoolClass, $this> */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }
}
