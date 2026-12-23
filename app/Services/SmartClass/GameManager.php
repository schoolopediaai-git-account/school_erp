<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\GamesScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Manage Games (docs/design/smart-class-games-plan.md 3.1, 7, 9.2): upload
 * game zips to a place in the E-library tree, change, replace, re-order,
 * switch on/off, remove. The one place this happens (ADR-002); the Manage
 * Games page only calls in.
 *
 * Who may (GamesScope) - the ability alone, on every E-library class:
 *   - games on class books need games.manage;
 *   - games on general books need games.general.
 *
 * Place rules (the same as E-library PDFs):
 *   - a class book's game has a chapter of that book, and maybe a topic of
 *     that chapter (none is the whole chapter);
 *   - a general book's game sits on the book, a chapter or a topic.
 *
 * New games - one call per upload, however many zips - and a game switched
 * on for the first time are handed to GameNotifier after the save; it sets
 * notified_at. Replacing a file tells nobody.
 *
 * Remove is a soft delete and keeps the files, so the Game report still
 * names the game. Every write is one transaction on the smart class
 * connection; files are written before it (a disk write cannot roll back)
 * and taken off again when the save fails.
 */
class GameManager
{
    /** The most zips one upload may carry (owner, Q2). */
    public const MAX_PER_UPLOAD = 10;

    public function __construct(
        private readonly GamesScope $scope,
        private readonly GameFiles $files,
    ) {}

    /**
     * Upload one or more game zips to one place. Every zip is checked before
     * any is kept, so one wrong zip in the set saves none. A title left empty
     * comes from the zip's <title>, else the file name.
     *
     * @param  array{subject_id: int, chapter_id?: ?int, topic_id?: ?int}  $target
     * @param  list<array{file: UploadedFile, title?: ?string}>  $items
     * @param  array{for_staff: bool, for_parents: bool, for_students: bool, is_active?: bool}  $meta
     * @return Collection<int, Game>
     */
    public function upload(User $by, array $target, array $items, array $meta, ?UploadedFile $cover = null): Collection
    {
        if ($items === []) {
            throw DomainRefusal::forField('files', __('Choose a game zip first.'));
        }

        if (count($items) > self::MAX_PER_UPLOAD) {
            throw DomainRefusal::forField('files', __('Up to :max game zips can be uploaded at once.', ['max' => self::MAX_PER_UPLOAD]));
        }

        [$subject, $chapterId, $topicId] = $this->checkTarget($by, $target);
        $this->checkReaders($meta);

        $titles = [];

        foreach ($items as $i => $item) {
            $checked = $this->files->check($item['file']);
            $titles[$i] = self::titleFor($item['title'] ?? null, $this->files->title($item['file'], $checked['entry']), $item['file']);
        }

        // Files first, outside the transaction: a disk write cannot roll back.
        $stored = [];
        $coverPath = null;

        try {
            foreach ($items as $i => $item) {
                $stored[$i] = $this->files->store($item['file']);
            }

            $coverPath = $cover !== null ? $this->files->storeCover($cover) : null;

            $active = (bool) ($meta['is_active'] ?? true);

            $games = $this->write(function () use ($by, $subject, $chapterId, $topicId, $items, $stored, $titles, $meta, $coverPath, $active) {
                $order = $this->nextOrder($this->siblings($subject->id, $chapterId, $topicId));
                $saved = new Collection;

                foreach (array_keys($items) as $n => $i) {
                    $saved->push(Game::create([
                        'subject_id' => $subject->id,
                        'chapter_id' => $chapterId,
                        'topic_id' => $topicId,
                        'title' => $titles[$i],
                        'cover_path' => $coverPath,
                        ...$stored[$i],
                        'for_staff' => (bool) $meta['for_staff'],
                        'for_parents' => (bool) $meta['for_parents'],
                        'for_students' => (bool) $meta['for_students'],
                        'sort_order' => $order + $n,
                        'is_active' => $active,
                        'uploaded_by' => $by->id,
                    ]));
                }

                return $saved;
            });
        } catch (Throwable $e) {
            foreach ($stored as $row) {
                $this->files->forgetStored($row['file_path']);
            }

            $this->files->forgetCoverIfUnused($coverPath);

            throw $e;
        }

        $this->tell($games->filter(fn (Game $g) => $g->is_active)->values());

        return $games;
    }

    /**
     * Change a game: its name, who can play it, and - when given - its place
     * (subject_id, chapter_id, topic_id); a new cover, or the cover taken off.
     *
     * @param  array{title: string, for_staff: bool, for_parents: bool, for_students: bool, subject_id?: int, chapter_id?: ?int, topic_id?: ?int}  $data
     */
    public function updateGame(User $by, Game $game, array $data, ?UploadedFile $cover = null, bool $removeCover = false): Game
    {
        $this->assertManagesGame($by, $game);
        $this->checkReaders($data);

        $title = trim($data['title']);

        if ($title === '') {
            throw DomainRefusal::forField('title', __('Every game needs a name.'));
        }

        $place = null;

        if (array_key_exists('subject_id', $data)) {
            $place = $this->checkTarget($by, [
                'subject_id' => (int) $data['subject_id'],
                'chapter_id' => $data['chapter_id'] ?? null,
                'topic_id' => $data['topic_id'] ?? null,
            ]);
        }

        $old = $game->cover_path;
        $newCover = $cover !== null ? $this->files->storeCover($cover) : null;

        $this->write(function () use ($game, $data, $title, $place, $newCover, $removeCover) {
            $game->fill([
                'title' => mb_substr($title, 0, 200),
                'for_staff' => (bool) $data['for_staff'],
                'for_parents' => (bool) $data['for_parents'],
                'for_students' => (bool) $data['for_students'],
            ]);

            if ($place !== null) {
                [$subject, $chapterId, $topicId] = $place;
                $moved = $subject->id !== $game->subject_id || $chapterId !== $game->chapter_id || $topicId !== $game->topic_id;

                if ($moved) {
                    $game->fill([
                        'subject_id' => $subject->id,
                        'chapter_id' => $chapterId,
                        'topic_id' => $topicId,
                        'sort_order' => $this->nextOrder($this->siblings($subject->id, $chapterId, $topicId)),
                    ]);
                }
            }

            if ($newCover !== null) {
                $game->cover_path = $newCover;
            } elseif ($removeCover) {
                $game->cover_path = null;
            }

            $game->save();
        });

        if ($old !== $game->cover_path) {
            $this->files->forgetCoverIfUnused($old);
        }

        return $game;
    }

    /** Put a new zip in place of the game's zip. The name stays; nobody is told. */
    public function replaceFile(User $by, Game $game, UploadedFile $zip): Game
    {
        $this->assertManagesGame($by, $game);

        $old = $game->file_path;
        $stored = $this->files->store($zip);

        try {
            $this->write(fn () => $game->fill($stored)->save());
        } catch (Throwable $e) {
            $this->files->forgetStored($stored['file_path']);

            throw $e;
        }

        if ($old !== $game->file_path) {
            $this->files->forgetStored($old);
        }

        return $game;
    }

    /** Switch a game on or off for players. Switched on for the first time, its players are told. */
    public function setActive(User $by, Game $game, bool $active): Game
    {
        $this->assertManagesGame($by, $game);

        if ($game->is_active === $active) {
            return $game;
        }

        $this->write(fn () => $game->forceFill(['is_active' => $active])->save());

        if ($active && $game->notified_at === null) {
            $this->tell(new Collection([$game]));
        }

        return $game;
    }

    /** Move a game one place up (-1) or down (+1) among the games of its topic, chapter or book. */
    public function moveGame(User $by, Game $game, int $step): void
    {
        $this->assertManagesGame($by, $game);

        $step = $step < 0 ? -1 : 1;
        $siblings = $this->siblings($game->subject_id, $game->chapter_id, $game->topic_id);

        $this->write(function () use ($game, $siblings, $step) {
            $rows = $siblings->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get()->values();
            $at = $rows->search(fn (Game $r) => $r->id === $game->id);

            if ($at === false || ! isset($rows[$at + $step])) {
                return;
            }

            $ids = $rows->map(fn (Game $r) => $r->id)->all();
            [$ids[$at], $ids[$at + $step]] = [$ids[$at + $step], $ids[$at]];

            foreach ($ids as $i => $id) {
                $row = $rows->first(fn (Game $r) => $r->id === $id);

                if ($row !== null && $row->sort_order !== $i + 1) {
                    $row->forceFill(['sort_order' => $i + 1])->save();
                }
            }
        });
    }

    /** Soft delete. The files stay, so the Game report still names the game. */
    public function removeGame(User $by, Game $game): void
    {
        $this->assertManagesGame($by, $game);

        $this->write(fn () => $game->delete());
    }

    // -------------------------------------------------------------- checks

    /**
     * The book, chapter and topic a game is going to, checked (the same
     * rules as an E-library PDF), with the right to manage games there.
     *
     * @param  array{subject_id: int, chapter_id?: ?int, topic_id?: ?int}  $target
     * @return array{0: Subject, 1: ?int, 2: ?int}
     */
    public function checkTarget(User $by, array $target): array
    {
        $subject = Subject::query()->find($target['subject_id']);

        if ($subject === null) {
            throw DomainRefusal::forField('subject', __('This book is not there any more. Reload the page.'));
        }

        $chapterId = isset($target['chapter_id']) ? (int) $target['chapter_id'] : null;
        $topicId = isset($target['topic_id']) ? (int) $target['topic_id'] : null;

        if ($subject->isGeneral()) {
            if (! $this->scope->canManageGeneral($by)) {
                throw DomainRefusal::forField('subject', __('You are not allowed to add games to general books.'));
            }
        } else {
            if (! $this->scope->canManageClassBooks($by)) {
                throw DomainRefusal::forField('subject', __('You are not allowed to add games to class books.'));
            }

            if ($chapterId === null) {
                throw DomainRefusal::forField('chapter', __('Choose a chapter of :subject.', ['subject' => $subject->name]));
            }
        }

        if ($chapterId === null) {
            if ($topicId !== null) {
                throw DomainRefusal::forField('topic', __('A topic needs its chapter. Choose the chapter first.'));
            }

            return [$subject, null, null];
        }

        $chapter = Chapter::query()->find($chapterId);

        if ($chapter === null || $chapter->subject_id !== $subject->id) {
            throw DomainRefusal::forField('chapter', __('Choose a chapter of :subject.', ['subject' => $subject->name]));
        }

        if ($topicId !== null) {
            $topic = Topic::query()->find($topicId);

            if ($topic === null || $topic->chapter_id !== $chapter->id) {
                throw DomainRefusal::forField('topic', __('This topic is not of the chosen chapter.'));
            }
        }

        return [$subject, $chapter->id, $topicId];
    }

    /** Whether this person may work on this game; 403 when not. */
    public function assertManagesGame(User $by, Game $game): void
    {
        abort_unless($this->scope->canManageGame($by, $game), 403, __('You are not allowed to change this game.'));
    }

    /**
     * At least one "who can play it" tick.
     *
     * @param  array<string, mixed>  $meta
     */
    public function checkReaders(array $meta): void
    {
        if (empty($meta['for_staff']) && empty($meta['for_parents']) && empty($meta['for_students'])) {
            throw DomainRefusal::forField('readers', __('Tick at least one: staff, parents or students.'));
        }
    }

    // ------------------------------------------------------------- helpers

    /** The name typed, else the zip's <title>, else the file name without ".zip" - at most 200 letters. */
    private static function titleFor(?string $typed, ?string $fromZip, UploadedFile $file): string
    {
        $typed = trim((string) $typed);

        if ($typed !== '') {
            return mb_substr($typed, 0, 200);
        }

        if ($fromZip !== null && $fromZip !== '') {
            return mb_substr($fromZip, 0, 200);
        }

        $name = trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));

        return mb_substr($name === '' ? __('Game') : $name, 0, 200);
    }

    /**
     * The games sharing one place, for ordering.
     *
     * @return Builder<Game>
     */
    private function siblings(int $subjectId, ?int $chapterId, ?int $topicId): Builder
    {
        return Game::query()
            ->where('subject_id', $subjectId)
            ->when($chapterId === null, fn (Builder $q) => $q->whereNull('chapter_id'), fn (Builder $q) => $q->where('chapter_id', $chapterId))
            ->when($topicId === null, fn (Builder $q) => $q->whereNull('topic_id'), fn (Builder $q) => $q->where('topic_id', $topicId));
    }

    /** @param  Builder<Game>  $siblings */
    private function nextOrder(Builder $siblings): int
    {
        return ((int) $siblings->max('sort_order')) + 1;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function write(callable $work): mixed
    {
        return DB::connection('smartclass')->transaction($work);
    }

    /** @param  Collection<int, Game>  $games */
    private function tell(Collection $games): void
    {
        if ($games->isEmpty()) {
            return;
        }

        app(GameNotifier::class)->added($games);
    }
}
