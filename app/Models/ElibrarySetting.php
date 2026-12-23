<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

/**
 * A school's E-library settings, one row in the main database
 * (docs/design/smart-class-elibrary-plan.md 7, 9.4). Read with current(),
 * which makes the row with the defaults the first time. Read and saved
 * through App\Support\SmartClass\ElibrarySettings.
 *
 * @property int $id
 * @property int $school_id
 * @property int $max_upload_mb the biggest PDF that may be uploaded, in MB
 * @property bool $allow_download whether readers get the download and print buttons
 * @property int $max_book_page_kb the biggest page of a book zip, in KB (elibrary-flipbook-plan.md 4)
 * @property int $max_book_pages the most pages in one book
 * @property int|null $updated_by
 */
class ElibrarySetting extends Model
{
    use BelongsToSchool, RecordsActivity;

    public const DEFAULT_MAX_UPLOAD_MB = 20;

    public const DEFAULT_MAX_BOOK_PAGE_KB = 1024;

    public const DEFAULT_MAX_BOOK_PAGES = 500;

    protected $guarded = ['id', 'school_id'];

    protected $attributes = [
        'max_upload_mb' => self::DEFAULT_MAX_UPLOAD_MB,
        'allow_download' => false,
        'max_book_page_kb' => self::DEFAULT_MAX_BOOK_PAGE_KB,
        'max_book_pages' => self::DEFAULT_MAX_BOOK_PAGES,
    ];

    protected function casts(): array
    {
        return [
            'max_upload_mb' => 'integer',
            'allow_download' => 'boolean',
            'max_book_page_kb' => 'integer',
            'max_book_pages' => 'integer',
        ];
    }

    /** This school's row, made with the defaults the first time it is read. */
    public static function current(): self
    {
        $schoolId = app(SchoolContext::class)->schoolId();

        $existing = static::query()->where('school_id', $schoolId)->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            $row = new self;
            $row->forceFill(['school_id' => $schoolId])->save();

            return $row->refresh();
        } catch (QueryException) {
            // Two first reads at once: the other one made it.
            return static::query()->where('school_id', $schoolId)->firstOrFail();
        }
    }

    public function activityLabel(): string
    {
        return __('E-library settings');
    }
}
