<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock check of one library (L-22): open until it is finished, and it
 * may take days - the scans are kept. Written only through
 * LibraryStockCheckService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property Carbon $started_at
 * @property int|null $started_by
 * @property Carbon|null $finished_at
 * @property int|null $finished_by
 * @property int $marked_lost
 */
class LibraryStockCheck extends Model
{
    use BelongsToSchool;

    protected $guarded = ['open_library_id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'marked_lost' => 'integer',
        ];
    }

    public function isOpen(): bool
    {
        return $this->finished_at === null;
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<User, $this> */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** @return HasMany<LibraryStockCheckScan, $this> */
    public function scans(): HasMany
    {
        return $this->hasMany(LibraryStockCheckScan::class);
    }
}
