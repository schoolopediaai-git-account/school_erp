<?php

namespace App\Models\Library;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of a book import that cannot go in: why, and its cells as they were
 * on the sheet. Reached only through its import, which carries the school.
 *
 * @property int $row_number
 * @property string $reason
 * @property list<string|null> $cells
 */
class LibraryBookImportReject extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['cells' => 'array'];
    }

    /** The line on the sheet - the heading is line 1. */
    public function line(): int
    {
        return $this->row_number + 1;
    }

    /** @return BelongsTo<LibraryBookImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(LibraryBookImport::class, 'library_book_import_id');
    }
}
