<?php

namespace App\Http\Controllers\Api\V1\Games;

use App\Http\Controllers\Api\V1\Games\Concerns\ReadsGames;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Games\GameBooksRequest;
use App\Http\Requests\Api\Games\GameListRequest;
use App\Http\Resources\Games\GameBookResource;
use App\Http\Resources\Games\GameChapterResource;
use App\Http\Resources\Games\GameDetailResource;
use App\Http\Resources\Games\GameResource;
use App\Models\SmartClass\ElibraryClass;
use App\Services\SmartClass\GameCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Games on the app (docs/design/smart-class-games-plan.md 3.4, 9.4), read
 * only: the classes and "General books" that hold a playable game, their
 * books, chapters and topics with game counts, the games at one level, and
 * one game to play. Everything is GameCatalogue over GamesScope - a count
 * never promises a game the list will not show. A class, book or game that
 * is unknown, switched off, removed or not for this person is 404.
 */
class GameController extends Controller
{
    use ReadsGames;

    public function __construct(
        private readonly GameCatalogue $catalogue,
    ) {}

    /** GET /games/home - {classes: [{id, name}], has_general} */
    public function home(Request $request): JsonResponse
    {
        $user = $this->player($request);

        return response()->json(['data' => [
            'classes' => $this->catalogue->classes($user)
                ->map(fn (ElibraryClass $class) => ['id' => $class->id, 'name' => $class->name])
                ->values()
                ->all(),
            'has_general' => $this->catalogue->hasGeneral($user),
        ]]);
    }

    /** GET /games/books?class_id= | ?general=1 */
    public function books(GameBooksRequest $request): AnonymousResourceCollection
    {
        $user = $this->player($request);

        if ($request->wantsGeneral()) {
            return GameBookResource::collection($this->catalogue->generalBooks($user));
        }

        $class = $this->catalogue->readableClass((int) $request->classId());

        return GameBookResource::collection($this->catalogue->classBooks($user, $class->id));
    }

    /** GET /games/books/{subject}/chapters - chapters holding a game, with their topics. */
    public function chapters(Request $request, int $subject): AnonymousResourceCollection
    {
        $user = $this->player($request);

        return GameChapterResource::collection(
            $this->catalogue->chapters($user, $this->catalogue->book($subject)),
        );
    }

    /** GET /games?subject_id=&chapter_id=&topic_id= - the games at exactly that level. */
    public function index(GameListRequest $request): AnonymousResourceCollection
    {
        $user = $this->player($request);
        $subject = $this->catalogue->book($request->subjectId());

        return GameResource::collection(
            $this->catalogue->games($user, $subject->id, $request->chapterId(), $request->topicId()),
        );
    }

    /** GET /games/{game} - one game to play, with the school's name and logo. */
    public function show(Request $request, int $game): GameDetailResource
    {
        return new GameDetailResource($this->catalogue->playableGame($this->player($request), $game));
    }
}
