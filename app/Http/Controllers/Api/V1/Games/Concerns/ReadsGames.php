<?php

namespace App\Http\Controllers\Api\V1\Games\Concerns;

use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\SmartClass\GameCatalogue;
use App\Support\Access\GamesScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

/**
 * The player behind a Games call (docs/design/smart-class-games-plan.md
 * 9.4). The route has already let the token through (licence, then
 * games.view or games.child); this asks the role too - a token may predate
 * the tick being taken away - and the right one for the person: games.child
 * for a parent, games.view for staff and students. Without it
 * `403 missing_ability`.
 */
trait ReadsGames
{
    protected function player(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        $scope = app(GamesScope::class);
        $ability = $scope->readAbility($user);

        if ($ability === null || ! $scope->canReadAny($user) || ! $user->tokenCan($ability)) {
            throw new MissingAbilityException([$ability ?? 'games.view']);
        }

        return $user;
    }

    /**
     * A switched-on book (and class) that holds at least one game this
     * person may play; not found otherwise - one they may not reach answers
     * the same as one that never existed.
     *
     * @throws ModelNotFoundException
     */
    protected function playableBook(User $user, int $subjectId): Subject
    {
        $subject = app(GameCatalogue::class)->book($subjectId);

        $hasGame = app(GamesScope::class)->readableGames(Game::query(), $user)
            ->where('sc_games.subject_id', $subject->id)
            ->exists();

        if (! $hasGame) {
            throw (new ModelNotFoundException)->setModel(Subject::class, [$subjectId]);
        }

        return $subject;
    }
}
