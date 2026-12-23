<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\GamesScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What a player finds in Games (docs/design/smart-class-games-plan.md 3.4,
 * 9.2, 9.4): the E-library classes, books, chapters and topics that hold at
 * least one game this person may play, how many each holds, and the games
 * themselves - always only what GamesScope::readableGames() allows, so a
 * count never promises a game the list will not show.
 *
 * Class books: Class -> Book -> Chapter -> Topic, games on a topic or on the
 * whole chapter. General books: Book -> optional Chapter -> optional Topic.
 *
 * The app's /api/v1/games, the E-library API's game_count and
 * SmartClassModules (Games "Coming soon" or not) all read here (ADR-002).
 */
class GameCatalogue
{
    public function __construct(
        private readonly GamesScope $scope,
    ) {}

    /**
     * The active E-library classes with at least one playable game on a
     * class book, in the school's order.
     *
     * @return Collection<int, ElibraryClass>
     */
    public function classes(User $user): Collection
    {
        $classIds = $this->readable($user)
            ->join('sc_subjects', 'sc_subjects.id', '=', 'sc_games.subject_id')
            ->whereNotNull('sc_subjects.sc_class_id')
            ->distinct()
            ->pluck('sc_subjects.sc_class_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($classIds === []) {
            return new Collection;
        }

        return ElibraryClass::query()->active()->whereKey($classIds)->ordered()->get();
    }

    /**
     * An active class of the shared list, or not found. Read here rather
     * than through the E-library's catalogue: Games is its own module (plan
     * 7a) and needs nothing of the E-library but the shared list.
     *
     * @throws ModelNotFoundException
     */
    public function readableClass(int $classId): ElibraryClass
    {
        return ElibraryClass::query()->active()->findOrFail($classId);
    }

    /**
     * A book of the shared list that is switched on - and, for a class book,
     * its class too - or not found.
     *
     * @throws ModelNotFoundException
     */
    public function book(int $subjectId): Subject
    {
        return Subject::query()->active()
            ->where(fn (Builder $q) => $q->whereNull('sc_class_id')
                ->orWhereHas('elibraryClass', fn (Builder $c) => $c->where('is_active', true)))
            ->findOrFail($subjectId);
    }

    /** Whether any general book has a playable game (the "General books" choice). */
    public function hasGeneral(User $user): bool
    {
        return $this->generalBooksQuery($user)->exists();
    }

    /**
     * The class books of one E-library class with at least one playable
     * game, each with game_count (every playable game of the book).
     *
     * @return Collection<int, Subject>
     */
    public function classBooks(User $user, int $classId): Collection
    {
        $books = Subject::query()->active()->forClass($classId)
            ->whereHas('elibraryClass', fn (Builder $c) => $c->where('is_active', true))
            ->ordered()
            ->get();

        return $this->withCounts($user, $books);
    }

    /**
     * The general books with at least one playable game, each with
     * game_count (every playable game of the book) and book_game_count (the
     * ones straight on the book, not under a chapter).
     *
     * @return Collection<int, Subject>
     */
    public function generalBooks(User $user): Collection
    {
        $books = Subject::query()->active()->general()->ordered()->get();

        return $this->withCounts($user, $books);
    }

    /**
     * A book's chapters that hold a playable game, each with game_count (on
     * the chapter itself - the whole chapter, no topic), games_total (the
     * chapter and its topics together) and its topics that hold one, each
     * with game_count.
     *
     * @return Collection<int, Chapter>
     */
    public function chapters(User $user, Subject $subject): Collection
    {
        $counts = $this->readable($user)
            ->where('sc_games.subject_id', $subject->id)
            ->whereNotNull('sc_games.chapter_id')
            ->selectRaw('sc_games.chapter_id, sc_games.topic_id, COUNT(*) AS n')
            ->groupBy('sc_games.chapter_id', 'sc_games.topic_id')
            ->toBase()
            ->get();

        $whole = [];
        $perTopic = [];
        $total = [];

        foreach ($counts as $row) {
            $chapterId = (int) $row->chapter_id;
            $total[$chapterId] = ($total[$chapterId] ?? 0) + (int) $row->n;

            if ($row->topic_id === null) {
                $whole[$chapterId] = (int) $row->n;
            } else {
                $perTopic[(int) $row->topic_id] = (int) $row->n;
            }
        }

        if ($total === []) {
            return new Collection;
        }

        return Chapter::query()->active()
            ->where('subject_id', $subject->id)
            ->whereKey(array_keys($total))
            ->with(['topics' => fn ($q) => $q->active()->whereKey(array_keys($perTopic) ?: [0])->ordered()])
            ->ordered()
            ->get()
            ->each(function (Chapter $chapter) use ($whole, $perTopic, $total) {
                $chapter->setAttribute('game_count', $whole[$chapter->id] ?? 0);
                $chapter->setAttribute('games_total', $total[$chapter->id] ?? 0);
                $chapter->topics->each(fn (Topic $topic) => $topic->setAttribute('game_count', $perTopic[$topic->id] ?? 0));
            });
    }

    /**
     * The playable games at exactly one level: on the book (no chapter), on
     * a chapter (no topic), or on a topic. Book, chapter and topic loaded.
     *
     * @return Collection<int, Game>
     */
    public function games(User $user, int $subjectId, ?int $chapterId = null, ?int $topicId = null): Collection
    {
        return $this->readable($user)
            ->where('sc_games.subject_id', $subjectId)
            ->when($chapterId === null, fn (Builder $q) => $q->whereNull('sc_games.chapter_id'), fn (Builder $q) => $q->where('sc_games.chapter_id', $chapterId))
            ->when($topicId === null, fn (Builder $q) => $q->whereNull('sc_games.topic_id'), fn (Builder $q) => $q->where('sc_games.topic_id', $topicId))
            ->with(['subject', 'chapter', 'topic'])
            ->ordered()
            ->get();
    }

    /**
     * A game this person may play, or not found: one they may not play
     * answers the same as one that never existed.
     *
     * @throws ModelNotFoundException
     */
    public function playableGame(User $user, int $gameId): Game
    {
        $game = $this->readable($user)->with(['subject', 'chapter', 'topic'])->find($gameId);

        if ($game === null) {
            throw (new ModelNotFoundException)->setModel(Game::class, [$gameId]);
        }

        return $game;
    }

    /** How many games this person may play in all (Games "Coming soon" while 0). */
    public function countFor(User $user): int
    {
        return $this->readable($user)->count();
    }

    /** The playable games on a chapter itself - the whole chapter, no topic. */
    public function countForChapter(User $user, Chapter $chapter): int
    {
        return $this->readable($user)
            ->where('sc_games.chapter_id', $chapter->id)
            ->whereNull('sc_games.topic_id')
            ->count();
    }

    /** The playable games on a topic. */
    public function countForTopic(User $user, Topic $topic): int
    {
        return $this->readable($user)->where('sc_games.topic_id', $topic->id)->count();
    }

    /** @return Builder<Game> */
    private function readable(User $user): Builder
    {
        return $this->scope->readableGames(Game::query(), $user);
    }

    /** @return Builder<Subject> */
    private function generalBooksQuery(User $user): Builder
    {
        $ids = $this->readable($user)->select('sc_games.subject_id');

        return Subject::query()->active()->general()->whereIn('id', $ids);
    }

    /**
     * game_count and book_game_count on each book, the books with none left
     * out - two grouped queries for the lot.
     *
     * @param  Collection<int, Subject>  $books
     * @return Collection<int, Subject>
     */
    private function withCounts(User $user, Collection $books): Collection
    {
        if ($books->isEmpty()) {
            return $books;
        }

        $ids = $books->modelKeys();

        $all = $this->readable($user)
            ->whereIn('sc_games.subject_id', $ids)
            ->selectRaw('sc_games.subject_id, COUNT(*) AS n')
            ->groupBy('sc_games.subject_id')
            ->pluck('n', 'subject_id');

        $own = $this->readable($user)
            ->whereIn('sc_games.subject_id', $ids)
            ->whereNull('sc_games.chapter_id')
            ->selectRaw('sc_games.subject_id, COUNT(*) AS n')
            ->groupBy('sc_games.subject_id')
            ->pluck('n', 'subject_id');

        return $books
            ->filter(fn (Subject $book) => (int) ($all[$book->id] ?? 0) > 0)
            ->each(function (Subject $book) use ($all, $own) {
                $book->setAttribute('game_count', (int) ($all[$book->id] ?? 0));
                $book->setAttribute('book_game_count', (int) ($own[$book->id] ?? 0));
            })
            ->values();
    }
}
