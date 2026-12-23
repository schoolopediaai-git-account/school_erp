<?php

namespace App\Notifications;

use App\Notifications\Concerns\PushesToPhones;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * New Smart class games at one place - a class book's topic or chapter, or
 * a general book (docs/design/smart-class-games-plan.md 7 Q8, 9.2).
 *
 * One notification per place per upload: one game names it ("Mathematics ·
 * Class V · Ch 3 Fractions: Fraction Pizza (game)"), several count them ("3
 * new games in ..."). Built by GameNotifier, which has already decided who
 * may play them; this only words it. The same channels as ElibraryPdfAdded:
 * the bell, and a push to the phone.
 *
 * Data: kind `games.added`, shelf `class` / `general`, subject_id, class_id
 * (the E-library class, or null for a general book), chapter_id, topic_id,
 * count, url. The same ids go in the push's extra, so the app opens that
 * place's games.
 */
class GameAdded extends Notification
{
    use PushesToPhones;

    public const KIND = 'games.added';

    public const ROUTE = '/smart-class/games';

    /**
     * @param  array{subject_id: int, class_id: ?int, chapter_id: ?int, topic_id: ?int}  $ids
     * @param  string  $place  "Mathematics · Class V · Ch 3 Fractions · Adding fractions"
     * @param  ?string  $title  the game's name when there is only one
     */
    public function __construct(
        private readonly array $ids,
        private readonly string $place,
        private readonly int $count,
        private readonly ?string $title = null,
    ) {}

    public function title(): string
    {
        return __('New game');
    }

    public function body(): string
    {
        if ($this->count === 1 && $this->title !== null) {
            return __(':place: :title (game)', ['place' => $this->place, 'title' => $this->title]);
        }

        return __(':count new games in :place', ['count' => $this->count, 'place' => $this->place]);
    }

    public function shelf(): string
    {
        return $this->ids['class_id'] === null ? 'general' : 'class';
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @return array{subject_id: int, class_id: ?int, chapter_id: ?int, topic_id: ?int} */
    public function ids(): array
    {
        return $this->ids;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'kind' => self::KIND,
            'icon' => 'results',
            'accent' => 'amber',
            'title' => $this->title(),
            'body' => $this->body(),
            'url' => $this->url(),
            'shelf' => $this->shelf(),
            ...$this->ids,
            'count' => $this->count,
        ];
    }

    /**
     * The phone push (FcmChannel): the same words; the ids go as data so the
     * app opens that topic, chapter or general book's games.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string, extra: array<string, int|string>}
     */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => $this->title(),
            'body' => mb_strimwidth($this->body(), 0, 140, '…'),
            'route' => self::ROUTE,
            'type' => self::KIND,
            'id' => (string) $this->ids['subject_id'],
            'extra' => array_filter([
                'kind' => $this->shelf(),
                ...$this->ids,
                'count' => $this->count,
            ], fn ($value) => $value !== null),
        ];
    }

    /** The Games page (games play in the app; the page says so). */
    private function url(): string
    {
        return Route::has('smartclass.games') ? route('smartclass.games', [], false) : self::ROUTE;
    }
}
