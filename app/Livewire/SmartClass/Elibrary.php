<?php

namespace App\Livewire\SmartClass;

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\SmartClass\ElibraryCatalogue;
use App\Services\SmartClass\ElibraryShelf;
use App\Support\Access\ElibraryScope;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * E-library, the read screen (docs/design/smart-class-elibrary-plan.md 3.3,
 * 9.3; E7.1-E7.4, E7.8, E13.7).
 *
 * Two tabs, the same words as Manage:
 *  - Class subjects: Class (the E-library's own classes - the same list for
 *    everybody, the first one picked) -> subject cards -> chapters -> the
 *    chapter's whole-chapter PDFs and its topics with their PDFs.
 *  - General subjects: subject cards -> the subject's chapters (if it has
 *    any) and its own PDFs as a cover grid -> a chapter as above. No class.
 * A search box over the titles of the tab that is open.
 *
 * Thin (ADR-002): the classes, subjects and PDFs are ElibraryCatalogue's -
 * the same answers the app gets - and the chapter shelf and the tab search
 * are ElibraryShelf's. Both start from ElibraryScope::readableDocuments(). A
 * PDF opens in the full page viewer, which checks again on its own. A book
 * made from a book zip is listed with an "App only" badge and no link: it is
 * read in the mobile app only (elibrary-flipbook-plan.md 6.2, Q8).
 *
 * Where the reader is lives in the URL, so Back and a bookmark work, and a
 * notification can open the right place: ?tab=class|general&class=&subject=
 * &chapter=&topic= (only the ids it has).
 */
class Elibrary extends Component
{
    public const CLASS_TAB = 'class';

    public const GENERAL_TAB = 'general';

    #[Url]
    public string $tab = self::CLASS_TAB;

    /** The E-library class picked (sc_classes.id). */
    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'subject')]
    public ?int $subjectId = null;

    #[Url(as: 'chapter')]
    public ?int $chapterId = null;

    /**
     * A topic to bring into view on the chapter's shelf - the "new PDF"
     * notification links here (?topic=). Only a pointer: the whole chapter
     * is still shown.
     */
    #[Url(as: 'topic')]
    public ?int $topicId = null;

    #[Url(as: 'q')]
    public string $search = '';

    public function mount(ElibraryCatalogue $catalogue): void
    {
        abort_unless(app(ElibraryScope::class)->canReadAny($this->user()), 403);

        if (! in_array($this->tab, [self::CLASS_TAB, self::GENERAL_TAB], true)) {
            $this->tab = self::CLASS_TAB;
        }

        // A class from the address that is not on the list (removed or
        // switched off) is dropped; with none, the first class is picked.
        $picker = $catalogue->picker($this->user());
        $ids = array_column($picker['options'], 'id');

        if ($this->classId === null || ! in_array($this->classId, $ids, true)) {
            $this->classId = $picker['selected_id'];
        }

        // A topic without its chapter: the topic's chapter is the one opened.
        if ($this->topicId !== null && $this->chapterId === null) {
            try {
                $this->chapterId = $catalogue->readableTopic($this->user(), $this->topicId)->chapter_id;
            } catch (ModelNotFoundException) {
                $this->topicId = null;
            }
        }
    }

    public function setTab(string $tab): void
    {
        if (! in_array($tab, [self::CLASS_TAB, self::GENERAL_TAB], true) || $tab === $this->tab) {
            return;
        }

        $this->tab = $tab;
        $this->subjectId = null;
        $this->chapterId = null;
        $this->topicId = null;
        $this->search = '';
    }

    /** A new class empties the subject and chapter under it. */
    public function updatedClassId(): void
    {
        $this->subjectId = null;
        $this->chapterId = null;
        $this->topicId = null;
    }

    public function openSubject(int $subjectId): void
    {
        $this->subjectId = $subjectId;
        $this->chapterId = null;
        $this->topicId = null;
        $this->search = '';
    }

    public function openChapter(int $chapterId): void
    {
        $this->chapterId = $chapterId;
        $this->topicId = null;
        $this->search = '';
    }

    /** Back up the trail: to the subjects, or to the subject's chapters. */
    public function backTo(string $level): void
    {
        if ($level === 'subjects') {
            $this->subjectId = null;
            $this->chapterId = null;
            $this->topicId = null;
        } elseif ($level === 'chapters') {
            $this->chapterId = null;
            $this->topicId = null;
        }
    }

    public function clearSearch(): void
    {
        $this->search = '';
    }

    #[Layout('components.layouts.app')]
    public function render(ElibraryCatalogue $catalogue, ElibraryShelf $shelf): View
    {
        $user = $this->user();
        $general = $this->tab === self::GENERAL_TAB;
        $picker = $catalogue->picker($user);
        $class = $general ? null : $this->currentClass($catalogue);
        $classId = $class?->id;
        $browsing = trim($this->search) === '';

        $subject = $this->openSubjectModel($catalogue, $general, $classId);
        $chapter = $subject !== null && $this->chapterId !== null
            ? $this->openChapterModel($catalogue, $user, $subject)
            : null;
        $onSubject = $browsing && $subject !== null && $chapter === null;

        return view('livewire.smart-class.elibrary', [
            'general' => $general,
            'picker' => $picker,
            'currentClassId' => $classId,
            'subject' => $subject,
            'chapter' => $chapter,
            'searching' => ! $browsing,
            'results' => $browsing ? collect() : $shelf->search($user, $this->search, $general, $classId),
            'subjects' => $browsing && $subject === null ? $this->subjects($catalogue, $user, $general, $classId) : collect(),
            'chapters' => $onSubject ? $shelf->chaptersWithBooks($user, $subject) : collect(),
            'shelf' => $browsing && $chapter !== null ? $shelf->chapterShelf($user, $chapter) : null,
            'focusTopicId' => $chapter !== null ? $this->topicId : null,
            // A general subject's own PDFs and books; a class subject's "Whole book" books (no chapter).
            'books' => $onSubject ? $catalogue->generalDocuments($user, $subject)->get()
                ->filter(fn (Document $doc) => $general || $doc->isBook())->values() : collect(),
            'trail' => $this->trail($class, $subject, $chapter),
        ]);
    }

    /** The E-library class picked, if it is still on the list. */
    private function currentClass(ElibraryCatalogue $catalogue): ?ElibraryClass
    {
        if ($this->classId === null) {
            return null;
        }

        try {
            return $catalogue->readableClass($this->classId);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /**
     * Subject cards: only subjects with a PDF for this person - a reader has
     * nothing to do with an empty shelf.
     *
     * @return Collection<int, Subject>
     */
    private function subjects(ElibraryCatalogue $catalogue, User $user, bool $general, ?int $classId): Collection
    {
        if ($general) {
            $subjects = $catalogue->generalSubjects($user);
        } elseif ($classId !== null) {
            $subjects = $catalogue->classSubjects($user, $classId);
        } else {
            return collect();
        }

        return $subjects->filter(fn (Subject $s) => (int) $s->getAttribute('documents_count') > 0)->values()->toBase();
    }

    private function openSubjectModel(ElibraryCatalogue $catalogue, bool $general, ?int $classId): ?Subject
    {
        if ($this->subjectId === null || (! $general && $classId === null)) {
            return null;
        }

        try {
            return $general
                ? $catalogue->generalSubject($this->subjectId)
                : $catalogue->classSubject($this->subjectId, (int) $classId);
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    private function openChapterModel(ElibraryCatalogue $catalogue, User $user, Subject $subject): ?Chapter
    {
        try {
            $chapter = $catalogue->readableChapter($user, (int) $this->chapterId);
        } catch (ModelNotFoundException) {
            return null;
        }

        return $chapter->subject_id === $subject->id ? $chapter : null;
    }

    /**
     * Where the reader is, for the line above the shelf: Class V / Maths / Ch 3.
     *
     * @return list<array{label: string, back: ?string}>
     */
    private function trail(?ElibraryClass $class, ?Subject $subject, ?Chapter $chapter): array
    {
        if ($subject === null) {
            return [];
        }

        $trail = [
            ['label' => $class === null ? __('General books') : $class->name, 'back' => 'subjects'],
            ['label' => $subject->name, 'back' => $chapter !== null ? 'chapters' : null],
        ];

        if ($chapter !== null) {
            $trail[] = ['label' => $chapter->label(), 'back' => null];
        }

        return $trail;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
