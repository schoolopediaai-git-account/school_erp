<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\User;
use App\Support\Auth\DefaultPassword;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A parent's login: giving one, changing its email, taking it away - or
 * linking a member of staff's own login, for staff whose child studies here.
 *
 * One login per parent - the father's and the mother's are separate, so each
 * can be blocked or reset on their own. It always carries the parent role;
 * what that role may open is set on Settings -> Permissions, and whatever it
 * is, a parent sees only their own children on it (ParentScope).
 */
class GuardianLoginService
{
    public function __construct(private readonly LoginControlService $control) {}

    public function create(Guardian $guardian, string $email, string $password): User
    {
        if ($guardian->user_id) {
            throw new DomainRefusal(__(':name already has a login.', ['name' => $guardian->name]));
        }

        $this->ensureEmailFree($email);

        return DB::transaction(function () use ($guardian, $email, $password) {
            $user = User::create([
                'name' => $guardian->name,
                'email' => Str::lower(trim($email)),
                'role_id' => $this->parentRole()->id,
                'password' => Hash::make($password),
            ]);

            // The shared first password (the staff one, config/erp.php) is a
            // first key only: the parent chooses their own at the next sign-in.
            if (DefaultPassword::is($password)) {
                $user->forceFill(['must_change_password' => true])->save();
            }

            $guardian->update(['user_id' => $user->id]);

            return $user;
        });
    }

    /**
     * A login with the shared first password (config/erp.php) and the email
     * on the parent's record - what "Make logins" on Parents -> Parent logins
     * gives. The same path as a login given by hand (create()), so the rules
     * cannot drift, and the parent chooses their own password at the first
     * sign-in.
     *
     * Never throws for a parent it cannot serve: it says why instead, so one
     * parent never stops a whole list.
     *
     * @return string|null why no login was made, or null when one was
     */
    public function makeDefaultLogin(Guardian $guardian): ?string
    {
        $reason = $this->whyNoDefaultLogin($guardian);

        if ($reason !== null) {
            return $reason;
        }

        try {
            $this->create($guardian, (string) $guardian->email, DefaultPassword::value());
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
     * Why this parent cannot be given a login automatically, in words for the
     * Parent logins page - or null when they can. Parents sign in with an
     * email address (LoginRequest, the API's AuthController), so an email of
     * their own is what a login needs.
     */
    public function whyNoDefaultLogin(Guardian $guardian): ?string
    {
        if ($guardian->user_id) {
            return __('Already has a login.');
        }

        $email = Str::lower(trim((string) $guardian->email));

        if ($email === '') {
            return __("Needs an email on the parent's record.");
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return __("The email on the parent's record is not a valid address. Correct it on Parents.");
        }

        $owner = User::query()->where('email', $email)->value('id');

        if ($owner === null) {
            return null;
        }

        // The father and the mother are often given one family email, and
        // one email signs in one person only.
        $partner = Guardian::query()
            ->where('family_id', $guardian->family_id ?? 0)
            ->where('user_id', $owner)
            ->first();

        if ($partner) {
            return __('Shares this email with the :relationship (:name), who already signs in with it. Add a different email for this parent.', [
                'relationship' => Str::lower($partner->relationshipLabel()),
                'name' => $partner->name,
            ]);
        }

        // Never made by a list: linking a staff login is done one parent at a
        // time, on Login access, by a person who has looked.
        return $this->staffLoginWithEmail($email)
            ? __('This email is a staff login. Link it on this parent’s Login access page.')
            : __('Another login already uses this email.');
    }

    /**
     * The member of staff whose login uses this email, when there is one -
     * what the Login access page offers to link instead of refusing the
     * email as taken.
     */
    public function staffLoginWithEmail(string $email): ?User
    {
        $email = Str::lower(trim($email));

        if ($email === '') {
            return null;
        }

        $user = User::query()->with('staff')->where('email', $email)->first();

        return $user?->staff ? $user : null;
    }

    /**
     * Link a member of staff's own login to this parent record, so the staff
     * member can switch to Parent in the phone app (Support\Access\ViewAs).
     * No new login and no password change: the staff login stays exactly as
     * it is, and the website still acts as staff.
     */
    public function linkStaff(Guardian $guardian, User $user): void
    {
        DB::transaction(function () use ($guardian, $user) {
            $guardian = Guardian::query()->whereKey($guardian->id)->lockForUpdate()->firstOrFail();
            $user = User::query()->with('staff')->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($guardian->user_id) {
                throw new DomainRefusal(__(':name already has a login.', ['name' => $guardian->name]));
            }

            if ($user->staff === null) {
                throw new DomainRefusal(__('Only a staff login can be linked to a parent.'));
            }

            if ($user->isBlocked()) {
                throw new DomainRefusal(__('This staff login is blocked. Unblock it on Staff first.'));
            }

            $other = Guardian::query()->where('user_id', $user->id)->first();

            if ($other) {
                throw new DomainRefusal(__('This staff login is already linked to :name. Unlink it there first.', ['name' => $other->name]));
            }

            $guardian->update(['user_id' => $user->id]);
        });
    }

    /** Whether this parent's login is a member of staff's own, linked. */
    public function isStaffLogin(Guardian $guardian): bool
    {
        return $guardian->user_id !== null && $guardian->user?->staff !== null;
    }

    /** A new email; the password stays as it was. */
    public function update(Guardian $guardian, string $email): User
    {
        $user = $this->loginOf($guardian);

        // A linked staff login is changed on Staff, never from a parent record.
        if ($user->staff !== null) {
            throw new DomainRefusal(__('This is a staff login. Change it on Staff → Login access.'), 'form.email');
        }
        $this->ensureEmailFree($email, $user->id);

        $user->update(['name' => $guardian->name, 'email' => Str::lower(trim($email))]);

        return $user;
    }

    /**
     * Take the login away. The parent's record and their children are
     * untouched; the login, its notifications and its phones go.
     *
     * A member of staff's own login, linked here, is only unlinked: the staff
     * login is never blocked, deleted or changed from a parent record.
     */
    public function revoke(Guardian $guardian): void
    {
        $user = $this->loginOf($guardian);

        if ($user->staff !== null) {
            $guardian->update(['user_id' => null]);

            return;
        }

        DB::transaction(function () use ($guardian, $user) {
            $guardian->update(['user_id' => null]);
            $this->control->signOutEverywhere($user);
            $user->notifications()->delete();
            $user->delete();
        });
    }

    private function loginOf(Guardian $guardian): User
    {
        return $guardian->user ?? throw new DomainRefusal(__(':name has no login yet.', ['name' => $guardian->name]));
    }

    private function parentRole(): Role
    {
        return Role::query()->where('code', 'parent')->first()
            ?? throw new DomainRefusal(__('The parent role is missing. Ask the super admin to restore it on Settings → Roles.'));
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
