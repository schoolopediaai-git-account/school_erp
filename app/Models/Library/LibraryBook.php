<?php

namespace App\Models\Library;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\HasLookups;
use App\Models\Concerns\RecordsActivity;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A title in a library (LIBRARY_PLAN.md §4.1). Its copies are the books on
 * the shelf. Category and language are school lists: `category_code` and
 * `language_code` read and write the lookup ids (HasLookups, ADR-017).
 *
 * @property int $id
 * @property int $school_id
 * @property int $library_id
 * @property string $title
 * @property string|null $author
 * @property string|null $publisher
 * @property string|null $edition
 * @property int|null $published_year
 * @property string|null $isbn
 * @property int|null $category_id
 * @property int|null $language_id
 * @property string|null $rack
 * @property string|null $price
 * @property string|null $notes
 */
class LibraryBook extends Model
{
    use BelongsToSchool, HasLookups, RecordsActivity, SoftDeletesKeepingKeys;

    protected $guarded = [];

    /** @return array<string, array{0: string, 1: string}> */
    public static function lookupAttributes(): array
    {
        return [
            'category_code' => ['library_category', 'category_id'],
            'language_code' => ['library_language', 'language_id'],
        ];
    }

    protected function casts(): array
    {
        return [
            'published_year' => 'integer',
            'price' => 'decimal:2',
        ];
    }

    /**
     * Title or author containing the words, or an ISBN. LIKE rather than
     * MATCH: the FULLTEXT index ignores words under three letters, and a
     * librarian types "Ra" for Ramayana.
     *
     * @param  Builder<LibraryBook>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $query->where(function (Builder $q) use ($term) {
            $q->where('title', 'like', "%{$term}%")
                ->orWhere('author', 'like', "%{$term}%")
                ->orWhere('isbn', $term);
        });
    }

    /** @return BelongsTo<Library, $this> */
    public function library(): BelongsTo
    {
        return $this->belongsTo(Library::class);
    }

    /** @return HasMany<LibraryCopy, $this> */
    public function copies(): HasMany
    {
        return $this->hasMany(LibraryCopy::class);
    }

    public function activityLabel(): string
    {
        return $this->title;
    }
}
