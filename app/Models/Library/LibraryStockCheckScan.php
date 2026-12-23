<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One copy found on the shelf during a stock check (L-22).
 *
 * @property int $id
 * @property int $library_stock_check_id
 * @property int $library_copy_id
 * @property int|null $scanned_by
 * @property Carbon $scanned_at
 */
class LibraryStockCheckScan extends Model
{
    use BelongsToSchool;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['scanned_at' => 'datetime'];
    }

    /** @return BelongsTo<LibraryCopy, $this> */
    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryCopy::class, 'library_copy_id')->withTrashed();
    }
}
