<?php

namespace App\Http\Resources\Games;

use App\Models\SmartClass\Game;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One game in a list on the app (docs/design/smart-class-games-plan.md
 * 9.4): book, chapter and topic as {id, name} or null. cover_url is null
 * when the game has no cover (the app shows its own picture then).
 * updated_at is ISO 8601 in IST.
 *
 * @mixin Game
 */
class GameResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return self::base($this->resource) + [
            'book' => self::place($this->resource->subject),
            'chapter' => self::place($this->resource->chapter),
            'topic' => self::place($this->resource->topic),
            'updated_at' => self::time($this->resource),
        ];
    }

    /** @return array{id: int, title: string, cover_url: ?string} */
    public static function base(Game $game): array
    {
        return [
            'id' => $game->id,
            'title' => $game->title,
            'cover_url' => $game->cover_path ? route('api.games.cover', ['game' => $game->id, 'v' => $game->updated_at?->getTimestamp()]) : null,
        ];
    }

    public static function time(Game $game): ?string
    {
        return $game->updated_at?->copy()->timezone((string) config('app.timezone'))->toIso8601String();
    }

    /** @return array{id: int, name: string}|null */
    private static function place(?object $row): ?array
    {
        return $row === null ? null : ['id' => (int) $row->getKey(), 'name' => (string) $row->getAttribute('name')];
    }
}
