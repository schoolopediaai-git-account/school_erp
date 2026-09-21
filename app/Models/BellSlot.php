<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** One row of a bell: a period, a break or the assembly, with its times. */
class BellSlot extends Model
{
    use BelongsToSchool;

    public const PERIOD = 'PERIOD';

    public const BREAK = 'BREAK';

    public const ASSEMBLY = 'ASSEMBLY';

    public const KINDS = [self::PERIOD, self::BREAK, self::ASSEMBLY];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['period_no' => 'integer', 'sequence' => 'integer'];
    }

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return [
            self::PERIOD => __('Period'),
            self::BREAK => __('Break'),
            self::ASSEMBLY => __('Assembly'),
        ];
    }

    public function isPeriod(): bool
    {
        return $this->kind === self::PERIOD;
    }

    public function minutes(): int
    {
        return (int) Carbon::parse($this->starts_at)->diffInMinutes(Carbon::parse($this->ends_at));
    }

    /** What the row is called on a timetable: "Period 3", or its own label. */
    public function name(): string
    {
        if ($this->label) {
            return $this->label;
        }

        return $this->isPeriod() ? __('Period :n', ['n' => $this->period_no]) : (self::kinds()[$this->kind] ?? $this->kind);
    }

    public function startLabel(): string
    {
        return Carbon::parse($this->starts_at)->format('g:i a');
    }

    public function endLabel(): string
    {
        return Carbon::parse($this->ends_at)->format('g:i a');
    }
}
