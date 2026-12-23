<?php

namespace App\Support\Access;

use App\Models\Library\Library;
use App\Models\Library\LibraryClass;
use App\Models\Library\LibraryStaff;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * Which libraries a login works in (LIBRARY_PLAN.md §3).
 *
 * The audience is the library desk. A librarian sees only the libraries
 * they are listed against on Library setup (library_staff, through their
 * staff record) - the primary librarian never reads or changes the senior
 * library's books, members or entries. Whoever may set the libraries up
 * (`library.setup`: admin and principal, and super admin always) sees every
 * library.
 *
 * Only active libraries are offered: a library switched off on Library setup
 * drops off the counter at once. Library setup itself lists every library,
 * active or not, and does not ask this class.
 *
 * `current()` is the library chosen on the switcher at the top of each
 * library page (Livewire\Library\LibrarySwitcher), kept in the session, and
 * the first allowed library until somebody chooses. Kept apart from
 * TeachingScope and ParentScope: one audience, one class.
 */
class LibraryScope
{
    /** Where the chosen library is kept. */
    public const SESSION_KEY = 'library.current';

    /** The ability that sees every library. */
    public const ALL = 'library.setup';

    /** @var array<int, Collection<int, Library>> user id => their libraries */
    private array $libraries = [];

    public function forget(): void
    {
        $this->libraries = [];
    }

    /** Whether this login sees every library. */
    public function seesAll(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && Abilities::allows($user, self::ALL);
    }

    /**
     * The active libraries this login works in, in setup order.
     *
     * @return Collection<int, Library>
     */
    public function libraries(?User $user = null): Collection
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return collect();
        }

        return $this->libraries[$user->id] ??= $this->load($user);
    }

    /** @return list<int> */
    public function ids(?User $user = null): array
    {
        return $this->libraries($user)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function allows(Library $library, ?User $user = null): bool
    {
        return in_array($library->id, $this->ids($user), true);
    }

    /** A 403 unless this login works in the library. */
    public function authorize(Library $library, ?User $user = null): void
    {
        if (! $this->allows($library, $user)) {
            throw new AuthorizationException(__('You do not work in :library.', ['library' => $library->name]));
        }
    }

    /** Whether the switcher has anything to switch between. */
    public function hasSeveral(?User $user = null): bool
    {
        return $this->libraries($user)->count() > 1;
    }

    /**
     * The library this login is working in now: the one chosen on the
     * switcher if it is still theirs, otherwise the first. Null only when
     * they have none.
     */
    public function current(?User $user = null): ?Library
    {
        $libraries = $this->libraries($user);
        $chosen = session(self::SESSION_KEY);

        return ($chosen !== null ? $libraries->firstWhere('id', (int) $chosen) : null) ?? $libraries->first();
    }

    /** Work in this library from now on, for this login only. */
    public function choose(Library $library, ?User $user = null): void
    {
        $this->authorize($library, $user);

        session([self::SESSION_KEY => $library->id]);
    }

    /**
     * Rows of the libraries this login works in - books, copies, members,
     * issues: anything with a `library_id`.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>|Relation<TModel, *, *>  $query
     * @return Builder<TModel>|Relation<TModel, *, *>
     */
    public function onLibraries(Builder|Relation $query, ?User $user = null, string $column = 'library_id'): Builder|Relation
    {
        return $query->whereIn($query->getModel()->qualifyColumn($column), $this->ids($user) ?: [0]);
    }

    /**
     * The active libraries that lend to any of these classes, in setup
     * order. For a reader who is not at the library desk - a class teacher
     * reading their class's late books - whose libraries follow from their
     * classes (TeachingScope::classTeacherSections), not from Library setup.
     *
     * @param  list<int>  $classIds
     * @return Collection<int, Library>
     */
    public function forClasses(array $classIds): Collection
    {
        if ($classIds === []) {
            return collect();
        }

        return Library::query()
            ->where('is_active', true)
            ->whereIn('id', LibraryClass::query()->whereIn('school_class_id', $classIds)->select('library_id'))
            ->ordered()
            ->get();
    }

    /** @return Collection<int, Library> */
    private function load(User $user): Collection
    {
        $query = Library::query()->where('is_active', true)->ordered();

        if ($this->seesAll($user)) {
            return $query->get();
        }

        $staffId = $user->staff?->id;

        if ($staffId === null) {
            return collect();
        }

        return $query
            ->whereIn('id', LibraryStaff::query()->where('staff_id', $staffId)->select('library_id'))
            ->get();
    }
}
