<?php

namespace App\Support\Access;

use App\Models\Student;
use App\Models\User;

/**
 * Staff or Parent: which face a member of staff shows on the phone app.
 *
 * A member of staff whose child studies at the school can be linked to the
 * child's parent record (Parents -> Login access, GuardianLoginService::
 * linkStaff). The app then offers a switch, and while it is on Parent it
 * sends `X-View: parent` on every request. For that request the login is a
 * parent's in every way: ParentScope and TeachingScope see only their own
 * family's children, the abilities are the parent role's (never the staff
 * role's, never their personal ticks), and the token is read against those
 * parent abilities instead of the staff list it was minted with.
 *
 * Only the API asks for it (ApplyViewAs, on the token routes). The website
 * always acts as staff. The header from anybody who cannot switch - a member
 * of staff not linked to a parent record, or a plain parent - is ignored.
 *
 * Request-scoped: bound with `scoped()`, set by the middleware at the start
 * of each API request and cleared at its end, so one request's choice never
 * leaks into the next.
 */
class ViewAs
{
    public const HEADER = 'X-View';

    public const STAFF = 'staff';

    public const PARENT = 'parent';

    /** The login acting as a parent on this request, or null for none. */
    private ?int $parentUserId = null;

    /** Apply the header for this request's signed-in login. */
    public function apply(?User $user, ?string $header): void
    {
        $this->parentUserId = $user !== null && $header === self::PARENT && self::canSwitch($user)
            ? (int) $user->id
            : null;
    }

    public function clear(): void
    {
        $this->parentUserId = null;
    }

    /** Whether this login is acting as a parent on this request. */
    public function isParent(?User $user): bool
    {
        return $user !== null && $this->parentUserId !== null && (int) $user->id === $this->parentUserId;
    }

    /**
     * Whether this login may switch to Parent: a member of staff linked to a
     * parent record whose family has at least one child.
     */
    public static function canSwitch(User $user): bool
    {
        if ($user->staff === null) {
            return false;
        }

        $familyId = $user->guardian?->family_id;

        return $familyId !== null && Student::query()->where('family_id', $familyId)->exists();
    }
}
