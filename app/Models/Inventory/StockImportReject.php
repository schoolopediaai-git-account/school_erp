<?php

namespace App\Models\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of an opening stock import that cannot go in: why, and its cells as
 * they were. Reached only through its import, which carries the school (as
 * LibraryBookImportReject) - so it has no school_id of its own.
 *
 * @property int $row_number
 * @property string $reason
 * @property list<string|null> $cells
 */
class StockImportReject extends Model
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

    /** @return BelongsTo<StockImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(StockImport::class, 'stock_import_id');
    }
}
