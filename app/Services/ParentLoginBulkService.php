<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Guardian;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Parents -> Parent logins: every father's, mother's and guardian's login on
 * one page, and the same change made to many at once - turn on, turn off,
 * make, reset the password. The parents' twin of StaffLoginBulkService
 * (ADR-002: the screen is thin and comes here).
 *
 * Nothing here re-implements a login rule. Turning off is
 * LoginControlService::block (which ends the website sessions and the phone
 * tokens too), turning on is unblock, a reset is resetPassword, and making a
 * login is GuardianLoginService::makeDefaultLogin - the very path a login
 * given on Parents -> Login access takes. This only walks the parents and
 * counts.
 *
 * One row a parent, not a family: the father's and the mother's logins are
 * separate. A teacher sees only the parents of the children they teach
 * (TeachingScope), as on the Parents list.
 */
class ParentLoginBulkService
{
    public const TURN_ON = 'on';

    public const TURN_OFF = 'off';

    public const MAKE = 'make';

    public const RESET = 'reset';

    public const ACTIONS = [self::TURN_ON, self::TURN_OFF, self::MAKE, self::RESET];

    /** Login status filter values. */
    public const STATUSES = ['none', 'on', 'off', 'first'];

    /** How many people a result names; the rest are only counted. */
    private const NAMED_SKIPS = 100;

    public function __construct(
        private readonly GuardianLoginService $logins,
        private readonly LoginControlService $control,
        private readonly LookupCatalogue $catalogue,
        private readonly TeachingScope $scope,
        private readonly StaffLoginBulkService $staff,
    ) {}

    /**
     * Every parent the filters leave, of the families with a child this
     * person may see, in the order of the Parents list: Parent ID by its
     * running number, then father, mother and the rest.
     *
     * @param  array{search?: string, class?: int|string, section?: int|string, relationship?: string, status?: string}  $filters
     * @return Builder<Guardian>
     */
    public function query(array $filters, User $for): Builder
    {
        $term = trim((string) ($filters['search'] ?? ''));
        $digits = (string) preg_replace('/\D/', '', $term);
        $class = (int) ($filters['class'] ?? 0);
        $section = (int) ($filters['section'] ?? 0);
        $relationship = strtoupper(trim((string) ($filters['relationship'] ?? '')));
        $status = (string) ($filters['status'] ?? '');
        $sessionId = app(SchoolContext::class)->sessionId() ?? 0;

        // The children this person may see, enrolled in the session picked in
        // the top bar (parents follow their children - owner, 2026-12-06) -
        // and, with a class or section chosen, only those enrolled in it. One
        // closure, so the class filter and the child search never reach a
        // child the person may not see.
        $children = fn ($s) => $this->scope->onStudents($s, $for)
            ->whereHas('enrollments', fn (Builder $e) => $e
                ->where('academic_session_id', $sessionId)
                ->when($class > 0, fn (Builder $e) => $e->where('school_class_id', $class))
                ->when($section > 0, fn (Builder $e) => $e->where('section_id', $section)));

        $father = $this->catalogue->find('relationship', 'FATHER') ?? 0;
        $mother = $this->catalogue->find('relationship', 'MOTHER') ?? 0;

        return Guardian::query()
            ->whereNotNull('guardians.family_id')
            ->whereHas('family', fn (Builder $f) => $f->whereHas('students', $children))
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('guardians.name', 'like', "%{$term}%")
                ->orWhere('guardians.email', 'like', "%{$term}%")
                ->when(strlen($digits) >= 4, fn (Builder $q) => $q->orWhere('guardians.mobile', 'like', '%'.substr($digits, -10).'%'))
                ->orWhereHas('family', fn (Builder $f) => $f
                    ->where('code', 'like', "%{$term}%")
                    ->orWhereHas('students', fn ($s) => $children($s)->search($term)))))
            ->when($relationship !== '', fn (Builder $q) => $q->where('guardians.relationship_id', $this->catalogue->find('relationship', $relationship) ?? 0))
            ->when($status === 'none', fn (Builder $q) => $q->whereNull('guardians.user_id'))
            ->when($status === 'on', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->whereNull('blocked_at')))
            ->when($status === 'off', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->whereNotNull('blocked_at')))
            ->when($status === 'first', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('must_change_password', true)))
            // The Parent ID by its running number (SPH-PAR-00002 before
            // SPH-PAR-00010), as ParentList::sorted; a subquery rather than a
            // join, so the select and chunkById stay on guardians alone.
            ->orderByRaw("cast(substring_index((select families.code from families where families.id = guardians.family_id), '-', -1) as unsigned)")
            ->orderByRaw('(select families.code from families where families.id = guardians.family_id)')
            ->orderByRaw('case when guardians.relationship_id = ? then 0 when guardians.relationship_id = ? then 1 else 2 end', [$father, $mother])
            ->orderBy('guardians.id');
    }

    /**
     * The parents an action is for: the ticked ones, or (null) every one the
     * filters leave. Ticked ids are still held to the filters and to the
     * classes this person may see, so an id sent from the browser cannot
     * reach past them.
     *
     * @param  array{search?: string, class?: int|string, section?: int|string, relationship?: string, status?: string}  $filters
     * @param  list<int>|null  $ids
     * @return Builder<Guardian>
     */
    public function targets(array $filters, ?array $ids, User $for): Builder
    {
        return $this->query($filters, $for)->when($ids !== null, fn (Builder $q) => $q->whereIn('guardians.id', $ids === [] ? [0] : $ids));
    }

    /**
     * When each login was last used - the staff page's own answer.
     *
     * @param  list<int>  $userIds
     * @return array<int, Carbon>
     */
    public function lastSeen(array $userIds): array
    {
        return $this->staff->lastSeen($userIds);
    }

    /**
     * One change for every parent the query holds, each on their own: one
     * who cannot be changed is skipped with the reason, and never stops the
     * rest.
     *
     * @param  Builder<Guardian>  $targets
     * @return array{done: int, skipped: int, skips: list<array{name: string, code: string, reason: string}>}
     */
    public function apply(string $action, Builder $targets, User $actor): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new DomainRefusal(__('That is not something this page can do.'));
        }

        $result = ['done' => 0, 'skipped' => 0, 'skips' => []];

        // By id, so parents who drop out of the filter as they are changed
        // ("No login" -> made) are neither skipped over nor met twice.
        // reorder(): chunkById pages on the id alone; the Parent ID order
        // would otherwise come first and make the pages overlap.
        $targets->reorder()->with(['family', 'user.role', 'user.staff'])->chunkById(200, function ($parents) use ($action, $actor, &$result) {
            foreach ($parents as $guardian) {
                /** @var Guardian $guardian */
                $reason = $this->one($action, $guardian, $actor);

                if ($reason === null) {
                    $result['done']++;

                    continue;
                }

                $result['skipped']++;

                if (count($result['skips']) < self::NAMED_SKIPS) {
                    $code = (string) $guardian->family?->code;

                    $result['skips'][] = [
                        'name' => trim((string) $guardian->name) ?: $code,
                        'code' => $code,
                        'reason' => $reason,
                    ];
                }
            }
        }, 'guardians.id', 'id');

        return $result;
    }

    /** @return string|null why this parent was skipped, or null when done */
    private function one(string $action, Guardian $guardian, User $actor): ?string
    {
        if ($action === self::MAKE) {
            return $this->logins->makeDefaultLogin($guardian);
        }

        $user = $guardian->user;

        if ($user === null) {
            return __('Has no login. Use "Make logins" first.');
        }

        // A parent's login is a parent's; should one ever be a super admin's,
        // it is never changed from a list.
        if ($user->isSuperAdmin()) {
            return __('A super admin login is never changed here.');
        }

        // A member of staff's own login, linked to this parent record: turned
        // on, off or reset on Staff only, never from a parent list.
        if ($user->staff !== null) {
            return __('This is a staff login. Change it on Staff → Login access.');
        }

        try {
            switch ($action) {
                case self::TURN_ON:
                    if (! $user->isBlocked()) {
                        return __('Already on.');
                    }

                    $this->control->unblock($user);

                    return null;

                case self::TURN_OFF:
                    if ($user->is($actor)) {
                        return __('This is your own login. You cannot turn it off.');
                    }

                    if ($user->isBlocked()) {
                        return __('Already off.');
                    }

                    $this->control->block($user, __('Turned off on Parent logins.'), $actor);

                    return null;

                default: // RESET
                    if ($user->is($actor)) {
                        return __('This is your own login. Change your own password from your profile.');
                    }

                    $this->control->resetPassword($user, DefaultPassword::value());

                    return null;
            }
        } catch (DomainRefusal $e) {
            return $e->getMessage();
        }
    }
}
