<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of an import that was not imported: why, and its cells as they were
 * on the sheet. Reached only through its import, which carries the school.
 */
class StudentImportReject extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['cells' => 'array'];
    }

    /** @return BelongsTo<StudentImport, $this> */
    public function studentImport(): BelongsTo
    {
        return $this->belongsTo(StudentImport::class);
    }
}
