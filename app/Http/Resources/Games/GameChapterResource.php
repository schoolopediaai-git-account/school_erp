<?php

namespace App\Http\Resources\Games;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Topic;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A chapter of a book on the app's Games screen, with the topics that hold
 * a game (docs/design/smart-class-games-plan.md 9.4). game_count on the
 * chapter is the games on the whole chapter (no topic) - the same set
 * GET /games?chapter_id= with no topic returns; games_total is the chapter
 * and its topics together; a topic's game_count is that topic's games.
 * Counts from GameCatalogue::chapters().
 *
 * @mixin Chapter
 */
class GameChapterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'label' => self::label($this->resource),
            'game_count' => (int) $this->getAttribute('game_count'),
            'games_total' => (int) $this->getAttribute('games_total'),
            'topics' => $this->topics->map(fn (Topic $topic) => [
                'id' => $topic->id,
                'name' => $topic->name,
                'game_count' => (int) $topic->getAttribute('game_count'),
            ])->values()->all(),
        ];
    }

    /** "Ch 3 · Fractions", or the name alone - the same words the app shows on its other chapter lists. */
    public static function label(Chapter $chapter): string
    {
        return $chapter->number !== null && $chapter->number !== ''
            ? __('Ch :number', ['number' => $chapter->number]).' · '.$chapter->name
            : $chapter->name;
    }
}
