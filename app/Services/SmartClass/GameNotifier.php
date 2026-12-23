<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Game;
use App\Models\User;
use App\Notifications\GameAdded;
use App\Support\Access\GamesScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Tells players about new Smart class games - bell and phone
 * (docs/design/smart-class-games-plan.md 7 Q8, 9.2). The same pattern as
 * ElibraryNotifier:
 *
 *  - GameManager calls added() once per upload, and when a game saved as not
 *    active is first switched on;
 *  - a game not shown to players (it, its book, chapter or topic switched
 *    off), removed, or already told about is left out; one left out for
 *    being switched off keeps notified_at empty, so switching it on later
 *    tells people then - once;
 *  - each game is claimed by setting notified_at only where it is still
 *    empty, so two calls at once never tell anybody twice;
 *  - the games are grouped by place and each place sends ONE notification;
 *  - the people are every login Games is open to (GamesScope: licence +
 *    ability), the uploaders left out, and each is counted only the games
 *    whose "who can play it" tick is theirs - no game for them, no
 *    notification. So everyone told passes GamesScope::canRead.
 *
 * Sent straight away (the live server has no queue worker), one person at a
 * time, so one failure is reported and the rest are still told.
 */
class GameNotifier
{
    private const CHUNK = 100;

    public function __construct(
        private readonly GamesScope $scope,
    ) {}

    /** @param  Collection<int, Game>  $games */
    public function added(Collection $games): void
    {
        $ids = $games->map(fn (Game $g) => (int) $g->id)->unique()->values()->all();

        if ($ids === []) {
            return;
        }

        $fresh = Game::query()
            ->active()
            ->whereKey($ids)
            ->whereNull('sc_games.notified_at')
            ->with(['subject.elibraryClass', 'chapter', 'topic'])
            ->ordered()
            ->get();

        $claimed = $fresh->filter(fn (Game $g) => Game::query()
            ->whereKey($g->id)
            ->whereNull('notified_at')
            ->toBase()
            ->update(['notified_at' => now()]) === 1);

        if ($claimed->isEmpty()) {
            return;
        }

        $uploaders = $claimed->pluck('uploaded_by')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $players = $this->players($uploaders);

        $claimed
            ->groupBy(fn (Game $g) => $g->subject_id.'|'.($g->chapter_id ?? 0).'|'.($g->topic_id ?? 0))
            ->each(fn (Collection $place) => $this->tell($place->values(), $players));
    }

    /**
     * Every login Games is open to, the uploaders left out. A blocked login
     * is never told.
     *
     * @param  list<int>  $except
     * @return Collection<int, User>
     */
    public function players(array $except = []): Collection
    {
        return User::query()
            ->with(['role', 'staff', 'guardian'])
            ->whereNull('blocked_at')
            ->when($except !== [], fn (Builder $q) => $q->whereKeyNot($except))
            ->get()
            ->filter(fn (User $user) => $this->scope->canReadAny($user))
            ->values();
    }

    /**
     * @param  Collection<int, Game>  $games  games at one place
     * @param  Collection<int, User>  $players
     */
    private function tell(Collection $games, Collection $players): void
    {
        /** @var Game $first */
        $first = $games->first();
        $uploaders = $games->pluck('uploaded_by')->filter()->map(fn ($id) => (int) $id)->all();

        $ids = [
            'subject_id' => (int) $first->subject_id,
            'class_id' => $first->classId(),
            'chapter_id' => $first->chapter_id,
            'topic_id' => $first->topic_id,
        ];
        $place = $this->place($first);

        $byTick = $players
            ->reject(fn (User $user) => in_array((int) $user->id, $uploaders, true))
            ->groupBy(fn (User $user) => (string) $this->scope->tickColumn($user));

        foreach ($byTick as $tick => $users) {
            $mine = $tick === '' ? collect() : $games->filter(fn (Game $g) => (bool) $g->getAttribute($tick))->values();

            if ($mine->isEmpty()) {
                continue;
            }

            $notification = new GameAdded($ids, $place, $mine->count(), $mine->count() === 1 ? (string) $mine->first()->title : null);

            $users->chunk(self::CHUNK)->each(function (Collection $chunk) use ($notification) {
                foreach ($chunk as $user) {
                    try {
                        $user->notify($notification);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
    }

    /** "Mathematics · Class V · Ch 3 Fractions · Adding fractions", or a general book with its chapter and topic. */
    private function place(Game $game): string
    {
        $chapter = $game->chapter;
        $subject = $game->subject;

        return collect([
            $subject?->name,
            $subject?->sc_class_id !== null ? $subject->elibraryClass?->name : null,
            $chapter === null ? null : (filled($chapter->number)
                ? __('Ch :number :name', ['number' => $chapter->number, 'name' => $chapter->name])
                : $chapter->name),
            $game->topic?->name,
        ])->filter(fn ($part) => filled($part))->implode(' · ');
    }
}
