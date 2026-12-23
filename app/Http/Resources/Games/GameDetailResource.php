<?php

namespace App\Http\Resources\Games;

use App\Models\SmartClass\Game;
use App\Support\Auth\SignInScreen;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One game to play on the app (docs/design/smart-class-games-plan.md 7 Q5,
 * 9.4):
 *
 *  - zip_url is /games/{id}/zip; sha256 is the hex SHA-256 of exactly the
 *    bytes it sends (taken when the zip was stored, and the zip is stored
 *    as it came), so the app caches by it;
 *  - entry_path is the start page, relative to the zip root;
 *  - school {name, logo_url} is what the app gives the game as
 *    window.SchoolGame.school - logo_url is the sign-in logo under /api/v1
 *    (null when the school has no logo), fetched with the bearer token.
 *
 * @mixin Game
 */
class GameDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $school = app(SignInScreen::class)->school();

        return GameResource::base($this->resource) + [
            'zip_url' => route('api.games.zip', ['game' => $this->id]),
            'sha256' => $this->sha256,
            'file_size' => (int) $this->file_size,
            'entry_path' => $this->entry_path,
            'school' => [
                'name' => $school['name'],
                'logo_url' => $school['logo_url'],
            ],
            'updated_at' => GameResource::time($this->resource),
        ];
    }
}
