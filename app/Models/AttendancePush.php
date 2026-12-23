<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The last attendance status a child's parents were pushed for one day
 * (AttendancePushService) - so the daily push goes once, and again only as a
 * correction when the status changes.
 *
 * @property int $id
 * @property int $student_id
 * @property Carbon $date
 * @property string $status
 */
class AttendancePush extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }
}
