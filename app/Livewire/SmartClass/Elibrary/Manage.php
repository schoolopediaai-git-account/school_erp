<?php

namespace App\Livewire\SmartClass\Elibrary;

use App\Exceptions\DomainRefusal;
use App\Http\Requests\SmartClass\ElibraryChapterRequest;
use App\Http\Requests\SmartClass\ElibraryClassRequest;
use App\Http\Requests\SmartClass\ElibraryDocumentRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\Chat\ChatFiles;
use App\Services\SmartClass\ElibraryFiles;
use App\Services\SmartClass\ElibraryManager;
use App\Services\SmartClass\ElibraryTree;
use App\Services\SmartClass\SmartClassSubjects;
use App\Services\SmartClass\SubjectIcons;
use App\Support\Access\ElibraryScope;
use App\Support\SmartClass\MainNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Smart class -> Manage E-library (docs/design/smart-class-elibrary-plan.md
 * 3.3, 9.2; E13.4-E13.6, E15.1). Laid out like a file explorer: two tabs,
 * each a tree of folders with the PDFs as files.
 *
 *  - Class subjects: Classes -> Subjects -> Chapters -> Topics.
 *  - General subjects: Subjects -> Chapters -> Topics.
 *
 * What is open (the selected folder) is in the address bar: tab, class,
 * subject, chapter, topic. The right side lists what is inside it - folders
 * first, then its own PDFs: a chapter's PDFs are "whole chapter" PDFs, a
 * general subject's own PDFs sit straight under it. An upload goes into the
 * open folder (a general subject, a chapter or a topic).
 *
 * The tree on the left is drawn by Alpine (resources/js/elibrary-explorer.js)
 * from ElibraryTree: sent in the page on the first load and pushed again
 * (the elibrary-tree event) after every change, so a click on the tree costs
 * one small request. Only the classes and subjects come whole; a subject's
 * chapters and topics come when it is unfolded (loadBranch), found by the
 * search (searchTree) or open - so a big E-library never travels at once.
 *
 * Who may:
 *  - smartclass.subjects: add, edit, re-order, switch off and remove the
 *    E-library classes and the subjects of both kinds (this page took over
 *    Smart class -> Subjects);
 *  - elibrary.manage: chapters, topics and PDFs of class subjects;
 *  - elibrary.general: chapters, topics and PDFs of general subjects.
 * A tab shows to whoever may do something on it. Every form is a drawer.
 * Thin (ADR-002): the rules and checks are SmartClassSubjects',
 * ElibraryManager's and ElibraryFiles'; the tree is ElibraryTree's; the form
 * rules are the requests'.
 */
class Manage extends Component
{
    use InteractsWithToasts, ManageBooks, WithFileUploads;

    public const TAB_CLASS = 'class';

    public const TAB_GENERAL = 'general';

    /** The folder kinds, as the tree and the row menus name them. */
    public const TYPES = ['class', 'subject', 'chapter', 'topic'];

    #[Url]
    public string $tab = self::TAB_CLASS;

    /** The open folder's E-library class (class subjects tab). */
    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $subject = null;

    #[Url]
    public ?int $chapter = null;

    #[Url]
    public ?int $topic = null;

    /** Where this person's upload settings are kept between uploads (their own, for this login). */
    public const UPLOAD_SETTINGS = 'elibrary.upload_settings';

    /** Which drawer is open: class, subject, chapter, topic, upload (the upload box), settings, edit, replace, book (Upload book zip), contents (Check contents) - or none. */
    public ?string $drawer = null;

    /** The class, subject, chapter, topic or PDF the open drawer changes; null when adding. */
    public ?int $editingId = null;

    /** @var array{name: string, is_active: bool} */
    public array $classForm = ['name' => '', 'is_active' => true];

    /** @var array{name: string, short_name: string, colour: string, is_active: bool} */
    public array $subjectForm = ['name' => '', 'short_name' => '', 'colour' => '', 'is_active' => true];

    /** @var array{number: string, name: string, is_active: bool} */
    public array $chapterForm = ['number' => '', 'name' => '', 'is_active' => true];

    /** @var array{name: string, is_active: bool} */
    public array $topicForm = ['name' => '', 'is_active' => true];

    /** @var array<int, TemporaryUploadedFile> */
    public array $files = [];

    /** @var array<int, string> one title per file, the file's name to start with */
    public array $titles = [];

    /** @var array{title: string, author: string, language: string, for_staff: bool, for_parents: bool, for_students: bool, is_active: bool} */
    public array $doc = [];

    public ?TemporaryUploadedFile $cover = null;

    /** @var array{for_staff: bool, for_parents: bool, for_students: bool, is_active: bool} the Upload settings drawer */
    public array $settingsForm = [];

    public bool $removeCover = false;

    /** A new subject logo (E14.1), picked in the subject drawer. */
    public ?TemporaryUploadedFile $logo = null;

    /** Take the subject's logo off when it is saved. */
    public bool $removeLogo = false;

    public ?TemporaryUploadedFile $replacement = null;

    /** The subjects whose chapters and topics the browser has (unfolded or found); the open one always comes too. */
    #[Locked]
    public array $branches = [];

    /** Put the tree in this response: in the page on the first load, as the elibrary-tree event after a change. Not kept between requests. */
    protected bool $embedTree = false;

    protected bool $pushTree = false;

    public function mount(): void
    {
        abort_unless(Gate::any(['elibrary.manage', 'elibrary.general', 'smartclass.subjects']), 403);
        abort_unless($this->canTab(self::TAB_CLASS) || $this->canTab(self::TAB_GENERAL), 403);

        if (! $this->canTab($this->tab)) {
            $this->tab = $this->canTab(self::TAB_CLASS) ? self::TAB_CLASS : self::TAB_GENERAL;
        }

        $this->resetDoc();
        $this->embedTree = true;
    }

    // ------------------------------------------------------------ choosing

    public function updatedTab(): void
    {
        if (! $this->canTab($this->tab)) {
            $this->tab = $this->canTab(self::TAB_CLASS) ? self::TAB_CLASS : self::TAB_GENERAL;
        }

        $this->class = $this->subject = $this->chapter = $this->topic = null;
        $this->branches = [];
        $this->closeDrawer();
        $this->pushTree = true;
    }

    /**
     * A subject unfolded in the tree: its chapters and topics, for the
     * browser to put under it. Kept in the tree sent after a change.
     *
     * @return list<array<string, mixed>>
     */
    #[Renderless]
    public function loadBranch(int $subject, ElibraryTree $trees): array
    {
        return $this->branchesFor([$subject], $trees)[$subject] ?? [];
    }

    /**
     * The tree's search: the subjects of this tab with a chapter or topic
     * whose name has the words, with their chapters and topics - so the
     * browser can show the matches inside them.
     *
     * @return array<int, list<array<string, mixed>>> subject id => its chapters
     */
    #[Renderless]
    public function searchTree(string $words, ElibraryTree $trees): array
    {
        if (! ($this->tab === self::TAB_GENERAL ? $this->canGeneralContent() : $this->canClassContent())) {
            return [];
        }

        return $this->branchesFor($trees->subjectsMatching($this->tab === self::TAB_GENERAL, mb_substr($words, 0, 100)), $trees);
    }

    /**
     * @param  list<int>  $subjects
     * @return array<int, list<array<string, mixed>>>
     */
    private function branchesFor(array $subjects, ElibraryTree $trees): array
    {
        $general = $this->tab === self::TAB_GENERAL;

        if ($subjects === [] || ! ($general ? $this->canGeneralContent() : $this->canClassContent())) {
            return [];
        }

        $nodes = $trees->build($general, true, null, $subjects);
        $found = [];

        foreach ($subjects as $id) {
            $node = self::findNode($nodes, 'subject', $id);

            if ($node !== null) {
                $found[$id] = $this->treeForBrowser($node['kids']);
            }
        }

        // The latest 40 stay with the page (newest last), so the tree sent after a change keeps them.
        $this->branches = array_slice(array_values(array_unique([...array_diff($this->branches, array_keys($found)), ...array_keys($found)])), -40);

        return $found;
    }

    /**
     * Open a folder - from the tree, the address bar or the list. Its whole
     * path is looked up, so the address bar always says the truth; one that
     * has gone (removed in another window) leaves things as they were.
     */
    public function open(string $type, int $id): void
    {
        $this->closeDrawer();
        $general = $this->tab === self::TAB_GENERAL;

        if (in_array($type, ['chapter', 'topic'], true)) {
            abort_unless($general ? $this->canGeneralContent() : $this->canClassContent(), 403);
        }

        $topic = $type === 'topic' ? Topic::query()->find($id) : null;
        $chapter = match ($type) {
            'topic' => $topic === null ? null : Chapter::query()->find($topic->chapter_id),
            'chapter' => Chapter::query()->find($id),
            default => null,
        };
        $subject = match ($type) {
            'topic', 'chapter' => $chapter === null ? null : Subject::query()->find($chapter->subject_id),
            'subject' => Subject::query()->find($id),
            default => null,
        };
        $class = match ($type) {
            'class' => $general ? null : ElibraryClass::query()->find($id),
            default => $subject === null || $subject->sc_class_id === null ? null : ElibraryClass::query()->find($subject->sc_class_id),
        };

        $found = match ($type) {
            'class' => $class !== null,
            'subject', 'chapter', 'topic' => $subject !== null && $subject->isGeneral() === $general && ($general || $class !== null)
                && ($type === 'subject' || $chapter !== null) && ($type !== 'topic' || $topic !== null),
            default => false,
        };

        if (! $found) {
            $this->gone();

            return;
        }

        $this->class = $class?->id;
        $this->subject = $subject?->id;
        $this->chapter = $chapter?->id;
        $this->topic = $topic?->id;
    }

    /** The top of the tab: every class (or every general subject). */
    public function openTop(): void
    {
        $this->closeDrawer();
        $this->class = $this->subject = $this->chapter = $this->topic = null;
    }

    /** One folder up (the Back arrow). */
    public function openUp(): void
    {
        $this->closeDrawer();

        if ($this->topic !== null) {
            $this->topic = null;
        } elseif ($this->chapter !== null) {
            $this->chapter = null;
        } elseif ($this->subject !== null) {
            $this->subject = null;
        } else {
            $this->class = null;
        }
    }

    private function gone(): void
    {
        $this->toastError(__('That folder is not there any more. The list has been brought up to date.'));
        $this->pushTree = true;
    }

    // ------------------------------------------------------------- drawers

    public function closeDrawer(): void
    {
        $this->drawer = null;
        $this->editingId = null;
        $this->classForm = ['name' => '', 'is_active' => true];
        $this->subjectForm = ['name' => '', 'short_name' => '', 'colour' => '', 'is_active' => true];
        $this->chapterForm = ['number' => '', 'name' => '', 'is_active' => true];
        $this->topicForm = ['name' => '', 'is_active' => true];
        $this->files = [];
        $this->titles = [];
        $this->cover = null;
        $this->removeCover = false;
        $this->logo = null;
        $this->removeLogo = false;
        $this->replacement = null;
        $this->settingsForm = [];
        $this->bookMode = null;
        $this->bookProblem = null;
        $this->bookLines = [];
        $this->contentsPagesText = '';
        $this->bookLeft = [];
        $this->resetDoc();
        $this->resetErrorBag();
    }

    public function addClass(): void
    {
        $this->authorizeLists();
        $this->closeDrawer();
        $this->drawer = 'class';
    }

    public function editClass(int $id): void
    {
        $this->authorizeLists();
        $class = ElibraryClass::query()->findOrFail($id);
        $this->closeDrawer();
        $this->drawer = 'class';
        $this->editingId = $class->id;
        $this->classForm = ['name' => $class->name, 'is_active' => $class->is_active];
    }

    public function addSubject(): void
    {
        $this->authorizeLists();
        $this->closeDrawer();
        $this->drawer = 'subject';
    }

    public function editSubject(int $id): void
    {
        $this->authorizeLists();
        $subject = $this->tabSubject($id);
        $this->closeDrawer();
        $this->drawer = 'subject';
        $this->editingId = $subject->id;
        $this->subjectForm = [
            'name' => $subject->name,
            'short_name' => (string) $subject->short_name,
            'colour' => (string) $subject->colour,
            'is_active' => $subject->is_active,
        ];
    }

    public function addChapter(): void
    {
        $this->closeDrawer();
        $this->drawer = 'chapter';
    }

    public function editChapter(int $id): void
    {
        $chapter = $this->ownChapter($id);
        $this->closeDrawer();
        $this->drawer = 'chapter';
        $this->editingId = $chapter->id;
        $this->chapterForm = ['number' => (string) $chapter->number, 'name' => $chapter->name, 'is_active' => $chapter->is_active];
    }

    public function addTopic(): void
    {
        $this->closeDrawer();
        $this->drawer = 'topic';
    }

    public function editTopic(int $id): void
    {
        $topic = $this->ownTopic($id);
        $this->closeDrawer();
        $this->drawer = 'topic';
        $this->editingId = $topic->id;
        $this->topicForm = ['name' => $topic->name, 'is_active' => $topic->is_active];
    }

    /**
     * Upload to what is picked: a topic, the whole chapter, or (general) the
     * subject itself. A small box with only the file picker: the PDFs go up
     * as soon as they are picked, with this person's Upload settings, each
     * titled from its file name (Edit changes the rest afterwards).
     */
    public function startUpload(): void
    {
        $this->closeDrawer();
        $this->drawer = 'upload';
    }

    /** Upload settings: who new PDFs are for and whether they show straight away. */
    public function uploadSettings(): void
    {
        $this->closeDrawer();
        $this->drawer = 'settings';
        $this->settingsForm = self::uploadSettingsNow();
    }

    public function saveUploadSettings(): void
    {
        $data = $this->validate([
            'settingsForm.for_staff' => ['boolean'],
            'settingsForm.for_parents' => ['boolean'],
            'settingsForm.for_students' => ['boolean'],
            'settingsForm.is_active' => ['boolean'],
        ])['settingsForm'];

        $settings = array_map(fn ($on) => (bool) $on, array_intersect_key($data + self::uploadSettingsNow(), self::uploadSettingsNow()));

        if (! $settings['for_staff'] && ! $settings['for_parents'] && ! $settings['for_students']) {
            $this->addError('settingsForm.readers', __('Tick at least one: Staff, Parents or Students.'));

            return;
        }

        session()->put(self::UPLOAD_SETTINGS, $settings);
        $this->toast(__('Upload settings saved. New PDFs use them.'));
        $this->closeDrawer();
    }

    /**
     * This person's upload settings: what they last saved, else everyone
     * reads and the PDF shows straight away.
     *
     * @return array{for_staff: bool, for_parents: bool, for_students: bool, is_active: bool}
     */
    public static function uploadSettingsNow(): array
    {
        $saved = session(self::UPLOAD_SETTINGS);
        $defaults = ['for_staff' => true, 'for_parents' => true, 'for_students' => true, 'is_active' => true];

        if (! is_array($saved)) {
            return $defaults;
        }

        foreach ($defaults as $key => $on) {
            $defaults[$key] = (bool) ($saved[$key] ?? $on);
        }

        return $defaults;
    }

    public function editDocument(int $id): void
    {
        $document = $this->ownDocument($id);
        $this->closeDrawer();
        $this->drawer = 'edit';
        $this->editingId = $document->id;
        $this->doc = [
            'title' => $document->title,
            'author' => (string) $document->author,
            'language' => (string) $document->language,
            'for_staff' => $document->for_staff,
            'for_parents' => $document->for_parents,
            'for_students' => $document->for_students,
            'is_active' => $document->is_active,
        ];
    }

    public function startReplace(int $id): void
    {
        $document = $this->ownDocument($id);
        $this->closeDrawer();
        $this->drawer = 'replace';
        $this->editingId = $document->id;
    }

    /** New files picked: each gets its file name as the title, which can then be changed. */
    public function updatedFiles(): void
    {
        $this->files = array_values($this->files);
        $this->titles = array_map(
            fn (TemporaryUploadedFile $file) => self::titleFrom($file->getClientOriginalName()),
            $this->files,
        );
        $this->resetErrorBag(['files', 'files.*', 'titles.*']);
    }

    public function dropFile(int $index): void
    {
        unset($this->files[$index], $this->titles[$index]);
        $this->files = array_values($this->files);
        $this->titles = array_values($this->titles);
    }

    /** Drop the logo just picked, before saving. */
    public function clearLogo(): void
    {
        $this->logo = null;
        $this->resetErrorBag('logo');
    }

    public function clearColour(): void
    {
        $this->subjectForm['colour'] = '';
    }

    // ------------------------------------------------ classes and subjects

    public function saveClass(SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $data = $this->validate(ElibraryClassRequest::classRules('classForm.'), [], ElibraryClassRequest::attributesFor('classForm.'));

        $this->attempt(function () use ($lists, $data) {
            $class = $lists->saveClass(
                $this->me(),
                $data['classForm'],
                $this->editingId === null ? null : ElibraryClass::query()->findOrFail($this->editingId),
            );

            $this->toast($this->editingId === null ? __(':name added.', ['name' => $class->name]) : __(':name saved.', ['name' => $class->name]));
            $this->closeDrawer();
        }, 'classForm.name');
    }

    public function moveClass(int $id, int $step, SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $class = ElibraryClass::query()->findOrFail($id);
        $this->attempt(fn () => $lists->moveClass($this->me(), $class, $step));
    }

    public function removeClass(int $id, SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $class = ElibraryClass::query()->findOrFail($id);

        $this->attempt(function () use ($lists, $class) {
            $lists->removeClass($this->me(), $class);
            $this->toast(__(':name removed.', ['name' => $class->name]));

            if ($this->class === $class->id) {
                $this->class = $this->subject = $this->chapter = $this->topic = null;
            }

            $this->closeDrawer();
        });
    }

    public function saveSubject(SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $data = $this->validate(
            ElibraryClassRequest::subjectRules('subjectForm.') + ElibraryClassRequest::logoRules(),
            ElibraryClassRequest::messagesFor('subjectForm.') + ElibraryClassRequest::logoMessages(),
            ElibraryClassRequest::attributesFor('subjectForm.'),
        );

        $general = $this->tab === self::TAB_GENERAL;

        if (! $general && $this->class === null && $this->editingId === null) {
            $this->toastError(__('Please select a class.'));

            return;
        }

        $this->attempt(function () use ($lists, $data, $general) {
            $subject = $lists->saveSubject(
                $this->me(),
                $general ? null : $this->class,
                $data['subjectForm'],
                $this->editingId === null ? null : $this->tabSubject($this->editingId),
                $this->logo,
                $this->removeLogo,
            );

            $this->toast($this->editingId === null ? __(':name added.', ['name' => $subject->name]) : __(':name saved.', ['name' => $subject->name]));
            $this->closeDrawer();
        }, 'subjectForm.name');
    }

    public function moveSubject(int $id, int $step, SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $subject = $this->tabSubject($id);
        $this->attempt(fn () => $lists->moveSubject($this->me(), $subject, $step));
    }

    public function removeSubject(int $id, SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $subject = $this->tabSubject($id);

        $this->attempt(function () use ($lists, $subject) {
            $lists->removeSubject($this->me(), $subject);
            $this->toast(__(':name removed.', ['name' => $subject->name]));

            if ($this->subject === $subject->id) {
                $this->subject = $this->chapter = $this->topic = null;
            }

            $this->closeDrawer();
        });
    }

    // --------------------------------------------------- chapters, topics

    public function saveChapter(ElibraryManager $manager): void
    {
        $data = $this->validate(ElibraryChapterRequest::chapterRules('chapterForm.'), [], ElibraryChapterRequest::attributesFor('chapterForm.'));
        $subject = $this->chosenSubject();

        if ($subject === null) {
            $this->toastError(__('Choose a book first.'));

            return;
        }

        $this->attempt(function () use ($manager, $data, $subject) {
            $chapter = $manager->saveChapter(
                $this->me(),
                $subject->id,
                $data['chapterForm'],
                $this->editingId === null ? null : $this->ownChapter($this->editingId),
            );

            $this->toast($this->editingId === null ? __(':name added.', ['name' => $chapter->label()]) : __('Chapter saved.'));
            $this->closeDrawer();
        }, 'chapterForm.name');
    }

    public function moveChapter(int $id, int $step, ElibraryManager $manager): void
    {
        $chapter = $this->ownChapter($id);
        $this->attempt(fn () => $manager->moveChapter($this->me(), $chapter, $step));
    }

    public function removeChapter(int $id, ElibraryManager $manager): void
    {
        $chapter = $this->ownChapter($id);

        $this->attempt(function () use ($manager, $chapter) {
            $manager->removeChapter($this->me(), $chapter);
            $this->toast(__('Chapter removed.'));

            if ($this->chapter === $chapter->id) {
                $this->chapter = $this->topic = null;
            }

            $this->closeDrawer();
        });
    }

    public function saveTopic(ElibraryManager $manager): void
    {
        $data = $this->validate(ElibraryChapterRequest::topicRules('topicForm.'), [], ElibraryChapterRequest::attributesFor('topicForm.'));
        $chapter = $this->chosenChapter();

        if ($chapter === null) {
            $this->toastError(__('Choose a chapter first.'));

            return;
        }

        $this->attempt(function () use ($manager, $data, $chapter) {
            $topic = $manager->saveTopic(
                $this->me(),
                $chapter,
                $data['topicForm'],
                $this->editingId === null ? null : $this->ownTopic($this->editingId),
            );

            $this->toast($this->editingId === null ? __(':name added.', ['name' => $topic->name]) : __('Topic saved.'));
            $this->closeDrawer();
        }, 'topicForm.name');
    }

    public function moveTopic(int $id, int $step, ElibraryManager $manager): void
    {
        $topic = $this->ownTopic($id);
        $this->attempt(fn () => $manager->moveTopic($this->me(), $topic, $step));
    }

    public function removeTopic(int $id, ElibraryManager $manager): void
    {
        $topic = $this->ownTopic($id);

        $this->attempt(function () use ($manager, $topic) {
            $manager->removeTopic($this->me(), $topic);
            $this->toast(__('Topic removed.'));

            if ($this->topic === $topic->id) {
                $this->topic = null;
            }

            $this->closeDrawer();
        });
    }

    // ------------------------------------------------- show / hide folders

    public function toggleClass(int $id, SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $class = ElibraryClass::query()->findOrFail($id);
        $on = ! $class->is_active;
        $this->attempt(function () use ($lists, $class, $on) {
            $lists->setClassActive($this->me(), $class, $on);
            $this->toastShown($class->name, $on);
        });
    }

    public function toggleSubject(int $id, SmartClassSubjects $lists): void
    {
        $this->authorizeLists();
        $subject = $this->tabSubject($id);
        $on = ! $subject->is_active;
        $this->attempt(function () use ($lists, $subject, $on) {
            $lists->setSubjectActive($this->me(), $subject, $on);
            $this->toastShown($subject->name, $on);
        });
    }

    public function toggleChapter(int $id, ElibraryManager $manager): void
    {
        $chapter = $this->ownChapter($id);
        $on = ! $chapter->is_active;
        $this->attempt(function () use ($manager, $chapter, $on) {
            $manager->setChapterActive($this->me(), $chapter, $on);
            $this->toastShown($chapter->label(), $on);
        });
    }

    public function toggleTopic(int $id, ElibraryManager $manager): void
    {
        $topic = $this->ownTopic($id);
        $on = ! $topic->is_active;
        $this->attempt(function () use ($manager, $topic, $on) {
            $manager->setTopicActive($this->me(), $topic, $on);
            $this->toastShown($topic->name, $on);
        });
    }

    private function toastShown(string $name, bool $nowOn): void
    {
        $this->toast($nowOn
            ? __(':name is shown to readers again.', ['name' => $name])
            : __(':name is hidden from readers now.', ['name' => $name]));
    }

    // ----------------------------------------------------------------- PDFs

    /** Save the PDFs picked in the upload box (named so: $wire.upload() is Livewire's own file upload). */
    public function saveUpload(ElibraryManager $manager): void
    {
        $this->validate(ElibraryDocumentRequest::uploadRules('doc.'), [], ElibraryDocumentRequest::attributesFor('doc.'));

        $target = $this->uploadTarget();

        if ($target === null) {
            $this->toastError(__('Choose where the PDFs go first.'));

            return;
        }

        $items = [];
        foreach (array_values($this->files) as $i => $file) {
            $items[] = ['file' => $file, 'title' => (string) ($this->titles[$i] ?? '')];
        }

        $this->attempt(function () use ($manager, $target, $items) {
            $saved = $manager->upload($this->me(), $target, $items, $this->doc, count($items) === 1 ? $this->cover : null);

            // Like every other save in the app: say so, then back to the
            // list - the folder the PDFs went into, its new PDFs showing.
            session()->flash('status', trans_choice('{1}1 PDF uploaded.|[2,*]:count PDFs uploaded.', $saved->count(), ['count' => $saved->count()]));
            $this->closeDrawer();
            $this->redirectRoute('smartclass.elibrary.manage', $this->folderQuery(), navigate: true);
        }, 'files');
    }

    /**
     * The open folder as the address bar has it, so a redirect lands on the
     * same list.
     *
     * @return array<string, int|string>
     */
    private function folderQuery(): array
    {
        return array_filter([
            'tab' => $this->tab === self::TAB_CLASS ? null : $this->tab,
            'class' => $this->class,
            'subject' => $this->subject,
            'chapter' => $this->chapter,
            'topic' => $this->topic,
        ], fn ($value) => $value !== null);
    }

    public function saveDocument(ElibraryManager $manager): void
    {
        $document = $this->ownDocument((int) $this->editingId);
        $this->validate(ElibraryDocumentRequest::editRules('doc.'), [], ElibraryDocumentRequest::attributesFor('doc.'));

        $this->attempt(function () use ($manager, $document) {
            $manager->updateDocument($this->me(), $document, $this->doc, $this->cover, $this->removeCover);

            $this->toast($document->isBook() ? __('Flip book saved.') : __('PDF saved.'));
            $this->closeDrawer();
        }, 'doc.title');
    }

    public function replaceFile(ElibraryManager $manager, ElibraryFiles $files): void
    {
        $document = $this->ownDocument((int) $this->editingId);
        $maxKb = (int) ceil($files->maxBytes() / 1024);
        $this->validate(['replacement' => ['required', 'file', 'max:'.$maxKb]], [], ['replacement' => __('PDF file')]);

        $this->attempt(function () use ($manager, $document) {
            /** @var UploadedFile $file */
            $file = $this->replacement;
            $manager->replaceFile($this->me(), $document, $file);

            $this->toast(__('File replaced. Readers now get the new file.'));
            $this->closeDrawer();
        }, 'replacement');
    }

    public function toggleActive(int $id, ElibraryManager $manager): void
    {
        $document = $this->ownDocument($id);

        $this->attempt(function () use ($manager, $document) {
            $manager->setActive($this->me(), $document, ! $document->is_active);
            $this->toast($document->isBook()
                ? ($document->is_active ? __('Flip book switched on. Readers can open it in the mobile app now.') : __('Flip book switched off. Readers no longer see it.'))
                : ($document->is_active ? __('PDF switched on. Readers can see it now.') : __('PDF switched off. Readers no longer see it.')));
        });
    }

    public function moveDocument(int $id, int $step, ElibraryManager $manager): void
    {
        $document = $this->ownDocument($id);
        $this->attempt(fn () => $manager->moveDocument($this->me(), $document, $step));
    }

    public function removeDocument(int $id, ElibraryManager $manager): void
    {
        $document = $this->ownDocument($id);

        $this->attempt(function () use ($manager, $document) {
            $manager->removeDocument($this->me(), $document);
            $this->toast(__('“:title” removed.', ['title' => $document->title]));
            $this->closeDrawer();
        });
    }

    // ------------------------------------------------------------- reading

    #[Layout('components.layouts.app')]
    public function render(ElibraryFiles $files, MainNames $names, SmartClassSubjects $lists, ElibraryTree $trees)
    {
        $general = $this->tab === self::TAB_GENERAL;
        $canContent = $general ? $this->canGeneralContent() : $this->canClassContent();

        $nodes = $trees->build($general, $canContent, null, array_values(array_unique([
            ...array_map('intval', $this->branches),
            ...($this->subject === null ? [] : [$this->subject]),
        ])));

        // The open folder's path, checked against the tree: a part that is
        // not there (removed, another class's, beyond this person's tick)
        // closes it and everything under it. Nothing is opened for the person.
        if ($general) {
            $this->class = null;
        }

        $path = [];
        $picked = array_fill_keys(self::TYPES, null);
        $level = $nodes;
        $closing = false;

        foreach (self::TYPES as $type) {
            if ($general && $type === 'class') {
                continue;
            }

            $node = $closing || $this->{$type} === null ? null : collect($level)->firstWhere('id', $this->{$type});

            if ($node === null) {
                $this->{$type} = null;
                $closing = true;

                continue;
            }

            $path[] = $picked[$type] = $node;
            $level = $node['kids'];
        }

        $current = $path === [] ? null : $path[count($path) - 1];
        $folders = $current === null ? $nodes : $current['kids'];

        $docs = null;
        $uploaders = [];
        $pdfTarget = $this->targetOf($picked, $general, $canContent);
        // A class subject itself takes no PDF, but it takes a "Whole book" (a book zip).
        $target = $pdfTarget ?? ($canContent && $picked['subject'] !== null && $picked['chapter'] === null ? [
            'subject_id' => (int) $picked['subject']['id'], 'chapter_id' => null, 'topic_id' => null,
        ] : null);

        if ($target !== null) {
            $docs = Document::query()
                ->where('subject_id', $target['subject_id'])
                ->when($target['chapter_id'] === null, fn (Builder $q) => $q->whereNull('chapter_id'), fn (Builder $q) => $q->where('chapter_id', $target['chapter_id']))
                ->when($target['topic_id'] === null, fn (Builder $q) => $q->whereNull('topic_id'), fn (Builder $q) => $q->where('topic_id', $target['topic_id']))
                ->ordered()
                ->get();
            $uploaders = $names->users($docs->pluck('uploaded_by'));
        }

        // The tree goes to the browser only when it is new to it.
        $tree = null;

        if ($this->embedTree || $this->pushTree) {
            $tree = $this->treeForBrowser($nodes);

            if (! $this->embedTree) {
                $this->dispatch('elibrary-tree', tree: $tree);
                $tree = null;
            }
        }

        return view('livewire.smart-class.elibrary.manage', [
            'canClass' => $this->canTab(self::TAB_CLASS),
            'canGeneral' => $this->canTab(self::TAB_GENERAL),
            'canLists' => $this->canLists(),
            'canContent' => $canContent,
            'maxLabel' => $files->maxLabel(),
            'maxBytes' => $files->maxBytes(),
            'tree' => $tree,
            'path' => $path,
            'picked' => $picked,
            'current' => $current,
            'folders' => $folders,
            'docs' => $docs,
            'canUploadPdf' => $pdfTarget !== null,
            'canUploadBook' => $target !== null,
            'bookMissing' => $this->bookMissingCounts($docs),
            'names' => $uploaders,
            // "Class V · Mathematics · Ch 3 Fractions · Adding fractions": where an upload goes.
            'place' => collect($path)->pluck('name')->implode(' · '),
            'editingDoc' => in_array($this->drawer, ['edit', 'replace'], true) && $this->editingId !== null
                ? Document::query()->find($this->editingId)
                : null,
            'editingSubject' => $this->drawer === 'subject' && $this->editingId !== null
                ? Subject::query()->find($this->editingId)
                : null,
            'logoMaxLabel' => ChatFiles::sizeLabel(SubjectIcons::MAX_BYTES),
            'uploadSettings' => self::uploadSettingsNow(),
            'removeNote' => $this->removeNote($lists, $nodes),
            ...$this->bookViewData(),
        ])->title(__('Manage E-library'));
    }

    // ------------------------------------------------------------- helpers

    private function me(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** Adding and changing E-library classes and subjects. */
    private function canLists(): bool
    {
        return app(ElibraryScope::class)->audience($this->me()) === ElibraryScope::STAFF && Gate::allows('smartclass.subjects');
    }

    private function canClassContent(): bool
    {
        return app(ElibraryScope::class)->canManageClassSubjects($this->me());
    }

    private function canGeneralContent(): bool
    {
        return app(ElibraryScope::class)->canManageGeneral($this->me());
    }

    private function canTab(string $tab): bool
    {
        return match ($tab) {
            self::TAB_CLASS => $this->canLists() || $this->canClassContent(),
            self::TAB_GENERAL => $this->canLists() || $this->canGeneralContent(),
            default => false,
        };
    }

    private function authorizeLists(): void
    {
        abort_unless($this->canLists(), 403);
    }

    /** A subject of the open tab's kind; 404 otherwise. */
    private function tabSubject(int $id): Subject
    {
        $subject = Subject::query()->findOrFail($id);
        abort_unless($subject->isGeneral() === ($this->tab === self::TAB_GENERAL), 404);

        return $subject;
    }

    /** The subject picked, if it still fits the tab and class. */
    private function chosenSubject(): ?Subject
    {
        if ($this->subject === null) {
            return null;
        }

        $subject = Subject::query()->find($this->subject);

        if ($subject === null) {
            return null;
        }

        return $this->tab === self::TAB_GENERAL
            ? ($subject->isGeneral() ? $subject : null)
            : ($subject->sc_class_id !== null && $subject->sc_class_id === $this->class ? $subject : null);
    }

    private function chosenChapter(): ?Chapter
    {
        if ($this->chapter === null) {
            return null;
        }

        $chapter = Chapter::query()->find($this->chapter);

        return $chapter !== null && $chapter->subject_id === $this->subject && $this->chosenSubject() !== null ? $chapter : null;
    }

    /** A chapter this person may manage; 403/404 otherwise. */
    private function ownChapter(int $id): Chapter
    {
        $chapter = Chapter::query()->findOrFail($id);
        app(ElibraryManager::class)->assertManagesSubject($this->me(), Subject::withTrashed()->findOrFail($chapter->subject_id));

        return $chapter;
    }

    private function ownTopic(int $id): Topic
    {
        $topic = Topic::query()->findOrFail($id);
        $this->ownChapter($topic->chapter_id);

        return $topic;
    }

    private function ownDocument(int $id): Document
    {
        $document = Document::query()->findOrFail($id);
        app(ElibraryManager::class)->assertManagesDocument($this->me(), $document);

        return $document;
    }

    /**
     * Where an upload goes - the open folder, when PDFs may go there: a
     * topic, a chapter (its "whole chapter" PDFs) or a general subject (its
     * own PDFs). Null otherwise (a class, a class subject, nothing open).
     *
     * @return array{subject_id: int, chapter_id: ?int, topic_id: ?int}|null
     */
    private function uploadTarget(): ?array
    {
        $subject = $this->chosenSubject();

        if ($subject === null) {
            return null;
        }

        $chapter = $this->chosenChapter();

        if ($chapter === null) {
            return $this->tab === self::TAB_GENERAL && $this->chapter === null
                ? ['subject_id' => $subject->id, 'chapter_id' => null, 'topic_id' => null]
                : null;
        }

        return ['subject_id' => $subject->id, 'chapter_id' => $chapter->id, 'topic_id' => $this->topic];
    }

    /**
     * uploadTarget() for render(), from the path already checked against the tree.
     *
     * @param  array<string, array<string, mixed>|null>  $picked
     * @return array{subject_id: int, chapter_id: ?int, topic_id: ?int}|null
     */
    private function targetOf(array $picked, bool $general, bool $canContent): ?array
    {
        if (! $canContent || $picked['subject'] === null || (! $general && $picked['chapter'] === null)) {
            return null;
        }

        return [
            'subject_id' => (int) $picked['subject']['id'],
            'chapter_id' => $picked['chapter'] === null ? null : (int) $picked['chapter']['id'],
            'topic_id' => $picked['topic'] === null ? null : (int) $picked['topic']['id'],
        ];
    }

    /**
     * The tree as the browser draws it: no models. A subject's icon goes as
     * its logo's address, or the two paints of the flat book - the same
     * picture <x-elibrary.subject-icon> draws, in a few bytes.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function treeForBrowser(array $nodes): array
    {
        return array_map(function (array $node): array {
            $subject = $node['subject'] ?? null;

            if ($subject instanceof Subject) {
                $own = is_string($subject->colour) && preg_match('/^#[0-9a-fA-F]{6}$/', $subject->colour) === 1;
                [$main, $deep] = SubjectIcons::paints($own ? $subject->colour : null);
                $node['icon'] = [
                    'src' => filled($subject->icon_path) ? route('smartclass.elibrary.subject-icon', [
                        'subject' => $subject->id,
                        'v' => ($subject->updated_at?->getTimestamp() ?? 0).'.'.SubjectIcons::VERSION,
                    ]) : null,
                    'main' => $own ? $main : 'var(--color-copper)',
                    'deep' => $own ? $deep : 'var(--color-copper-deep)',
                ];
            }

            unset($node['subject']);
            $node['kids'] = $this->treeForBrowser($node['kids']);

            return $node;
        }, $nodes);
    }

    /**
     * A folder of the tree by its kind and id.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, mixed>|null
     */
    public static function findNode(array $nodes, string $type, int $id): ?array
    {
        foreach ($nodes as $node) {
            if ($node['type'] === $type && $node['id'] === $id) {
                return $node;
            }

            $found = self::findNode($node['kids'], $type, $id);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Why a class, subject, chapter or topic cannot be removed yet - or null
     * when it can. Read from the tree's counts.
     *
     * @param  array<string, mixed>  $node
     */
    public static function blockedBy(array $node, SmartClassSubjects $lists): ?string
    {
        $inside = (int) $node['inside'];
        $pdfs = (int) $node['pdfs'];

        return match ($node['type']) {
            'class' => $inside === 0 ? null : trans_choice(
                '{1}It has 1 book. Remove the book first, then the class.|[2,*]It has :count books. Remove them first, then the class.',
                $inside,
                ['count' => $inside],
            ),
            'subject' => $inside + $pdfs === 0 ? null
                : __('Under it: :usage. Remove them first, then the book.', ['usage' => $lists->usageWords(['chapters' => $inside, 'documents' => $pdfs])]),
            'chapter' => $inside + $pdfs === 0 ? null : __('This chapter still has :topics and :pdfs. Remove them first.', [
                'topics' => trans_choice('{0}no topics|{1}1 topic|[2,*]:count topics', $inside, ['count' => $inside]),
                'pdfs' => trans_choice('{0}no PDFs|{1}1 PDF|[2,*]:count PDFs', $pdfs, ['count' => $pdfs]),
            ]),
            'topic' => $pdfs === 0 ? null : trans_choice(
                '{1}This topic still has 1 PDF. Remove it first.|[2,*]This topic still has :count PDFs. Remove them first.',
                $pdfs,
                ['count' => $pdfs],
            ),
            default => null,
        };
    }

    /**
     * Why the open drawer's class, subject, chapter or topic cannot be
     * removed yet - or null when it can (or nothing is being edited).
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    private function removeNote(SmartClassSubjects $lists, array $nodes): ?string
    {
        if ($this->editingId === null || ! in_array($this->drawer, self::TYPES, true)) {
            return null;
        }

        $node = self::findNode($nodes, $this->drawer, $this->editingId);

        return $node === null ? null : self::blockedBy($node, $lists);
    }

    private function resetDoc(): void
    {
        // A new upload takes this person's Upload settings.
        $this->doc = ['title' => '', 'author' => '', 'language' => ''] + self::uploadSettingsNow();
    }

    /**
     * Run a save, showing a school rule's "no" beside the field it is about
     * (or as a toast).
     */
    private function attempt(callable $work, ?string $field = null): void
    {
        try {
            $work();
            $this->pushTree = true;
        } catch (DomainRefusal $e) {
            // A replaced file's "not a PDF" belongs beside the replacement box.
            $key = $field === 'replacement' ? $field : match ($e->field) {
                'files', 'titles' => 'files',
                'readers' => 'doc.readers',
                'cover' => 'cover',
                'logo' => 'logo',
                'title' => 'doc.title',
                'replacement' => 'replacement',
                'name' => $field,
                'colour' => 'subjectForm.colour',
                default => in_array($this->drawer, ['class', 'subject', 'chapter', 'topic'], true) ? null : $field,
            };

            if ($this->drawer !== null && $key !== null) {
                $this->addError($key, $e->getMessage());
            } else {
                $this->toastError($e->getMessage());
            }
        }
    }

    /** "Chapter 3 - Fractions.pdf" -> "Chapter 3 - Fractions". */
    public static function titleFrom(string $fileName): string
    {
        $title = trim((string) preg_replace('/\.pdf$/i', '', $fileName));
        $title = trim((string) preg_replace('/[_]+/', ' ', $title));

        return mb_substr($title === '' ? $fileName : $title, 0, 200);
    }

    /** @return Collection<int, string> */
    public static function readersOf(Document $document): Collection
    {
        return collect([
            $document->for_staff ? __('Staff') : null,
            $document->for_parents ? __('Parents') : null,
            $document->for_students ? __('Students') : null,
        ])->filter()->values();
    }
}
