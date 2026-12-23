<?php

namespace App\Support\SmartClass;

use App\Models\User;
use App\Support\Access\ElibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who is told about new Smart class content (docs/design/smart-class-
 * elibrary-plan.md 3.3, 10A.2) - read from the main database, and always
 * checked through ElibraryScope, so "who is told" can never be wider than
 * "who can open it".
 *
 * Since 2026-11-16 (plan 3.3) nobody is kept to a class: a new PDF, of a
 * class subject or a general subject, goes to everyone the E-library is open
 * to (licence + reading ability). The PDF's "who can read it" ticks then
 * decide staff / parents / students - the caller groups these logins by
 * ElibraryScope::tickColumn() and keeps only the PDFs ticked for each group.
 *
 * A blocked login is never told. The list is of logins, so a parent with two
 * children comes back once.
 */
class SmartClassAudience
{
    public function __construct(
        private readonly ElibraryScope $scope,
    ) {}

    /**
     * The logins the E-library is open to, with the role, staff and guardian
     * rows ElibraryScope reads already loaded.
     *
     * @param  list<int>  $except  logins left out - the uploaders
     * @return Collection<int, User>
     */
    public function readers(array $except = []): Collection
    {
        return User::query()
            ->with(['role', 'staff', 'guardian'])
            ->whereNull('blocked_at')
            ->when($except !== [], fn (Builder $q) => $q->whereKeyNot($except))
            ->get()
            ->filter(fn (User $user) => $this->scope->canReadAny($user))
            ->values();
    }
}
