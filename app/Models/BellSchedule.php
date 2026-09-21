<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\Concerns\SoftDeletesKeepingKeys;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * A school day's timing: assembly, periods and breaks, and how many periods
 * each weekday runs. The main school has one; the pre-primary wing usually
 * another, shorter one. A class without its own follows the default.
 */
class BellSchedule extends Model
{
    use BelongsToSchool, SoftDeletesKeepingKeys;

    /** Its unique code or name carries `alive`, so a removed row frees it. */
    protected bool $keepsKeysAlive = true;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'days' => 'array'];
    }

    /** @return HasMany<BellSlot, $this> */
    public function slots(): HasMany
    {
        return $this->hasMany(BellSlot::class)->orderBy('sequence');
    }

    /** @return HasMany<SchoolClass, $this> */
    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    /** Teaching periods on an ISO weekday (1 = Monday); 0 when shut. */
    public function periodsOn(int $weekday): int
    {
        $days = $this->days ?? [];

        return min((int) ($days[$weekday] ?? $days[(string) $weekday] ?? 0), $this->periodCount());
    }

    /** @return list<int> ISO weekdays the school is open on this timing */
    public function workingDays(): array
    {
        return array_values(array_filter(range(1, 7), fn (int $d) => $this->periodsOn($d) > 0));
    }

    /** Teaching periods in a week - what a class's subjects have to fit into. */
    public function weekPeriods(): int
    {
        return array_sum(array_map(fn (int $d) => $this->periodsOn($d), range(1, 7)));
    }

    /** Periods on the longest day: the bell's own period count. */
    public function periodCount(): int
    {
        return $this->slots->where('kind', BellSlot::PERIOD)->count();
    }

    /**
     * One weekday's bell, top to bottom, stopping after that day's last
     * period - a five-period Saturday drops the afternoon and its break.
     *
     * @return Collection<int, BellSlot>
     */
    public function dayPlan(int $weekday): Collection
    {
        $last = $this->periodsOn($weekday);

        if ($last === 0) {
            return collect();
        }

        $plan = collect();

        foreach ($this->slots as $slot) {
            $plan->push($slot);

            if ($slot->period_no === $last) {
                break;
            }
        }

        return $plan;
    }

    /** "7:50 am – 2:00 pm" for a day, or null when shut. */
    public function daySpan(int $weekday): ?string
    {
        $plan = $this->dayPlan($weekday);

        return $plan->isEmpty() ? null : $plan->first()->startLabel().' – '.$plan->last()->endLabel();
    }
}
