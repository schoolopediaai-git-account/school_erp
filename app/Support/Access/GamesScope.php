<?php

namespace App\Support\Access;

use App\Models\SmartClass\Game;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may play and who may manage Smart class games
 * (docs/design/smart-class-games-plan.md 7 Q1, Q9, 7a, 9.2). The same rules
 * as the E-library's, but its own: Games is a separate module (plan 7a), so
 * nothing here asks an E-library ability, the E-library's scope or its
 * licence code - a games-only role, and a school with smart_elibrary off
 * and smart_games on, still manage and play games.
 *
 *  - The licence and the ability come first. Staff and students play with
 *    `games.view`, a parent with `games.child`. A module switched off on the
 *    License Admin has already taken these out of the person's abilities
 *    (RoleAbilities), so nothing here checks the licence again.
 *  - Games use the E-library tree (E-library classes -> books -> chapters ->
 *    topics), and nobody is kept to a class.
 *  - The game's "who can play it" ticks decide: for_staff, for_parents,
 *    for_students.
 *  - A player sees only what is switched on: the game, its book, the book's
 *    E-library class, and its chapter and topic if it has them.
 *  - Managing is the ability alone, staff only: `games.manage` for games on
 *    class books, `games.general` for games on general books (owner, Q9).
 *    Whoever may manage a game may open it whatever its ticks (canManageGame).
 *
 * Every Games screen, the API, the preview and the "new game" notification
 * ask here, so "who can play it" and "who is told" never differ.
 */
class GamesScope
{
    public const STAFF = 'staff';

    public const PARENT = 'parent';

    public const STUDENT = 'student';

    public function __construct(
        private readonly ParentScope $parents,
    ) {}

    /**
     * Who the person plays as: staff, a parent or a student. A member of
     * staff who is also a parent at the school plays as staff (ParentScope).
     */
    public function audience(?User $user): ?string
    {
        $scope = $user?->role?->scope;

        return match (true) {
            $user === null || $scope === null => null,
            $scope === 'student' => self::STUDENT,
            $scope === 'parent' || $this->parents->isParent($user) => self::PARENT,
            default => self::STAFF,
        };
    }

    /** The ability that opens Games for this person. */
    public function readAbility(?User $user): ?string
    {
        return match ($this->audience($user)) {
            self::PARENT => Abilities::CHILD_GAMES,
            self::STAFF, self::STUDENT => 'games.view',
            default => null,
        };
    }

    /** Whether Games is open to this person at all (licence + ability). */
    public function canReadAny(?User $user): bool
    {
        $ability = $this->readAbility($user);

        return $ability !== null && Abilities::allows($user, $ability);
    }

    /** Games on class books, in every E-library class. */
    public function canManageClassBooks(User $user): bool
    {
        return $this->audience($user) === self::STAFF && Abilities::allows($user, 'games.manage');
    }

    /** Games on general books. */
    public function canManageGeneral(User $user): bool
    {
        return $this->audience($user) === self::STAFF && Abilities::allows($user, 'games.general');
    }

    /** Either kind - whether Manage Games opens at all. */
    public function canManageAny(User $user): bool
    {
        return $this->canManageClassBooks($user) || $this->canManageGeneral($user);
    }

    /** Whether this person may change or remove a game - and so open it, whatever its ticks. */
    public function canManageGame(User $user, Game $game): bool
    {
        return $game->isGeneral()
            ? $this->canManageGeneral($user)
            : $this->canManageClassBooks($user);
    }

    /**
     * Whether this person may play this game: the ability, the "who can play
     * it" tick, and the game with everything above it switched on.
     */
    public function canRead(User $user, Game $game): bool
    {
        if ($game->trashed() || ! $this->canReadAny($user)) {
            return false;
        }

        $tick = $this->tickColumn($user);

        if ($tick === null || ! (bool) $game->getAttribute($tick)) {
            return false;
        }

        return Game::query()->active()->whereKey($game->id)->exists();
    }

    /**
     * Narrow a query on sc_games to the games this person may play - the
     * same rules as canRead(), in SQL.
     *
     * @param  Builder<Game>  $query
     * @return Builder<Game>
     */
    public function readableGames(Builder $query, User $user): Builder
    {
        $tick = $this->tickColumn($user);

        if ($tick === null || ! $this->canReadAny($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->active()->where('sc_games.'.$tick, true);
    }

    /** The "who can play it" column for this person, or null for nobody. */
    public function tickColumn(?User $user): ?string
    {
        return match ($this->audience($user)) {
            self::STAFF => 'for_staff',
            self::PARENT => 'for_parents',
            self::STUDENT => 'for_students',
            default => null,
        };
    }
}
