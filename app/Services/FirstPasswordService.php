<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The website's "Choose a new password" page, for a login still on the
 * shared first password (users.must_change_password). They signed in with it
 * a moment ago, so it is not asked for again; what the new one may be is
 * FirstPasswordRequest's.
 *
 * The phone app does the same through POST /api/v1/me/password (My profile's
 * AccountProfileService::changePassword), which clears the flag too.
 */
class FirstPasswordService
{
    public function __construct(private readonly LoginControlService $control) {}

    public function choose(User $user, string $password, ?string $keepSessionId = null): void
    {
        if (! $user->mustChangePassword()) {
            throw new DomainRefusal(__('Your password has already been chosen. Change it from My profile.'));
        }

        DB::transaction(function () use ($user, $password, $keepSessionId) {
            $user->forceFill([
                'password' => Hash::make($password),
                'must_change_password' => false,
            ])->save();

            // Anybody else who signed in with the shared password is out.
            $this->control->signOutOthers($user, $keepSessionId);
        });
    }
}
