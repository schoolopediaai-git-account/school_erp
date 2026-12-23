<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Model;

/**
 * How much one teacher can take: periods a day, a week, in a row, and the
 * periods they are never free for. A teacher with no row gets the school's
 * defaults (School details), and those start at DEFAULTS.
 */
class TeacherLimit extends Model
{
    use BelongsToSchool;

    /** What the module shipped with - a school that has set nothing. */
    public const DEFAULTS = ['max_per_day' => 7, 'max_per_week' => 32, 'max_in_a_row' => 4, 'unavailable' => []];

    /** @return array{max_per_day: int, max_per_week: int, max_in_a_row: int, unavailable: list<string>} */
    public static function defaults(): array
    {
        $school = app(SchoolContext::class)->school();

        return ($school?->teacherLimitDefaults() ?? array_diff_key(self::DEFAULTS, ['unavailable' => true])) + ['unavailable' => []];
    }

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'max_per_day' => 'integer',
            'max_per_week' => 'integer',
            'max_in_a_row' => 'integer',
            'unavailable' => 'array',
        ];
    }

    public function isUnavailable(int $weekday, int $period): bool
    {
        return in_array("{$weekday}-{$period}", $this->unavailable ?? [], true);
    }
}
