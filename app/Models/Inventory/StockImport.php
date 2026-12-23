<?php

namespace App\Models\Inventory;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\TracksSheetImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One Excel sheet of opening stock for a store (M19-21): checked into a
 * preview first, then saved as one `opening` stock entry. The shape of
 * LibraryBookImport.
 *
 * @property int $id
 * @property int $school_id
 * @property int $store_id
 * @property int|null $user_id
 * @property string $original_name
 * @property string $disk
 * @property string $path
 * @property array<string, mixed>|null $preview
 * @property Carbon|null $opening_date
 * @property int $created_count
 * @property int $updated_count
 * @property int $rejected_count
 * @property int $next_row
 * @property int|null $stock_entry_id
 * @property string|null $error
 */
class StockImport extends Model
{
    use BelongsToSchool;
    use TracksSheetImport {
        TracksSheetImport::casts as sheetCasts;
    }

    /** The sheet is being read for the preview. */
    public const CHECKING = 'CHECKING';

    /** The preview is ready: good and bad lines, waiting for "Save". */
    public const PREVIEW = 'PREVIEW';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [...$this->sheetCasts(), 'preview' => 'array', 'opening_date' => 'date'];
    }

    public function isPreviewing(): bool
    {
        return in_array($this->status, [self::CHECKING, self::PREVIEW], true);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<StockEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(StockEntry::class, 'stock_entry_id');
    }

    /** @return HasMany<StockImportReject, $this> */
    public function rejects(): HasMany
    {
        return $this->hasMany(StockImportReject::class);
    }
}
