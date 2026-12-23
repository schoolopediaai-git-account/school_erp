<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of an appointment's history: asked, confirmed, moved, declined,
 * cancelled, met or did not come. Insert only - the history is what
 * happened, so changing or deleting a row throws.
 *
 * @property int $id
 * @property int $appointment_id
 * @property string|null $status_from
 * @property string $status_to
 * @property string|null $note
 * @property int|null $user_id
 * @property string|null $user_name
 * @property Carbon|null $created_at
 */
class AppointmentUpdate extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (AppointmentUpdate $update) {
            throw new LogicException("An appointment update cannot be changed (#{$update->id}). Write a new one instead.");
        });

        static::deleting(function (AppointmentUpdate $update) {
            throw new LogicException("An appointment update cannot be deleted (#{$update->id}). Write a new one instead.");
        });
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
