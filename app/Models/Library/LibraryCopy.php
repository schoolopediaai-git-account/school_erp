<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One physical book, with its book number (accession number) and where it
 * is (LIBRARY_PLAN.md §4.2, §4.3). `status` moves only through
 * LibraryBookService::setCopyStatus() and LibraryCirculationService - an
 * issued copy is `issued` exactly while it has an open issue.
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property int $library_book_id
 * @property string $accession_no
 * @property string|null $number_prefix
 * @property int|null $number_seq
 * @property string $status
 * @property Carbon|null $acquired_on
 */
class LibraryCopy extends Model
{
    // Not RecordsActivity: the status flips on every issue and return, and
    // library_issue_events already keeps that history.
    use BelongsToSchool, SoftDeletesKeepingKeys;

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_LOST = 'lost';

    public const STATUS_DAMAGED = 'damaged';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUSES = [self::STATUS_AVAILABLE, self::STATUS_ISSUED, self::STATUS_LOST, self::STATUS_DAMAGED, self::STATUS_WITHDRAWN];

    /** Its book number carries `alive`, so a removed copy frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['acquired_on' => 'date'];
    }

    /** The book number's parts are kept beside it, for the next automatic number. */
    protected static function booted(): void
    {
        static::saving(function (LibraryCopy $copy) {
            if ($copy->isDirty('accession_no') || ! $copy->exists) {
                ['prefix' => $copy->number_prefix, 'seq' => $copy->number_seq] = self::numberParts((string) $copy->accession_no);
            }
        });
    }

    /**
     * "P-0012" => prefix "p-", seq 12 (lower case, as the collation compares);
     * a number that does not end in digits has neither.
     *
     * @return array{prefix: ?string, seq: ?int}
     */
    public static function numberParts(string $accessionNo): array
    {
        return preg_match('/^(.*?)(\d{1,18})$/u', $accessionNo, $m) === 1
            ? ['prefix' => mb_strtolower($m[1]), 'seq' => (int) $m[2]]
            : ['prefix' => null, 'seq' => null];
    }

    /** What a person reads for a status. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_AVAILABLE => __('On the shelf'),
            self::STATUS_ISSUED => __('Given out'),
            self::STATUS_LOST => __('Lost'),
            self::STATUS_DAMAGED => __('Damaged'),
            self::STATUS_WITHDRAWN => __('Removed from library'),
            default => $status,
        };
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_AVAILABLE;
    }

    /** @param  Builder<LibraryCopy>  $query */
    public function scopeAvailable(Builder $query): void
    {
        $query->where('status', self::STATUS_AVAILABLE);
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return BelongsTo<LibraryBook, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'library_book_id');
    }

    /** @return HasMany<LibraryIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(LibraryIssue::class);
    }
}
