<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A phone with the app on it, for push notifications: its Firebase Cloud
 * Messaging registration token and whose login it is signed in as.
 *
 * Written only by DeviceService (registering, signing out) and PushSender
 * (a token Firebase says is gone). Not scoped to a school: a device belongs
 * to a login, and a login reaches it only through its own user_id.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token
 * @property string $platform
 * @property string|null $app_version
 * @property Carbon|null $last_seen_at
 */
class Device extends Model
{
    public const PLATFORMS = ['android', 'ios'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
