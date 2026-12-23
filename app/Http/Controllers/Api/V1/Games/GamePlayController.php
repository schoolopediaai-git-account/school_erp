<?php

namespace App\Http\Controllers\Api\V1\Games;

use App\Http\Controllers\Api\V1\Games\Concerns\ReadsGames;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Games\RecordGamePlayRequest;
use App\Services\SmartClass\GameCatalogue;
use App\Services\SmartClass\GamePlays;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * POST /games/{game}/plays (docs/design/smart-class-games-plan.md 7 Q6,
 * 9.2a, 9.4): the app sends what the game gave SchoolGame.finish(). Saved
 * for a parent playing as their own child: 201 {data: {id}}. Not kept
 * (staff, a student login, a parent who sent no child): 204. Another
 * family's child is 403; a game the caller may not play is 404. Throttled
 * on the route (30 a minute per login).
 */
class GamePlayController extends Controller
{
    use ReadsGames;

    public function __construct(
        private readonly GameCatalogue $catalogue,
        private readonly GamePlays $plays,
    ) {}

    public function store(RecordGamePlayRequest $request, int $game): JsonResponse|Response
    {
        $user = $this->player($request);
        $found = $this->catalogue->playableGame($user, $game);

        $play = $this->plays->record($user, $found, $request->studentId(), $request->result());

        if ($play === null) {
            return response()->noContent();
        }

        return response()->json(['data' => ['id' => $play->id]], 201);
    }
}
