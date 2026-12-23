<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\TracksSheetImport;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Excel sheet of students being brought onto the register, read on the
 * `imports` queue a chunk at a time. Written only through
 * StudentImportService.
 */
class StudentImport extends Model
{
    use BelongsToSchool, TracksSheetImport;

    protected $guarded = [];

    /** @return BelongsTo<User, $this> who uploaded it */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<StudentImportReject, $this> */
    public function rejects(): HasMany
    {
        return $this->hasMany(StudentImportReject::class);
    }
}
