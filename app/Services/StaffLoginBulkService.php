<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Support\Auth\DefaultPassword;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Staff -> Staff logins: every member of staff's login on one page, and the
 * same change made to many at once - turn on, turn off, make, reset the
 * password (ADR-002: the screen is thin and comes here).
 *
 * Nothing here re-implements a login rule. Turning off is
 * LoginControlService::block (which ends the website sessions and the phone
 * tokens too), turning on is unblock, a reset is resetPassword, and making a
 * login is StaffLoginService::makeDefaultLogin - the very path adding a
 * member of staff takes. This only walks the people and counts.
 *
 * Super admin logins are never on this page and never changed by it:
 * somebody must always be able to get back in.
 */
class StaffLoginBulkService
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
        private readonly StaffLoginService $logins,
        private readonly LoginControlService $control,
        private readonly LookupCatalogue $catalogue,
    ) {}

    /**
     * Every member of staff the filters leave, super admins left out, in the
     * order a staff room reads names (surname first).
     *
     * @param  array{search?: string, department?: string, role?: string, status?: string}  $filters
     * @return Builder<Staff>
     */
    public function query(array $filters): Builder
    {
        $superAdmin = Role::query()->where('code', 'super_admin')->pluck('id')->all();
        $department = (string) ($filters['department'] ?? '');
        $role = (string) ($filters['role'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $search = trim((string) ($filters['search'] ?? ''));

        return Staff::query()
            // Name, employee code, mobile - or the email the person logs in with.
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $inner) => $inner
                ->search($search)
                ->orWhereHas('user', fn (Builder $u) => $u->where('email', 'like', "%{$search}%"))))
            ->where(fn (Builder $q) => $q->whereNull('staff.role_id')->orWhereNotIn('staff.role_id', $superAdmin ?: [0]))
            ->whereDoesntHave('user', fn (Builder $q) => $q->whereIn('role_id', $superAdmin ?: [0]))
            ->when($department !== '', fn (Builder $q) => $q->where('staff.department_id', $this->catalogue->id('department', $department)))
            ->when($role !== '', fn (Builder $q) => $q->where('staff.role_id', (int) $role))
            ->when($status === 'none', fn (Builder $q) => $q->whereNull('staff.user_id'))
            ->when($status === 'on', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->whereNull('blocked_at')))
            ->when($status === 'off', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->whereNotNull('blocked_at')))
            ->when($status === 'first', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $u->where('must_change_password', true)))
            ->orderBy('staff.last_name')
            ->orderBy('staff.first_name')
            ->orderBy('staff.id');
    }

    /**
     * The people an action is for: the ticked ones, or (null) every one the
     * filters leave. Ticked ids are still held to the filters and the
     * super-admin rule, so an id sent from the browser cannot reach past them.
     *
     * @param  array{search?: string, department?: string, role?: string, status?: string}  $filters
     * @param  list<int>|null  $ids
     * @return Builder<Staff>
     */
    public function targets(array $filters, ?array $ids): Builder
    {
        return $this->query($filters)->when($ids !== null, fn (Builder $q) => $q->whereIn('staff.id', $ids === [] ? [0] : $ids));
    }

    /**
     * When each login was last used, from what is recorded: website sessions
     * still on file and phone app tokens. Null for one never seen.
     *
     * @param  list<int>  $userIds
     * @return array<int, Carbon>
     */
    public function lastSeen(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $seen = [];

        if (config('session.driver') === 'database') {
            $rows = DB::table(config('session.table', 'sessions'))
                ->whereIn('user_id', $userIds)
                ->groupBy('user_id')
                ->selectRaw('user_id, MAX(last_activity) AS last_activity')
                ->get();

            foreach ($rows as $row) {
                $seen[(int) $row->user_id] = Carbon::createFromTimestamp((int) $row->last_activity);
            }
        }

        $tokens = DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->whereIn('tokenable_id', $userIds)
            ->whereNotNull('last_used_at')
            ->groupBy('tokenable_id')
            ->selectRaw('tokenable_id, MAX(last_used_at) AS last_used_at')
            ->get();

        foreach ($tokens as $row) {
            $at = Carbon::parse((string) $row->last_used_at);
            $id = (int) $row->tokenable_id;

            if (! isset($seen[$id]) || $at->greaterThan($seen[$id])) {
                $seen[$id] = $at;
            }
        }

        return $seen;
    }

    /**
     * One change for everybody the query holds, each person on their own: one
     * who cannot be changed is skipped with the reason, and never stops the
     * rest.
     *
     * @param  Builder<Staff>  $targets
     * @return array{done: int, skipped: int, skips: list<array{name: string, code: string, reason: string}>}
     */
    public function apply(string $action, Builder $targets, User $actor): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new DomainRefusal(__('That is not something this page can do.'));
        }

        $result = ['done' => 0, 'skipped' => 0, 'skips' => []];

        // By id, so people who drop out of the filter as they are changed
        // ("No login" -> made) are neither skipped over nor met twice.
        // reorder(): chunkById pages on the id alone; the name order would
        // otherwise come first and make the pages overlap.
        $targets->reorder()->with('user.role')->chunkById(200, function ($people) use ($action, $actor, &$result) {
            foreach ($people as $person) {
                /** @var Staff $person */
                $reason = $this->one($action, $person, $actor);

                if ($reason === null) {
                    $result['done']++;

                    continue;
                }

                $result['skipped']++;

                if (count($result['skips']) < self::NAMED_SKIPS) {
                    $result['skips'][] = [
                        'name' => $person->fullName() ?: (string) $person->employee_code,
                        'code' => (string) $person->employee_code,
                        'reason' => $reason,
                    ];
                }
            }
        }, 'staff.id', 'id');

        return $result;
    }

    /** @return string|null why this person was skipped, or null when done */
    private function one(string $action, Staff $person, User $actor): ?string
    {
        if ($action === self::MAKE) {
            return $this->logins->makeDefaultLogin($person);
        }

        $user = $person->user;

        if ($user === null) {
            return __('Has no login. Use "Make logins" first.');
        }

        // Never through here, whatever the query let in.
        if ($user->isSuperAdmin()) {
            return __('A super admin login is never changed here.');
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

                    $this->control->block($user, __('Turned off on Staff logins.'), $actor);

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
