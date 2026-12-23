<?php

namespace App\Http\Resources\Games;

use App\Models\SmartClass\Subject;
use App\Services\SmartClass\SubjectIcons;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A book on the app's Games screen (docs/design/smart-class-games-plan.md
 * 9.4). game_count is every game of the book this person may play (on the
 * book, its chapters and topics together); book_game_count is the ones
 * straight on the book, under no chapter (general books only can have
 * those). Both come from GameCatalogue::classBooks() / generalBooks().
 *
 * icon_url is never null: the book's logo or the flat book in its colour,
 * served under /games so a player without the E-library still gets it.
 *
 * @mixin Subject
 */
class GameBookResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'icon_url' => route('api.games.books.icon', [
                'subject' => $this->id,
                'v' => ($this->updated_at?->getTimestamp() ?? 0).'.'.SubjectIcons::VERSION,
            ]),
            'game_count' => (int) $this->getAttribute('game_count'),
            'book_game_count' => (int) $this->getAttribute('book_game_count'),
        ];
    }
}
