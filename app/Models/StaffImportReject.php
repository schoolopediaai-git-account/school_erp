<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of a staff import that was not imported: why, and its cells as they
 * were on the sheet. Reached only through its import, which carries the
 * school.
 */
class StaffImportReject extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['cells' => 'array'];
    }

    /** @return BelongsTo<StaffImport, $this> */
    public function staffImport(): BelongsTo
    {
        return $this->belongsTo(StaffImport::class);
    }
}
