<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A refused attempt to start a face attendance kiosk
 * (staff-face-kiosk-contract.md 2.4). Written once, never changed.
 *
 * @property int $id
 * @property int $school_id
 * @property int|null $user_id
 * @property string $reason
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon $created_at
 */
class StaffFaceLinkAttempt extends Model
{
    use BelongsToSchool;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
