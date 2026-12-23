<?php

namespace App\Services\SmartClass;

use App\Exceptions\DomainRefusal;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\ElibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Manage E-library (docs/design/smart-class-elibrary-plan.md 3.3, 6.2, 9.2):
 * chapters and topics of subjects of both kinds, and their PDFs - add,
 * change, re-order, switch on/off, remove. E-library classes and subjects
 * themselves are SmartClassSubjects'.
 *
 * The one place this happens (ADR-002); the Manage page only calls in.
 *
 * Who may (ElibraryScope) - the ability alone, on every E-library class:
 *   - class subjects need elibrary.manage;
 *   - general subjects need elibrary.general.
 *
 * Save checks (plan 3.3):
 *   - a chapter belongs to its subject, a topic to its chapter;
 *   - a class subject PDF has a chapter of that subject, and its topic - when
 *     it has one; none is a "Whole chapter" PDF (Q11) - is of that chapter;
 *   - a general subject PDF has none, a chapter, or a chapter and a topic.
 *
 * Remove is a soft delete. A chapter or topic is not removed while anything
 * is under it (the message says how much). Every write is one transaction on
 * the smart class connection.
 *
 * New PDFs - one call per upload, however many files - and a PDF switched on
 * for the first time are handed to ElibraryNotifier after the save; it sets
 * notified_at. Replacing a file tells nobody (Q13).
 *
 * Books made from a book zip (elibrary-flipbook-plan.md 3.1) are rows here
 * too, built by ElibraryBooks: they may also sit on a class subject itself
 * ("Whole book"), have no PDF (replaceFile refuses), and cannot be switched
 * on before they are ready. Chapters and topics count them before removal.
 */
class ElibraryManager
{
    /** The most PDFs one upload may carry (elibrary-flipbook-plan.md 2). */
    public const MAX_PER_UPLOAD = 10;

    public function __construct(
        private readonly ElibraryScope $scope,
        private readonly ElibraryFiles $files,
    ) {}

    // ------------------------------------------------------------- chapters

    /**
     * Add a chapter to a subject, or change one ($chapter given). A class
     * subject's chapters are its class's; a general subject may have them too.
     *
     * @param  array{number?: ?string, name: string, is_active?: bool}  $data
     */
    public function saveChapter(User $by, int $subjectId, array $data, ?Chapter $chapter = null): Chapter
    {
        $subject = Subject::query()->find($subjectId);

        if ($subject === null) {
            throw DomainRefusal::forField('subject', __('This book is not there any more. Reload the page.'));
        }

        $this->assertManagesSubject($by, $subject);

        if ($chapter !== null && $chapter->subject_id !== $subject->id) {
            throw DomainRefusal::forField('chapter', __('This chapter is not of the chosen book.'));
        }

        return $this->write(function () use ($by, $subject, $data, $chapter) {
            $row = $chapter ?? new Chapter([
                'subject_id' => $subject->id,
                'sort_order' => $this->nextOrder(Chapter::query()->where('subject_id', $subject->id)),
                'created_by' => $by->id,
            ]);

            $number = trim((string) ($data['number'] ?? ''));

            $row->fill([
                'number' => $number === '' ? null : $number,
                'name' => trim($data['name']),
                'is_active' => (bool) ($data['is_active'] ?? $row->is_active ?? true),
            ])->save();

            return $row;
        });
    }

    public function removeChapter(User $by, Chapter $chapter): void
    {
        $this->assertManagesSubject($by, $this->subjectOf($chapter));

        $topics = $chapter->topics()->count();
        $pdfs = $chapter->documents()->where('format', Document::FORMAT_PDF)->count();
        $books = $chapter->documents()->where('format', Document::FORMAT_BOOK)->count();

        if ($topics > 0 || $pdfs > 0 || $books > 0) {
            $words = [
                'topics' => trans_choice('{0}no topics|{1}1 topic|[2,*]:count topics', $topics, ['count' => $topics]),
                'pdfs' => trans_choice('{0}no PDFs|{1}1 PDF|[2,*]:count PDFs', $pdfs, ['count' => $pdfs]),
                'books' => self::booksLabel($books),
            ];

            throw DomainRefusal::forField('chapter', $books > 0
                ? __('This chapter still has :topics, :pdfs and :books. Remove them first.', $words)
                : __('This chapter still has :topics and :pdfs. Remove them first.', $words));
        }

        $this->refuseWhileGames('chapter', Game::query()->where('chapter_id', $chapter->id)->count());

        $this->write(fn () => $chapter->delete());
    }

    /** Switch a chapter on or off for readers. */
    public function setChapterActive(User $by, Chapter $chapter, bool $on): void
    {
        $this->assertManagesSubject($by, $this->subjectOf($chapter));

        $this->write(fn () => $chapter->forceFill(['is_active' => $on])->save());
    }

    /** Move a chapter one place up (-1) or down (+1) in its subject. */
    public function moveChapter(User $by, Chapter $chapter, int $step): void
    {
        $this->assertManagesSubject($by, $this->subjectOf($chapter));

        $this->move($chapter, Chapter::query()->where('subject_id', $chapter->subject_id), $step);
    }

    // --------------------------------------------------------------- topics

    /**
     * Add a topic to a chapter, or change one ($topic given).
     *
     * @param  array{name: string, is_active?: bool}  $data
     */
    public function saveTopic(User $by, Chapter $chapter, array $data, ?Topic $topic = null): Topic
    {
        $this->assertManagesSubject($by, $this->subjectOf($chapter));

        if ($topic !== null && $topic->chapter_id !== $chapter->id) {
            throw DomainRefusal::forField('topic', __('This topic is not of the chosen chapter.'));
        }

        return $this->write(function () use ($by, $chapter, $data, $topic) {
            $row = $topic ?? new Topic([
                'chapter_id' => $chapter->id,
                'sort_order' => $this->nextOrder(Topic::query()->where('chapter_id', $chapter->id)),
                'created_by' => $by->id,
            ]);

            $row->fill([
                'name' => trim($data['name']),
                'is_active' => (bool) ($data['is_active'] ?? $row->is_active ?? true),
            ])->save();

            return $row;
        });
    }

    public function removeTopic(User $by, Topic $topic): void
    {
        $this->assertManagesSubject($by, $this->subjectOf($this->chapterOf($topic)));

        $pdfs = $topic->documents()->where('format', Document::FORMAT_PDF)->count();
        $books = $topic->documents()->where('format', Document::FORMAT_BOOK)->count();

        if ($books > 0) {
            throw DomainRefusal::forField('topic', __('This topic still has :pdfs and :books. Remove them first.', [
                'pdfs' => trans_choice('{0}no PDFs|{1}1 PDF|[2,*]:count PDFs', $pdfs, ['count' => $pdfs]),
                'books' => self::booksLabel($books),
            ]));
        }

        if ($pdfs > 0) {
            throw DomainRefusal::forField('topic', trans_choice(
                '{1}This topic still has 1 PDF. Remove it first.|[2,*]This topic still has :count PDFs. Remove them first.',
                $pdfs,
                ['count' => $pdfs],
            ));
        }

        $this->refuseWhileGames('topic', Game::query()->where('topic_id', $topic->id)->count());

        $this->write(fn () => $topic->delete());
    }

    /**
     * A chapter or topic is not removed while Smart class games sit on it
     * (smart-class-games-plan.md 9.1): they would vanish from players
     * without a word.
     */
    private function refuseWhileGames(string $field, int $games): void
    {
        if ($games > 0) {
            throw DomainRefusal::forField($field, trans_choice(
                '{1}This :place still has 1 game. Remove it on Manage Games first.|[2,*]This :place still has :count games. Remove them on Manage Games first.',
                $games,
                ['count' => $games, 'place' => $field === 'topic' ? __('topic') : __('chapter')],
            ));
        }
    }

    /** Switch a topic on or off for readers. */
    public function setTopicActive(User $by, Topic $topic, bool $on): void
    {
        $this->assertManagesSubject($by, $this->subjectOf($this->chapterOf($topic)));

        $this->write(fn () => $topic->forceFill(['is_active' => $on])->save());
    }

    public function moveTopic(User $by, Topic $topic, int $step): void
    {
        $this->assertManagesSubject($by, $this->subjectOf($this->chapterOf($topic)));

        $this->move($topic, Topic::query()->where('chapter_id', $topic->chapter_id), $step);
    }

    // ----------------------------------------------------------------- PDFs

    /**
     * Upload one or more PDFs to one place: a topic, a chapter ("Whole
     * chapter"), or a general subject. Every file is checked before any is
     * kept, so one wrong file in the set saves none. Active PDFs are handed to
     * the notifier together, once.
     *
     * @param  array{subject_id: int, chapter_id?: ?int, topic_id?: ?int}  $target
     * @param  list<array{file: UploadedFile, title: string}>  $items
     * @param  array{for_staff: bool, for_parents: bool, for_students: bool, is_active?: bool, author?: ?string, language?: ?string}  $meta
     * @return Collection<int, Document>
     */
    public function upload(User $by, array $target, array $items, array $meta, ?UploadedFile $cover = null): Collection
    {
        if ($items === []) {
            throw DomainRefusal::forField('files', __('Choose a PDF first.'));
        }

        if (count($items) > self::MAX_PER_UPLOAD) {
            throw DomainRefusal::forField('files', __('Up to :max PDFs can be uploaded at once.', ['max' => self::MAX_PER_UPLOAD]));
        }

        [$subject, $chapterId, $topicId] = $this->checkTarget($by, $target);
        $this->checkReaders($meta);

        foreach ($items as $item) {
            $this->files->check($item['file']);

            if (trim($item['title']) === '') {
                throw DomainRefusal::forField('titles', __('Every PDF needs a title.'));
            }
        }

        // Files first, outside the transaction: a disk write cannot roll back.
        $stored = array_map(fn (array $item) => $this->files->store($item['file']), $items);
        $coverPath = $cover !== null ? $this->files->storeCover($cover) : null;

        $active = (bool) ($meta['is_active'] ?? true);
        $general = $subject->isGeneral();

        $documents = $this->write(function () use ($by, $subject, $chapterId, $topicId, $items, $stored, $meta, $coverPath, $active, $general) {
            $order = $this->nextOrder($this->siblings($subject->id, $chapterId, $topicId));
            $saved = new Collection;

            foreach ($items as $i => $item) {
                $saved->push(Document::create([
                    'subject_id' => $subject->id,
                    'chapter_id' => $chapterId,
                    'topic_id' => $topicId,
                    'title' => trim($item['title']),
                    'author' => $general ? self::blankToNull($meta['author'] ?? null) : null,
                    'language' => $general ? self::blankToNull($meta['language'] ?? null) : null,
                    'cover_path' => $coverPath,
                    ...$stored[$i],
                    'for_staff' => (bool) $meta['for_staff'],
                    'for_parents' => (bool) $meta['for_parents'],
                    'for_students' => (bool) $meta['for_students'],
                    'sort_order' => $order + $i,
                    'is_active' => $active,
                    'uploaded_by' => $by->id,
                ]));
            }

            return $saved;
        });

        $this->tell($documents->filter(fn (Document $d) => $d->is_active)->values());

        return $documents;
    }

    /**
     * Change a PDF's details: title, who can read it, and for a general
     * subject the author and language; a new cover, or the cover taken off.
     *
     * @param  array{title: string, for_staff: bool, for_parents: bool, for_students: bool, author?: ?string, language?: ?string}  $data
     */
    public function updateDocument(User $by, Document $document, array $data, ?UploadedFile $cover = null, bool $removeCover = false): Document
    {
        $this->assertManagesDocument($by, $document);
        $this->checkReaders($data);

        if (trim($data['title']) === '') {
            throw DomainRefusal::forField('title', __('Every PDF needs a title.'));
        }

        $old = $document->cover_path;
        $newCover = $cover !== null ? $this->files->storeCover($cover) : null;

        $this->write(function () use ($document, $data, $newCover, $removeCover) {
            // A book keeps its author and language on a class subject too (book.json has them).
            $general = $document->isGeneral() || $document->isBook();

            $document->fill([
                'title' => trim($data['title']),
                'author' => $general ? self::blankToNull($data['author'] ?? null) : null,
                'language' => $general ? self::blankToNull($data['language'] ?? null) : null,
                'for_staff' => (bool) $data['for_staff'],
                'for_parents' => (bool) $data['for_parents'],
                'for_students' => (bool) $data['for_students'],
            ]);

            if ($newCover !== null) {
                $document->cover_path = $newCover;
            } elseif ($removeCover) {
                $document->cover_path = null;
            }

            $document->save();
        });

        if ($old !== $document->cover_path) {
            $this->files->forgetIfUnused($old);
        }

        return $document;
    }

    /** Put a new file in place of the PDF's file. Nobody is told (Q13). A book has no PDF to replace. */
    public function replaceFile(User $by, Document $document, UploadedFile $pdf): Document
    {
        $this->assertManagesDocument($by, $document);

        if ($document->isBook()) {
            throw DomainRefusal::forField('replacement', __('This is a flip book, not a PDF, so it has no file to replace. Use Add pages to add more pages to it.'));
        }

        $old = $document->file_path;
        $stored = $this->files->store($pdf);

        $this->write(fn () => $document->fill($stored)->save());

        if ($old !== $document->file_path) {
            $this->files->forgetIfUnused($old);
        }

        return $document;
    }

    /** Switch a PDF on or off for readers. Switched on for the first time, its readers are told. */
    public function setActive(User $by, Document $document, bool $active): Document
    {
        $this->assertManagesDocument($by, $document);

        if ($active && $document->isBook() && ! $document->isReadyBook()) {
            throw DomainRefusal::forField('document', __('This flip book is not ready yet. Upload all its pages and save its contents first.'));
        }

        if ($document->is_active === $active) {
            return $document;
        }

        $this->write(fn () => $document->forceFill(['is_active' => $active])->save());

        if ($active && $document->notified_at === null) {
            $this->tell(new Collection([$document]));
        }

        return $document;
    }

    /** Move a PDF one place up (-1) or down (+1) among the PDFs of its topic, chapter or subject. */
    public function moveDocument(User $by, Document $document, int $step): void
    {
        $this->assertManagesDocument($by, $document);

        $this->move($document, $this->siblings($document->subject_id, $document->chapter_id, $document->topic_id), $step);
    }

    /** Soft delete. The file stays on disk while any row points at it. */
    public function removeDocument(User $by, Document $document): void
    {
        $this->assertManagesDocument($by, $document);

        $this->write(fn () => $document->delete());
    }

    // -------------------------------------------------------------- checks

    /**
     * The subject, chapter and topic a PDF is going to, checked (plan 3.3,
     * 6.2):
     *  - a class subject's PDF has a chapter of that subject, and its topic -
     *    when it has one; none is a "Whole chapter" PDF (Q11) - is of that
     *    chapter;
     *  - a general subject's PDF sits on the subject (no chapter), on a
     *    chapter of that subject (no topic), or on a topic of that chapter.
     *
     * $wholeSubject: a book may also sit on a class subject itself ("Whole
     * book", elibrary-flipbook-plan.md 3.1) - chapter and topic empty. PDFs
     * keep the rules above.
     *
     * @param  array{subject_id: int, chapter_id?: ?int, topic_id?: ?int}  $target
     * @return array{0: Subject, 1: ?int, 2: ?int}
     */
    public function checkTarget(User $by, array $target, bool $wholeSubject = false): array
    {
        $subject = Subject::query()->find($target['subject_id']);

        if ($subject === null) {
            throw DomainRefusal::forField('subject', __('This book is not there any more. Reload the page.'));
        }

        $chapterId = $target['chapter_id'] ?? null;
        $topicId = $target['topic_id'] ?? null;

        if ($subject->isGeneral()) {
            if (! $this->scope->canManageGeneral($by)) {
                throw DomainRefusal::forField('subject', __('You are not allowed to upload PDFs to general books.'));
            }
        } else {
            $this->assertManagesSubject($by, $subject);

            if ($chapterId === null && ! $wholeSubject) {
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

    /**
     * Whether this person may work under this subject - its chapters and
     * topics: elibrary.manage for a class subject, elibrary.general for a
     * general one. 403 when not.
     */
    public function assertManagesSubject(User $by, Subject $subject): void
    {
        $may = $subject->isGeneral() ? $this->scope->canManageGeneral($by) : $this->scope->canManageClassSubjects($by);

        abort_unless($may, 403, $subject->isGeneral()
            ? __('You are not allowed to change general books.')
            : __('You are not allowed to change class books.'));
    }

    /** Whether this person may work on this PDF; 403 when not. */
    public function assertManagesDocument(User $by, Document $document): void
    {
        abort_unless($this->scope->canManageDocument($by, $document), 403, __('You are not allowed to change this PDF.'));
    }

    /**
     * At least one "who can read it" tick.
     *
     * @param  array<string, mixed>  $meta
     */
    public function checkReaders(array $meta): void
    {
        if (empty($meta['for_staff']) && empty($meta['for_parents']) && empty($meta['for_students'])) {
            throw DomainRefusal::forField('readers', __('Tick at least one: staff, parents or students.'));
        }
    }

    private function chapterOf(Topic $topic): Chapter
    {
        return Chapter::withTrashed()->findOrFail($topic->chapter_id);
    }

    private function subjectOf(Chapter $chapter): Subject
    {
        return Subject::withTrashed()->findOrFail($chapter->subject_id);
    }

    // ------------------------------------------------------------- helpers

    /**
     * The PDFs sharing one place, for ordering.
     *
     * @return Builder<Document>
     */
    private function siblings(int $subjectId, ?int $chapterId, ?int $topicId): Builder
    {
        return Document::query()
            ->where('subject_id', $subjectId)
            ->when($chapterId === null, fn (Builder $q) => $q->whereNull('chapter_id'), fn (Builder $q) => $q->where('chapter_id', $chapterId))
            ->when($topicId === null, fn (Builder $q) => $q->whereNull('topic_id'), fn (Builder $q) => $q->where('topic_id', $topicId));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $siblings
     */
    private function nextOrder(Builder $siblings): int
    {
        return ((int) $siblings->max('sort_order')) + 1;
    }

    /**
     * Move a row one place among its siblings: they are numbered 1, 2, 3 ...
     * in their order now, then it swaps with its neighbour.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $siblings
     */
    private function move(Model $row, Builder $siblings, int $step): void
    {
        $step = $step < 0 ? -1 : 1;

        $this->write(function () use ($row, $siblings, $step) {
            $rows = $siblings->orderBy('sort_order')->orderBy('id')->lockForUpdate()->get()->values();
            $at = $rows->search(fn (Model $r) => $r->getKey() === $row->getKey());

            if ($at === false || ! isset($rows[$at + $step])) {
                return;
            }

            $ids = $rows->map(fn (Model $r) => $r->getKey())->all();
            [$ids[$at], $ids[$at + $step]] = [$ids[$at + $step], $ids[$at]];

            foreach ($ids as $i => $id) {
                $model = $rows->first(fn (Model $r) => $r->getKey() === $id);

                if ($model !== null && (int) $model->getAttribute('sort_order') !== $i + 1) {
                    $model->forceFill(['sort_order' => $i + 1])->save();
                }
            }
        });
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

    /** @param  Collection<int, Document>  $documents */
    private function tell(Collection $documents): void
    {
        if ($documents->isEmpty()) {
            return;
        }

        app(ElibraryNotifier::class)->added($documents);
    }

    /** "1 book", "3 books" - "no books" never shows: only called with some. */
    private static function booksLabel(int $books): string
    {
        return trans_choice('{0}no flip books|{1}1 flip book|[2,*]:count flip books', $books, ['count' => $books]);
    }

    private static function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
