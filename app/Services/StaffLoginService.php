<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Support\Auth\DefaultPassword;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A member of staff's login: giving one, changing it, taking it away.
 *
 * The staff record is the person; the user row is only how they sign in. So
 * the login is named after the staff record, carries the staff record's role,
 * and everything given to the person - tasks, above all - hangs off the staff
 * record and follows the login as it comes and goes (Staff::booted).
 */
class StaffLoginService
{
    public function __construct(private readonly LoginControlService $control) {}

    /** Twelve characters, no look-alikes (LoginControlService). */
    public function suggestPassword(): string
    {
        return $this->control->suggestPassword();
    }

    public function create(Staff $staff, string $email, int $roleId, string $password): User
    {
        if ($staff->user_id) {
            throw new DomainRefusal(__(':name already has a login.', ['name' => $staff->fullName()]));
        }

        $role = $this->staffRole($roleId);
        $this->ensureEmailFree($email);

        return DB::transaction(function () use ($staff, $email, $role, $password) {
            $user = User::create([
                'name' => $staff->fullName(),
                'email' => Str::lower(trim($email)),
                'role_id' => $role->id,
                'password' => Hash::make($password),
            ]);

            // The shared first password is a first key only: whoever is given
            // it chooses their own at the next sign-in (EnsurePasswordChanged).
            if (DefaultPassword::is($password)) {
                $user->forceFill(['must_change_password' => true])->save();
            }

            $staff->update(['user_id' => $user->id, 'role_id' => $role->id]);

            return $user;
        });
    }

    /**
     * A login with the shared first password (config/erp.php), the staff
     * record's email and its role - what adding or importing a member of
     * staff, and "Make logins" on Staff -> Staff logins, give. The same path
     * as a login given by hand (create()), so the rules cannot drift.
     *
     * Never throws for a person it cannot serve: it says why instead, so a
     * staff save or an import row is never lost over a login.
     *
     * @return string|null why no login was made, or null when one was
     */
    public function makeDefaultLogin(Staff $staff): ?string
    {
        $reason = $this->whyNoDefaultLogin($staff);

        if ($reason !== null) {
            return $reason;
        }

        try {
            $this->create($staff, (string) $staff->email, (int) $staff->role_id, DefaultPassword::value());
        } catch (DomainRefusal $e) {
            return $e->getMessage();
        } catch (QueryException $e) {
            // Two saves racing for one email: the unique key said no.
            report($e);

            return __('Another login already uses this email.');
        }

        return null;
    }

    /**
     * Why this person cannot be given a login automatically, in words for the
     * Staff logins page - or null when they can. The sign-in form takes an
     * email address (LoginRequest, the API's AuthController), so an email is
     * what a login needs.
     */
    public function whyNoDefaultLogin(Staff $staff): ?string
    {
        if ($staff->user_id) {
            return __('Already has a login.');
        }

        if (! in_array($staff->status, [null, 'ACTIVE', 'ON_LEAVE'], true)) {
            return __('Has left the school.');
        }

        $email = trim((string) $staff->email);

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return __('Needs an email. Add one on their staff record.');
        }

        $role = $staff->role_id ? Role::query()->forStaff()->find($staff->role_id) : null;

        if ($role === null) {
            return __('Needs a role. Choose one on their staff record.');
        }

        // Somebody has to be able to get back in: a super admin login is
        // never made with a password everybody knows.
        if ($role->isSuperAdmin()) {
            return __('A super admin login is never made automatically.');
        }

        if (User::query()->where('email', Str::lower($email))->exists()) {
            return __('Another login already uses this email.');
        }

        return null;
    }

    /** A new email or role; the password stays as it was. */
    public function update(Staff $staff, string $email, int $roleId): User
    {
        $user = $this->loginOf($staff);
        $role = $this->staffRole($roleId);
        $this->ensureEmailFree($email, $user->id);

        DB::transaction(function () use ($staff, $user, $email, $role) {
            $user->update(['name' => $staff->fullName(), 'email' => Str::lower(trim($email)), 'role_id' => $role->id]);
            $staff->update(['role_id' => $role->id]);
        });

        return $user;
    }

    /** A new password. Every phone signed in with the old one is signed out. */
    public function resetPassword(Staff $staff, string $password): User
    {
        return $this->control->resetPassword($this->loginOf($staff), $password);
    }

    /**
     * Take the login away. The staff record and the tasks given to them stay;
     * the account, its own notes-to-self and its notifications go.
     */
    public function revoke(Staff $staff): void
    {
        $user = $this->loginOf($staff);

        if ($user->id === auth()->id()) {
            throw new DomainRefusal(__('You cannot remove your own login.'));
        }

        DB::transaction(function () use ($staff, $user) {
            // Unlink first: the tasks given to the person move off the login
            // before the login's own list is deleted with it.
            $staff->update(['user_id' => null]);
            $user->tokens()->delete();
            $user->notifications()->delete();
            $user->delete();
        });
    }

    private function loginOf(Staff $staff): User
    {
        return $staff->user ?? throw new DomainRefusal(__(':name has no login yet.', ['name' => $staff->fullName()]));
    }

    private function staffRole(int $roleId): Role
    {
        return Role::query()->forStaff()->find($roleId)
            ?? throw new DomainRefusal(__('Choose a staff role for this login.'), 'form.role_id');
    }

    private function ensureEmailFree(string $email, ?int $except = null): void
    {
        $taken = User::query()
            ->where('email', Str::lower(trim($email)))
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->exists();

        if ($taken) {
            throw new DomainRefusal(__('Another login already uses this email.'), 'form.email');
        }
    }
}
