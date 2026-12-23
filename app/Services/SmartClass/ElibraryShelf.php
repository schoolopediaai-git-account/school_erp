<?php

namespace App\Services\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Support\Access\ElibraryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The web read screen's two extras over ElibraryCatalogue
 * (docs/design/smart-class-elibrary-plan.md 3.3, 9.3): one chapter laid out
 * as a shelf - whole-chapter PDFs, then each topic with its PDFs - and a
 * search over the titles of one whole tab. Everything else the screen shows comes
 * from ElibraryCatalogue, the same answers the app gets (ADR-002).
 *
 * Both start from ElibraryScope::readableDocuments(), so the screen never
 * lists a PDF the file route would then refuse.
 */
class ElibraryShelf
{
    /** Search results on one screen; the reader types more to narrow it. */
    public const SEARCH_LIMIT = 50;

    public function __construct(
        private readonly ElibraryScope $scope,
        private readonly ElibraryCatalogue $catalogue,
    ) {}

    /**
     * A chapter's shelf for this person: its whole-chapter PDFs, then each
     * topic that has a PDF for them, with those PDFs. One query for the PDFs.
     *
     * @return array{whole: Collection<int, Document>, topics: list<array{topic: Topic, documents: Collection<int, Document>}>}
     */
    public function chapterShelf(User $user, Chapter $chapter): array
    {
        $documents = $this->scope->readableDocuments(Document::query(), $user)
            ->where('sc_documents.chapter_id', $chapter->id)
            ->ordered()
            ->get()
            ->toBase();

        $byTopic = $documents->whereNotNull('topic_id')->groupBy('topic_id');

        $topics = Topic::query()->active()
            ->where('chapter_id', $chapter->id)
            ->whereKey($byTopic->keys()->all() ?: [0])
            ->ordered()
            ->get()
            ->map(fn (Topic $topic) => ['topic' => $topic, 'documents' => $byTopic->get($topic->id, collect())->values()])
            ->values()
            ->all();

        return [
            'whole' => $documents->whereNull('topic_id')->values(),
            'topics' => $topics,
        ];
    }

    /**
     * PDFs whose title has the words typed, on one tab: every general
     * subject (on the subject, a chapter or a topic), or the class subjects
     * of one E-library class. Each comes with its subject, chapter and topic,
     * to show where it sits.
     *
     * @return Collection<int, Document>
     */
    public function search(User $user, string $term, bool $general, ?int $classId): Collection
    {
        $term = trim($term);

        if ($term === '' || (! $general && $classId === null)) {
            return collect();
        }

        $like = '%'.addcslashes($term, '\\%_').'%';

        return $this->scope->readableDocuments(Document::query(), $user)
            ->where('sc_documents.title', 'like', $like)
            ->when(
                $general,
                fn (Builder $q) => $q->general(),
                fn (Builder $q) => $q->inClass((int) $classId),
            )
            ->with(['subject', 'chapter', 'topic'])
            ->orderBy('sc_documents.title')
            ->limit(self::SEARCH_LIMIT)
            ->get()
            ->toBase();
    }

    /**
     * The chapters of a subject - class or general - that hold a PDF for
     * this person (the catalogue lists every chapter, the app shows empty
     * ones greyed).
     *
     * @return Collection<int, Chapter> each with documents_count: whole-chapter + topic PDFs
     */
    public function chaptersWithBooks(User $user, Subject $subject): Collection
    {
        return $this->catalogue->chapters($user, $subject)
            ->each(fn (Chapter $chapter) => $chapter->setAttribute(
                'documents_count',
                (int) $chapter->getAttribute('whole_chapter_count') + (int) $chapter->topics->sum(fn (Topic $t) => (int) $t->getAttribute('documents_count')),
            ))
            ->filter(fn (Chapter $chapter) => $chapter->getAttribute('documents_count') > 0)
            ->values()
            ->toBase();
    }

    /**
     * A subject's card colour, if it is a plain colour code (#rgb ... #rrggbbaa);
     * anything else is ignored and the card keeps the brand colour.
     */
    public static function colour(?string $colour): ?string
    {
        return $colour !== null && preg_match('/^#[0-9a-fA-F]{3,8}$/', $colour) === 1 ? $colour : null;
    }
}
