<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A librarian of a library. LibraryScope reads these to decide which
 * libraries a librarian's login sees. Written only through
 * LibrarySetupService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property int $staff_id
 */
class LibraryStaff extends Model
{
    use BelongsToSchool;

    protected $table = 'library_staff';

    protected $guarded = [];

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }
}
