<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\User;
use App\Models\UserAbility;
use App\Support\Access\Abilities;
use App\Support\Access\PhoneTokens;
use App\Support\Access\RoleAbilities;
use App\Support\Auth\DefaultPassword;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What the office can do to a login short of deleting it: block it, say
 * where it may be used from, give or take away pages for this one person,
 * and see and end the places it is signed in.
 *
 * Every refusal is enforced where the door is, not only on this screen:
 * LoginRequest and the API's AuthController refuse the sign-in, the
 * EnsureLoginAllowed middleware ends a website session already open, and a
 * phone's tokens are deleted here - a token is the only thing the app holds.
 */
class LoginControlService
{
    public function __construct(
        private readonly RoleAbilities $registry,
        private readonly DeviceService $devices,
        private readonly PhoneTokens $phones,
    ) {}

    // ------------------------------------------------------------ password

    /** Twelve characters, no look-alikes, for reading out over the phone. */
    public function suggestPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

        return collect(range(1, 12))->map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('');
    }

    /** A new password. Every phone signed in with the old one is signed out. */
    public function resetPassword(User $user, string $password): User
    {
        $user->forceFill([
            'password' => Hash::make($password),
            'remember_token' => Str::random(60),
            // The shared first password is only ever a first key: whoever
            // is given it chooses their own at the next sign-in.
            'must_change_password' => DefaultPassword::is($password),
        ])->save();
        $this->signOutApp($user);

        return $user;
    }

    // ------------------------------------------------------------ blocking

    public function block(User $user, ?string $reason, User $actor): void
    {
        $this->assertNotSelf($user, $actor, __('You cannot block your own login.'));

        if ($user->role?->isSuperAdmin()) {
            throw new DomainRefusal(__('A super admin login cannot be blocked, so somebody can always get back in.'));
        }

        $user->forceFill([
            'blocked_at' => now(),
            'blocked_reason' => trim((string) $reason) ?: null,
            'blocked_by' => $actor->id,
        ])->save();

        $this->signOutEverywhere($user);
    }

    public function unblock(User $user): void
    {
        $user->forceFill(['blocked_at' => null, 'blocked_reason' => null, 'blocked_by' => null])->save();
    }

    // --------------------------------------------------------- where from

    /** Website and phone app, separately. Turning one off ends it there at once. */
    public function setChannels(User $user, bool $web, bool $app, User $actor): void
    {
        if (! $web && $user->is($actor)) {
            throw new DomainRefusal(__('You cannot turn off School ERP sign-in for your own login - you are using it.'));
        }

        $user->forceFill(['web_access' => $web, 'app_access' => $app])->save();

        if (! $web) {
            $this->endWebSessions($user);
        }

        if (! $app) {
            $this->signOutApp($user);
        }
    }

    // --------------------------------------------------- this person's pages

    /**
     * Give this person one page or action, or take it away, on top of their
     * role. A choice that agrees with the role is not kept - the person simply
     * follows the role again for it.
     */
    public function setAbility(User $user, string $ability, bool $granted, User $actor): void
    {
        $this->assertNotSelf($user, $actor, __('You cannot change your own pages. Another admin or the super admin can.'));

        if (! in_array($ability, Abilities::all(), true) || in_array($ability, Abilities::ALWAYS, true)) {
            throw new DomainRefusal(__('That is not a page or action that can be changed.'));
        }

        if ($user->role?->isSuperAdmin()) {
            throw new DomainRefusal(__('Super admin always has every page and action.'));
        }

        // A parent's app screens are for a parent's login only (Abilities::PARENT_APP).
        if (in_array($ability, Abilities::PARENT_APP, true) && ! $user->role?->isForParents()) {
            throw new DomainRefusal(__('That is for the parents’ role only.'));
        }

        // System is handed out by super admin and whoever holds Abilities::SYSTEM_GRANT.
        if (Abilities::isSystemTick($ability) && ! Abilities::managesSystem($actor)) {
            throw new DomainRefusal(__('Only somebody allowed to give System permissions can change System pages.'));
        }

        // Staff chat is never a parent's (Abilities::STAFF_ONLY).
        if ($granted && Abilities::isStaffOnly($ability) && in_array($user->role?->scope, ['parent', 'student'], true)) {
            throw new DomainRefusal(__('Chat is for staff only.'));
        }

        $fromRole = $user->role && in_array($ability, $this->registry->forRole($user->role), true);

        $granted === $fromRole
            ? UserAbility::query()->where('user_id', $user->id)->where('ability', $ability)->delete()
            : UserAbility::query()->updateOrCreate(['user_id' => $user->id, 'ability' => $ability], ['granted' => $granted]);

        $this->registry->forget();

        // A phone's token carries what the person had when they signed in; a
        // page taken away has to leave the phone too. A page given is written
        // onto the token where it is, so the phone needs no new sign-in.
        if (! $granted) {
            $this->signOutApp($user);
        } else {
            $this->phones->refresh([$user->id]);
        }
    }

    /** Back to exactly the role. */
    public function resetAbilities(User $user, User $actor): void
    {
        $this->assertNotSelf($user, $actor, __('You cannot change your own pages. Another admin or the super admin can.'));

        $hadExtra = UserAbility::query()->where('user_id', $user->id)->where('granted', true)->exists();

        UserAbility::query()->where('user_id', $user->id)->delete();
        $this->registry->forget();

        // Dropping an extra page is taking it away, so it leaves the phone too.
        if ($hadExtra) {
            $this->signOutApp($user);
        } else {
            // Only pages that had been taken away come back: give them.
            $this->phones->refresh([$user->id]);
        }
    }

    // --------------------------------------------------------- sign-ins

    /**
     * Where this login is signed in right now: website sessions (browsers)
     * and phone app tokens, most recently used first.
     *
     * @return Collection<int, array{kind: string, id: string, device: string, where: ?string, last_seen: ?Carbon, since: ?Carbon, current: bool}>
     */
    public function signIns(User $user, ?string $currentSessionId = null): Collection
    {
        $web = config('session.driver') === 'database'
            ? DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->orderByDesc('last_activity')
                ->get()
                ->map(fn ($row) => [
                    'kind' => 'web',
                    'id' => $row->id,
                    'device' => $this->describeBrowser((string) $row->user_agent),
                    'where' => $row->ip_address,
                    'last_seen' => Carbon::createFromTimestamp($row->last_activity),
                    'since' => null,
                    'current' => $row->id === $currentSessionId,
                ])
            : collect();

        $app = $user->tokens()->latest('last_used_at')->get()
            ->map(fn (PersonalAccessToken $token) => [
                'kind' => 'app',
                'id' => (string) $token->id,
                'device' => $token->name ?: __('Phone app'),
                'where' => null,
                'last_seen' => $token->last_used_at,
                'since' => $token->created_at,
                'current' => false,
            ]);

        return $web->concat($app)
            ->sortByDesc(fn (array $s) => $s['last_seen']?->getTimestamp() ?? 0)
            ->values();
    }

    public function endSignIn(User $user, string $kind, string $id, ?string $currentSessionId = null): void
    {
        if ($kind === 'web') {
            if ($id === $currentSessionId) {
                throw new DomainRefusal(__('That is this browser. Use Sign out in the menu instead.'));
            }

            $this->endSessions(DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->where('id', $id));
            // "Remember me" would otherwise sign that browser straight back in.
            $user->forceFill(['remember_token' => Str::random(60)])->save();

            return;
        }

        $user->tokens()->whereKey($id)->delete();
    }

    /** Every browser and every phone, except the one doing it when it is your own. */
    public function signOutEverywhere(User $user, ?string $keepSessionId = null): void
    {
        $this->endWebSessions($user, $keepSessionId);
        $this->signOutApp($user);
    }

    /**
     * Every phone app sign-in of this login ends: its tokens, and the phones
     * registered for its push notifications - a phone that can no longer use
     * the account must not keep getting its notifications.
     */
    private function signOutApp(User $user): void
    {
        $user->tokens()->delete();
        $this->devices->forgetAll($user);
    }

    private function endWebSessions(User $user, ?string $keepSessionId = null): void
    {
        if (config('session.driver') === 'database') {
            $this->endSessions(DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId)));
        }

        // "Remember me" would otherwise sign them straight back in.
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }

    /**
     * Deletes the stored sessions and remembers each id as ended, for as long
     * as a session can live. Deleting alone is not enough: a page of theirs
     * still loading when the office presses Sign out writes its session back.
     * EnsureLoginAllowed signs out any request that carries an ended id.
     */
    private function endSessions(Builder $sessions): void
    {
        $minutes = (int) config('session.lifetime', 120);

        foreach ($sessions->pluck('id') as $id) {
            Cache::put(self::endedKey((string) $id), true, now()->addMinutes($minutes));
        }

        $sessions->delete();
    }

    /** Was this website session ended from Login access? */
    public static function sessionEnded(string $sessionId): bool
    {
        return Cache::has(self::endedKey($sessionId));
    }

    public static function forgetEndedSession(string $sessionId): void
    {
        Cache::forget(self::endedKey($sessionId));
    }

    private static function endedKey(string $sessionId): string
    {
        return 'login-control:ended-session:'.$sessionId;
    }

    /** "Chrome on Windows" from a user-agent string - enough to recognise a device. */
    private function describeBrowser(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => __('A browser'),
        };

        $os = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? __(':browser on :os', ['browser' => $browser, 'os' => $os]) : $browser;
    }

    private function assertNotSelf(User $user, User $actor, string $message): void
    {
        if ($user->is($actor)) {
            throw new DomainRefusal($message);
        }
    }

    /**
     * A person changed their own password (My profile): every other browser
     * and every other phone is signed out; the one they did it from stays -
     * this website session, or this phone's token.
     */
    public function signOutOthers(User $user, ?string $keepSessionId = null, ?int $keepTokenId = null): void
    {
        $this->endWebSessions($user, $keepSessionId);
        $user->tokens()->when($keepTokenId, fn ($q) => $q->whereKeyNot($keepTokenId))->delete();
    }
}
