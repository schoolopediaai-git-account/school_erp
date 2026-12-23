<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One daily task's run on one day (App\Support\Schedule\DailyTasks).
 *
 * The row is the claim: (name, ran_on) is unique, so whichever of cron's
 * `schedule:run` and the web runner inserts it first runs the task, and the
 * other finds it taken. Not school-scoped: a task runs once per installation,
 * not once per school.
 *
 * @property int $id
 * @property string $name
 * @property Carbon $ran_on
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string $status
 * @property string|null $message
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ScheduledRun extends Model
{
    /** Claimed for today and on the queue; started_at is set once it begins. */
    public const QUEUED = 'queued';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ran_on' => 'date',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isFinished(): bool
    {
        return $this->status === self::DONE || $this->status === self::FAILED;
    }
}
