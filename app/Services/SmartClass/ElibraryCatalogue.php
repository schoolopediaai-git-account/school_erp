<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\ElibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What a reader finds on the E-library shelves
 * (docs/design/smart-class-elibrary-plan.md 3.3, 9.3, 10B): the E-library
 * classes, the subjects of a class or the general ones, a subject's chapters
 * and topics with how many PDFs each holds, and the PDFs themselves - always
 * only what this person may open (ElibraryScope::readableDocuments), so a
 * count never promises a PDF the list will not show.
 *
 * E-library classes are the E-library's own list (sc_classes), not the ERP's
 * classes, and every reader - staff, parent or student - sees every active
 * one (plan 3.3). The who-can-read ticks on each PDF still decide.
 *
 * Class subjects: Class -> Subject -> Chapter -> Topic, PDFs on a topic or on
 * the whole chapter. General subjects: Subject -> optional Chapter ->
 * optional Topic, PDFs on any of the three.
 *
 * The app's /api/v1/elibrary and the web read screen both call this
 * (ADR-002). A class, subject, chapter or topic that is switched off or
 * removed is "not found" - the same answer as one that never existed.
 */
class ElibraryCatalogue
{
    public function __construct(
        private readonly ElibraryScope $scope,
    ) {}

    /**
     * The E-library classes a reader picks from: every active one, in the
     * school's order.
     *
     * @return Collection<int, ElibraryClass>
     */
    public function classes(): Collection
    {
        return ElibraryClass::query()->active()->ordered()->get();
    }

    /**
     * An active E-library class, or not found.
     *
     * @throws ModelNotFoundException
     */
    public function readableClass(int $classId): ElibraryClass
    {
        return ElibraryClass::query()->active()->findOrFail($classId);
    }

    /**
     * The class picker of the E-library home - the same for everybody: the
     * E-library classes, the first one picked (null when there is none).
     *
     * @return array{kind: string, label: string, options: list<array{id: int, label: string}>, selected_id: ?int}
     */
    public function picker(User $user): array
    {
        $options = $this->classes()
            ->map(fn (ElibraryClass $class) => ['id' => (int) $class->id, 'label' => (string) $class->name])
            ->values()
            ->all();

        return [
            'kind' => 'class',
            'label' => __('Class'),
            'options' => $options,
            'selected_id' => $options[0]['id'] ?? null,
        ];
    }

    /** Whether the Class subjects tab has anything in it: an active class subject in an active class. */
    public function hasClassSubjects(User $user): bool
    {
        return $this->classSubjectsQuery()->exists();
    }

    /** Whether the General subjects tab has anything in it. */
    public function hasGeneralSubjects(): bool
    {
        return Subject::query()->active()->general()->exists();
    }

    /**
     * An E-library class's subjects, each with chapters_count and
     * documents_count (every PDF of the subject this person may open). An
     * unknown or switched-off class has none.
     *
     * @return Collection<int, Subject>
     */
    public function classSubjects(User $user, int $classId): Collection
    {
        $subjects = $this->classSubjectsQuery()->forClass($classId)->ordered()->get();

        return $this->withCounts($user, $subjects);
    }

    /**
     * The general subjects, each with chapters_count, documents_count (every
     * PDF of the subject this person may open, on it or under a chapter) and
     * subject_documents_count (the ones straight on the subject).
     *
     * @return Collection<int, Subject>
     */
    public function generalSubjects(User $user): Collection
    {
        $subjects = Subject::query()->active()->general()->ordered()->get();

        return $this->withCounts($user, $subjects);
    }

    /**
     * A subject a reader may open, either kind: switched on, and a class
     * subject's class switched on too. Not found otherwise.
     *
     * @throws ModelNotFoundException
     */
    public function subject(int $subjectId): Subject
    {
        return Subject::query()->active()
            ->where(fn (Builder $q) => $q->whereNull('sc_class_id')
                ->orWhereHas('elibraryClass', fn (Builder $c) => $c->where('is_active', true)))
            ->findOrFail($subjectId);
    }

    /**
     * A class subject of this E-library class; not found otherwise.
     *
     * @throws ModelNotFoundException
     */
    public function classSubject(int $subjectId, int $classId): Subject
    {
        $subject = $this->subject($subjectId);

        if ($subject->sc_class_id !== $classId) {
            throw (new ModelNotFoundException)->setModel(Subject::class, [$subjectId]);
        }

        return $subject;
    }

    /**
     * A general subject; not found for a class subject or one switched off.
     *
     * @throws ModelNotFoundException
     */
    public function generalSubject(int $subjectId): Subject
    {
        return Subject::query()->active()->general()->findOrFail($subjectId);
    }

    /**
     * A subject's chapters, each with its topics, the PDFs per topic
     * (documents_count) and the PDFs on the chapter with no topic
     * (whole_chapter_count). Class and general subjects alike.
     *
     * @return Collection<int, Chapter>
     */
    public function chapters(User $user, Subject $subject): Collection
    {
        $chapters = Chapter::query()->active()
            ->where('subject_id', $subject->id)
            ->with(['topics' => fn ($q) => $q->active()->ordered()])
            ->ordered()
            ->get();

        if ($chapters->isEmpty()) {
            return $chapters;
        }

        $counts = $this->readable($user)
            ->whereIn('sc_documents.chapter_id', $chapters->modelKeys())
            ->selectRaw('sc_documents.chapter_id, sc_documents.topic_id, COUNT(*) AS n')
            ->groupBy('sc_documents.chapter_id', 'sc_documents.topic_id')
            ->toBase()
            ->get();

        $whole = [];
        $perTopic = [];

        foreach ($counts as $row) {
            if ($row->topic_id === null) {
                $whole[(int) $row->chapter_id] = (int) $row->n;
            } else {
                $perTopic[(int) $row->topic_id] = (int) $row->n;
            }
        }

        return $chapters->each(function (Chapter $chapter) use ($whole, $perTopic) {
            $chapter->setAttribute('whole_chapter_count', $whole[$chapter->id] ?? 0);
            $chapter->topics->each(
                fn (Topic $topic) => $topic->setAttribute('documents_count', $perTopic[$topic->id] ?? 0),
            );
        });
    }

    /**
     * A chapter a reader may open: switched on, under a subject they may
     * open (subject()). The reading ability is the caller's to have asked.
     *
     * @throws ModelNotFoundException
     */
    public function readableChapter(User $user, int $chapterId): Chapter
    {
        $chapter = Chapter::query()->active()->find($chapterId);

        if ($chapter === null) {
            throw (new ModelNotFoundException)->setModel(Chapter::class, [$chapterId]);
        }

        try {
            $this->subject($chapter->subject_id);
        } catch (ModelNotFoundException) {
            throw (new ModelNotFoundException)->setModel(Chapter::class, [$chapterId]);
        }

        return $chapter;
    }

    /**
     * A topic a reader may open: switched on, under a chapter they may open.
     *
     * @throws ModelNotFoundException
     */
    public function readableTopic(User $user, int $topicId): Topic
    {
        $topic = Topic::query()->active()->find($topicId);

        if ($topic === null) {
            throw (new ModelNotFoundException)->setModel(Topic::class, [$topicId]);
        }

        try {
            $this->readableChapter($user, $topic->chapter_id);
        } catch (ModelNotFoundException) {
            throw (new ModelNotFoundException)->setModel(Topic::class, [$topicId]);
        }

        return $topic;
    }

    /**
     * The PDFs on a chapter with no topic ("Whole chapter").
     *
     * @return Collection<int, Document>
     */
    public function chapterDocuments(User $user, Chapter $chapter): Collection
    {
        return $this->readable($user)
            ->where('sc_documents.chapter_id', $chapter->id)
            ->whereNull('sc_documents.topic_id')
            ->ordered()
            ->get();
    }

    /**
     * A topic's PDFs.
     *
     * @return Collection<int, Document>
     */
    public function topicDocuments(User $user, Topic $topic): Collection
    {
        return $this->readable($user)
            ->where('sc_documents.topic_id', $topic->id)
            ->ordered()
            ->get();
    }

    /**
     * A general subject's own PDFs - straight on the subject, not under a
     * chapter - searched by title, author or language. A query, for the
     * caller to page.
     *
     * @return Builder<Document>
     */
    public function generalDocuments(User $user, Subject $subject, string $search = ''): Builder
    {
        $search = trim($search);

        return $this->readable($user)
            ->where('sc_documents.subject_id', $subject->id)
            ->whereNull('sc_documents.chapter_id')
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '\\%_').'%';

                $q->where(fn (Builder $any) => $any
                    ->where('sc_documents.title', 'like', $like)
                    ->orWhere('sc_documents.author', 'like', $like)
                    ->orWhere('sc_documents.language', 'like', $like));
            })
            ->ordered();
    }

    /**
     * A PDF this person may open - as a reader, or as one who manages it -
     * or not found: a PDF they may not open answers the same as one that
     * never existed.
     *
     * @throws ModelNotFoundException
     */
    public function openableDocument(User $user, int $documentId): Document
    {
        $document = Document::query()->find($documentId);

        if ($document === null
            || ! ($this->scope->canRead($user, $document) || $this->scope->canManageDocument($user, $document))) {
            throw (new ModelNotFoundException)->setModel(Document::class, [$documentId]);
        }

        return $document;
    }

    /** @return Builder<Document> */
    private function readable(User $user): Builder
    {
        return $this->scope->readableDocuments(Document::query(), $user);
    }

    /**
     * Active class subjects whose E-library class is active.
     *
     * @return Builder<Subject>
     */
    private function classSubjectsQuery(): Builder
    {
        return Subject::query()->active()->classSubjects()
            ->whereHas('elibraryClass', fn (Builder $c) => $c->where('is_active', true));
    }

    /**
     * chapters_count, documents_count and subject_documents_count on each
     * subject - three grouped queries for the lot.
     *
     * @param  Collection<int, Subject>  $subjects
     * @return Collection<int, Subject>
     */
    private function withCounts(User $user, Collection $subjects): Collection
    {
        if ($subjects->isEmpty()) {
            return $subjects;
        }

        $ids = $subjects->modelKeys();

        $chapters = Chapter::query()->active()
            ->whereIn('subject_id', $ids)
            ->selectRaw('subject_id, COUNT(*) AS n')
            ->groupBy('subject_id')
            ->pluck('n', 'subject_id');

        $documents = $this->readable($user)
            ->whereIn('sc_documents.subject_id', $ids)
            ->selectRaw('sc_documents.subject_id, COUNT(*) AS n')
            ->groupBy('sc_documents.subject_id')
            ->pluck('n', 'subject_id');

        $own = $this->readable($user)
            ->whereIn('sc_documents.subject_id', $ids)
            ->whereNull('sc_documents.chapter_id')
            ->selectRaw('sc_documents.subject_id, COUNT(*) AS n')
            ->groupBy('sc_documents.subject_id')
            ->pluck('n', 'subject_id');

        return $subjects->each(function (Subject $subject) use ($chapters, $documents, $own) {
            $subject->setAttribute('chapters_count', (int) ($chapters[$subject->id] ?? 0));
            $subject->setAttribute('documents_count', (int) ($documents[$subject->id] ?? 0));
            $subject->setAttribute('subject_documents_count', (int) ($own[$subject->id] ?? 0));
        });
    }
}
