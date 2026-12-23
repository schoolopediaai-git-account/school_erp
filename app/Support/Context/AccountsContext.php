<?php

namespace App\Support\Context;

use App\Exceptions\DomainRefusal;
use App\Models\Accounts\AccountCompany;
use App\Models\Lookup;
use App\Models\User;
use App\Support\Access\Abilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The accounts company whose books are being read or written (accounts
 * multi-company contract §3) - the company counterpart of SchoolContext.
 *
 * Resolution order:
 *   1. the top of the forCompany() stack - posters, commands, cancel/alter;
 *   2. only after followUser() (Accounts screens and routes): the company the
 *      signed-in user last opened, while they may still open it and it is
 *      active;
 *   3. the school's default company (made the first time it is asked for).
 *
 * Outside Accounts screens nothing calls followUser(), so fees, payroll,
 * store, dashboard and API run on the default company unless they pass a
 * company explicitly with forCompany().
 *
 * Who may open which company: super admin and admin always every active
 * company; anyone else the companies ticked for them (account_company_user).
 * A school with a single active company needs no ticks - everyone who can
 * open Accounts has it.
 */
class AccountsContext
{
    /** @var list<int> */
    private array $stack = [];

    private bool $following = false;

    /** @var array<int, int> school id => default company id */
    private array $defaults = [];

    /** @var array<int, list<int>> school id => every company id (removed ones left out) */
    private array $all = [];

    /** @var array<string, int|null> "school:user" => the company the user follows */
    private array $followed = [];

    public function __construct(private readonly SchoolContext $schools) {}

    /** The current company. Never null once a school exists. */
    public function companyId(): int
    {
        return $this->companyIdOrNull()
            ?? throw new DomainRefusal(__('Set the school up first: Accounts needs a school to keep its books for.'));
    }

    /** companyId(), or null while there is no school at all (fresh install, migrations). */
    public function companyIdOrNull(): ?int
    {
        if ($this->stack !== []) {
            return $this->stack[array_key_last($this->stack)];
        }

        $schoolId = $this->schools->schoolId();
        if ($schoolId === null) {
            return null;
        }

        if ($this->following && ($followed = $this->followedCompanyId($schoolId)) !== null) {
            return $followed;
        }

        return $this->defaultFor($schoolId);
    }

    public function company(): AccountCompany
    {
        // scope-exempt: the id came from this context, which only hands out this school's companies.
        return AccountCompany::query()->withoutGlobalScopes()->findOrFail($this->companyId());
    }

    public function defaultCompanyId(): int
    {
        $schoolId = $this->schools->schoolId()
            ?? throw new DomainRefusal(__('Set the school up first: Accounts needs a school to keep its books for.'));

        return $this->defaultFor($schoolId);
    }

    /**
     * Run $fn with $companyId as the current company, and put the previous
     * one back afterwards - also when $fn throws. Calls nest.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function forCompany(int $companyId, callable $fn): mixed
    {
        $schoolId = $this->schools->schoolId();

        if ($schoolId !== null && ! in_array($companyId, $this->schoolCompanyIds($schoolId), true)) {
            // A company made since this request read the list.
            unset($this->all[$schoolId]);
        }

        if ($schoolId !== null && ! in_array($companyId, $this->schoolCompanyIds($schoolId), true)) {
            throw new DomainRefusal(__('That accounts company is not one of this school’s.'));
        }

        $this->stack[] = $companyId;

        try {
            return $fn();
        } finally {
            array_pop($this->stack);
        }
    }

    /**
     * Accounts screens and routes call this: from now on, in this request,
     * the signed-in user's own company (users.account_company_id) is the
     * current one, while they may open it.
     */
    public function followUser(): void
    {
        $this->following = true;
    }

    public function isFollowingUser(): bool
    {
        return $this->following;
    }

    /**
     * The user opens another company in Accounts. Remembered on their own row
     * (users.account_company_id); nobody else's view moves.
     *
     * @throws DomainRefusal when the user may not open it
     */
    public function switchTo(User $user, int $companyId): void
    {
        if (! $this->canAccess($companyId, $user)) {
            throw new DomainRefusal(__('You cannot open the books of that company. Ask the admin to give you access.'));
        }

        $user->forceFill(['account_company_id' => $companyId])->save();

        $this->followed = [];
    }

    /**
     * The companies this user may open, default first, then in their order.
     * Super admin and admin: every active company; others: the ones ticked
     * for them (every active company while the school has only one).
     *
     * @return Collection<int, AccountCompany>
     */
    public function allowedCompanies(?User $user = null): Collection
    {
        $user ??= auth()->user();
        $companies = AccountCompany::query()->active()
            ->orderByDesc('is_default')->orderBy('sort_order')->orderBy('name')
            ->get();

        if (! $user instanceof User || $this->seesAll($user) || $companies->count() <= 1) {
            return $companies->values();
        }

        $ticked = $user->accountCompanyIds();

        return $companies->filter(fn (AccountCompany $c) => in_array($c->id, $ticked, true))->values();
    }

    public function canAccess(int $companyId, ?User $user = null): bool
    {
        return $this->allowedCompanies($user)->contains('id', $companyId);
    }

    /** Forget what this request remembered - after a company is added or changed, and in tests. */
    public function forget(): void
    {
        $this->defaults = [];
        $this->all = [];
        $this->followed = [];
        $this->following = false;
    }

    private function seesAll(User $user): bool
    {
        return Abilities::seesEveryCompany($user);
    }

    /**
     * The user's saved company while they may open it; otherwise the default
     * company when they may open that, otherwise the first one they may.
     * Null: none of them - the default company is used, and the screen itself
     * refuses (canAccess).
     */
    private function followedCompanyId(int $schoolId): ?int
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }

        $key = $schoolId.':'.$user->id;
        if (array_key_exists($key, $this->followed)) {
            return $this->followed[$key];
        }

        $allowed = $this->allowedCompanies($user)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $saved = $user->account_company_id !== null ? (int) $user->account_company_id : null;
        $default = $this->defaultFor($schoolId);

        return $this->followed[$key] = match (true) {
            $saved !== null && in_array($saved, $allowed, true) => $saved,
            in_array($default, $allowed, true) => $default,
            default => $allowed[0] ?? null,
        };
    }

    /** The school's default company, made from the school's own details the first time. */
    private function defaultFor(int $schoolId): int
    {
        if (isset($this->defaults[$schoolId])) {
            return $this->defaults[$schoolId];
        }

        $id = $this->companyQuery($schoolId)->where('is_default', true)->value('id')
            ?? $this->companyQuery($schoolId)->orderBy('sort_order')->orderBy('id')->value('id')
            ?? $this->makeDefault($schoolId);

        return $this->defaults[$schoolId] = (int) $id;
    }

    /** A school with no company yet (a fresh install, a test): its default one, named after it. */
    private function makeDefault(int $schoolId): int
    {
        $school = $this->schools->school();
        $school = $school !== null && $school->id === $schoolId ? $school : null;
        $name = trim((string) ($school->name ?? ''));
        $name = mb_substr($name !== '' ? $name : 'School', 0, 150);
        $code = trim((string) ($school->code ?? ''));

        // scope-exempt: made for the school named here, before any scope can resolve.
        $company = AccountCompany::query()->withoutGlobalScopes()->create([
            'school_id' => $schoolId,
            'name' => $name,
            'short_name' => mb_substr($code !== '' ? $code : $name, 0, 30),
            'kind_id' => Lookup::query()->where('school_id', 0)->where('type', 'account_company_kind')->where('code', 'SCHOOL')->value('id'),
            'is_default' => true,
            'address' => isset($school->address) ? mb_substr((string) $school->address, 0, 500) : null,
            'phone' => isset($school->phone) ? mb_substr((string) $school->phone, 0, 30) : null,
            'email' => isset($school->email) ? mb_substr((string) $school->email, 0, 150) : null,
            'is_active' => true,
            'sort_order' => 10,
        ]);

        unset($this->all[$schoolId]);

        return $company->id;
    }

    /** @return list<int> */
    private function schoolCompanyIds(int $schoolId): array
    {
        if (! isset($this->all[$schoolId]) || $this->all[$schoolId] === []) {
            $this->defaultFor($schoolId);
            $this->all[$schoolId] = array_map('intval', $this->companyQuery($schoolId)->pluck('id')->all());
        }

        return $this->all[$schoolId];
    }

    /** @return Builder<AccountCompany> */
    private function companyQuery(int $schoolId): Builder
    {
        // scope-exempt: the school is named in the where(); this runs inside other models' scopes.
        return AccountCompany::query()->withoutGlobalScopes()->where('school_id', $schoolId)->whereNull('deleted_at');
    }
}
