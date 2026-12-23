<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\RecordsActivity;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;

/**
 * A school's appointment settings, one row (appointments-plan.md §9). Read
 * with current(), which makes the row with the defaults the first time.
 *
 * @property int $id
 * @property int $school_id
 * @property int $book_days_ahead how many days ahead of today a parent may ask for
 * @property int|null $handler_user_id the member of staff named to check appointments; null for everybody with the page
 * @property int|null $updated_by
 */
class AppointmentSetting extends Model
{
    use BelongsToSchool, RecordsActivity;

    public const DEFAULT_DAYS_AHEAD = 14;

    /** The most a school may set: a quarter of a year. */
    public const MAX_DAYS_AHEAD = 90;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['book_days_ahead' => 'integer'];
    }

    /** This school's row, made with the defaults when there is none yet. */
    public static function current(): self
    {
        return self::query()->firstOrCreate(
            ['school_id' => app(SchoolContext::class)->schoolId()],
            ['book_days_ahead' => self::DEFAULT_DAYS_AHEAD],
        );
    }

    public function activityLabel(): string
    {
        return __('Appointment settings');
    }
}
