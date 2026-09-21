<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * How much one teacher can take: periods a day, a week, in a row, and the
 * periods they are never free for. A teacher with no row gets the defaults.
 */
class TeacherLimit extends Model
{
    use BelongsToSchool;

    public const DEFAULTS = ['max_per_day' => 7, 'max_per_week' => 32, 'max_in_a_row' => 4, 'unavailable' => []];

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
