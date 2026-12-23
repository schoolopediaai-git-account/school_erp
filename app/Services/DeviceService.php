<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The phones a login has the app on, for push notifications.
 *
 * One row per FCM token. The app registers its token after every sign-in and
 * whenever Firebase gives it a new one; signing out in the app forgets it.
 * Signing out everywhere, a password reset, a block, or turning the app off
 * for a login forgets all of that login's phones (forgetAll) - a phone that
 * can no longer use the account must not keep getting its notifications.
 */
class DeviceService
{
    /**
     * Upsert by token. A token another login had (a shared phone, signed in
     * as somebody else now) moves to this login.
     *
     * @param  array{token: string, platform: string, app_version?: ?string}  $data
     */
    public function register(User $user, array $data): Device
    {
        return DB::transaction(function () use ($user, $data) {
            $device = Device::query()->where('token', $data['token'])->lockForUpdate()->first() ?? new Device(['token' => $data['token']]);

            $device->fill([
                'user_id' => $user->id,
                'platform' => $data['platform'],
                'app_version' => $data['app_version'] ?? null,
                'last_seen_at' => now(),
            ])->save();

            return $device;
        });
    }

    /**
     * Forget one of this login's own phones. Another login's token, or one
     * never registered, is not found - the same answer, so a token cannot be
     * probed.
     *
     * @throws ModelNotFoundException<Device>
     */
    public function forget(User $user, string $token): void
    {
        $user->devices()->where('token', $token)->firstOrFail()->delete();
    }

    /** Every phone of this login: it has been signed out everywhere. */
    public function forgetAll(User $user): void
    {
        $user->devices()->delete();
    }
}
