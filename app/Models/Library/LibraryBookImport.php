<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\TracksSheetImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Excel sheet of books for a library (L-10): checked first into a
 * preview, then - once the librarian says so - saved on the `imports` queue
 * a chunk at a time. Written only through LibraryBookImportService.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property int|null $user_id
 * @property string $original_name
 * @property string $disk
 * @property string $path
 * @property array<string, mixed>|null $preview
 * @property int $created_count
 * @property int $updated_count
 * @property int $copies_count
 * @property int $rejected_count
 * @property int $next_row
 * @property string|null $error
 */
class LibraryBookImport extends Model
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
        return [...$this->sheetCasts(), 'preview' => 'array'];
    }

    public function isPreviewing(): bool
    {
        return in_array($this->status, [self::CHECKING, self::PREVIEW], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::CHECKING => __('Checking the file…'),
            self::PREVIEW => __('Waiting for you to save'),
            self::DONE => __('Finished'),
            self::FAILED => __('Stopped'),
            self::RUNNING => __('Saving…'),
            default => __('Waiting to start'),
        };
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<User, $this> who uploaded it */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<LibraryBookImportReject, $this> */
    public function rejects(): HasMany
    {
        return $this->hasMany(LibraryBookImportReject::class);
    }
}
