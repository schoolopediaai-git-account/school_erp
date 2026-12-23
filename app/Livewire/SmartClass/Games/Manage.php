<?php

namespace App\Livewire\SmartClass\Games;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\SmartClass\GamePreviewController;
use App\Http\Requests\SmartClass\GameRequest;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Game;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\GameFiles;
use App\Services\SmartClass\GameManager;
use App\Services\SmartClass\GameZip;
use App\Support\Access\GamesScope;
use App\Support\SmartClass\GamePreviewToken;
use App\Support\SmartClass\MainNames;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Smart class -> Manage Games (docs/design/smart-class-games-plan.md 7, 9.3).
 *
 * Games sit in the E-library tree, like PDFs: two tabs (Class books, General
 * books), then Class -> Book, then the book's chapters. One chapter is open
 * at a time (in the address bar); under it its "whole chapter" games and
 * each topic's games. A general book also has games on the book itself.
 *
 * Each level has its own Upload button. The Upload drawer takes up to 10
 * game zips, each with a name (filled from the HTML <title>, read in the
 * browser), one optional cover, and who can play them. The browser opens
 * every zip first (resources/js/game-zip-check.js, with GameZip's own rules)
 * and shows the reason in the centred box before anything is sent; the
 * server checks again (GameZip) - the browser can be bypassed.
 *
 * Every game row: cover, name, On/Off, Preview (a sandboxed frame in a
 * drawer, served by GamePreviewController with no session), Edit, Replace
 * file, Move up/down, and Remove (red, its own button, asked in the app's
 * own box). Games are played only in the phone app.
 *
 * Below the tree, "All uploaded games": every game this person may manage,
 * newest first, searchable, 25 a page, each with its Class, Book, Chapter and
 * Topic as links - a link opens that place in the tree above (goTo()).
 *
 * Who may: games.manage - class books; games.general - general books. A tab
 * shows to whoever has its tick. Thin (ADR-002): every rule is GameManager's,
 * GameFiles' and GameZip's; the form rules are GameRequest's.
 */
class Manage extends Component
{
    use InteractsWithToasts, WithFileUploads, WithPagination;

    public const ALL_PER_PAGE = 25;

    public const ALL_PAGE = 'allPage';

    public const TAB_CLASS = 'class';

    public const TAB_GENERAL = 'general';

    #[Url]
    public string $tab = self::TAB_CLASS;

    /** The E-library class (class books tab). */
    #[Url]
    public ?int $class = null;

    #[Url]
    public ?int $book = null;

    /** The open chapter: its games and its topics' games show. */
    #[Url]
    public ?int $chapter = null;

    /** Search on the All uploaded games list: game, class, book, chapter or topic. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** Which drawer is open: upload, edit, replace, preview - or none. */
    public ?string $drawer = null;

    /** Where an upload goes; set by startUpload() on the server only. */
    #[Locked]
    public ?int $uploadChapter = null;

    #[Locked]
    public ?int $uploadTopic = null;

    /** The game the open drawer is about. */
    #[Locked]
    public ?int $editingId = null;

    /** @var array<int, TemporaryUploadedFile> */
    public array $files = [];

    /** @var array<int, string> one name per zip */
    public array $titles = [];

    /** @var array{title: string, for_staff: bool, for_parents: bool, for_students: bool} */
    public array $form = [];

    public ?TemporaryUploadedFile $cover = null;

    public bool $removeCover = false;

    public ?TemporaryUploadedFile $replacement = null;

    /** The Preview drawer's address (a signed token, 30 minutes). */
    #[Locked]
    public ?string $previewUrl = null;

    /** Why a zip (or a save) was refused: shown in the centred box until Cancel. */
    public ?string $problem = null;

    public function mount(): void
    {
        abort_unless($this->scope()->canManageAny($this->me()), 403);

        if (! $this->canTab($this->tab)) {
            $this->tab = $this->canTab(self::TAB_CLASS) ? self::TAB_CLASS : self::TAB_GENERAL;
        }

        $this->resetForm();
    }

    // ------------------------------------------------------------ choosing

    public function updatedTab(): void
    {
        if (! $this->canTab($this->tab)) {
            $this->tab = $this->canTab(self::TAB_CLASS) ? self::TAB_CLASS : self::TAB_GENERAL;
        }

        $this->class = $this->book = $this->chapter = null;
        $this->closeDrawer();
    }

    public function updatedClass(): void
    {
        $this->book = $this->chapter = null;
        $this->closeDrawer();
    }

    public function updatedBook(): void
    {
        $this->chapter = null;
        $this->closeDrawer();
    }

    /** Open a chapter (or close it when it is the open one). */
    public function openChapter(int $id): void
    {
        $this->closeDrawer();
        $chapter = Chapter::query()->find($id);

        if ($chapter === null || $chapter->subject_id !== $this->chosenBook()?->id) {
            $this->toastError(__('That chapter is not there any more. The list has been brought up to date.'));

            return;
        }

        $this->chapter = $this->chapter === $chapter->id ? null : $chapter->id;
    }

    public function updatedSearch(): void
    {
        $this->search = mb_substr($this->search, 0, 100);
        $this->resetPage(self::ALL_PAGE);
    }

    /**
     * A link on the All uploaded games list: open that game's class, book,
     * chapter or topic in the tree above, and scroll there.
     */
    public function goTo(int $id, string $level): void
    {
        $game = $this->ownGame($id);
        $book = Subject::withTrashed()->find($game->subject_id);

        if ($book === null || $book->trashed()) {
            $this->toastError(__('The book of this game is not there any more.'));

            return;
        }

        $this->closeDrawer();
        $this->tab = $book->isGeneral() ? self::TAB_GENERAL : self::TAB_CLASS;
        $this->class = $book->sc_class_id;
        $this->book = $level === 'class' && ! $book->isGeneral() ? null : $book->id;
        $this->chapter = in_array($level, ['chapter', 'topic'], true) ? $game->chapter_id : null;

        $target = match (true) {
            $level === 'topic' && $game->topic_id !== null => 'topic-'.$game->topic_id,
            $this->chapter !== null => 'chapter-'.$this->chapter,
            default => 'pickers',
        };

        $this->js("requestAnimationFrame(() => document.getElementById('games-{$target}')?.scrollIntoView({behavior: 'smooth', block: 'start'}))");
    }

    // ------------------------------------------------------------- drawers

    public function closeDrawer(): void
    {
        $this->drawer = null;
        $this->editingId = null;
        $this->uploadChapter = null;
        $this->uploadTopic = null;
        $this->files = [];
        $this->titles = [];
        $this->cover = null;
        $this->removeCover = false;
        $this->replacement = null;
        $this->previewUrl = null;
        $this->resetForm();
        $this->resetErrorBag();
    }

    /**
     * The Upload drawer for one place: the book itself (general books), a
     * chapter (its whole-chapter games) or a topic of the open book.
     */
    public function startUpload(?int $chapter = null, ?int $topic = null): void
    {
        $book = $this->chosenBook();
        abort_if($book === null, 404);
        $this->assertTab($book);

        $this->closeDrawer();

        try {
            app(GameManager::class)->checkTarget($this->me(), ['subject_id' => $book->id, 'chapter_id' => $chapter, 'topic_id' => $topic]);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->drawer = 'upload';
        $this->uploadChapter = $chapter;
        $this->uploadTopic = $topic;
    }

    /** New zips sent: each gets its file name as the name until the browser gives the <title>. */
    public function updatedFiles(): void
    {
        $this->files = array_values(array_slice($this->files, 0, GameManager::MAX_PER_UPLOAD));
        $this->titles = array_map(
            fn (TemporaryUploadedFile $file, int $i) => (string) ($this->titles[$i] ?? self::titleFrom($file->getClientOriginalName())),
            $this->files,
            array_keys($this->files),
        );
        $this->resetErrorBag(['files', 'files.*', 'titles.*']);
    }

    public function dropFile(int $index): void
    {
        unset($this->files[$index], $this->titles[$index]);
        $this->files = array_values($this->files);
        $this->titles = array_values($this->titles);
    }

    /** The browser check refused a zip: say why in the centred box. Nothing was sent. */
    public function showProblem(string $message): void
    {
        $this->problem = mb_substr(trim($message), 0, 600);
    }

    public function closeProblem(): void
    {
        $this->problem = null;
    }

    public function saveUpload(GameManager $manager): void
    {
        abort_unless($this->drawer === 'upload', 404);
        $book = $this->chosenBook();
        abort_if($book === null, 404);

        $this->validate(GameRequest::uploadRules('form.'), [], GameRequest::attributesFor('form.'));

        $items = [];
        foreach (array_values($this->files) as $i => $file) {
            $items[] = ['file' => $file, 'title' => (string) ($this->titles[$i] ?? '')];
        }

        $this->attempt(function () use ($manager, $book, $items) {
            $saved = $manager->upload($this->me(), [
                'subject_id' => $book->id,
                'chapter_id' => $this->uploadChapter,
                'topic_id' => $this->uploadTopic,
            ], $items, $this->form, $this->cover);

            $this->toast(trans_choice('{1}1 game uploaded.|[2,*]:count games uploaded.', $saved->count(), ['count' => $saved->count()]));
            $chapter = $this->uploadChapter;
            $this->closeDrawer();
            $this->chapter = $chapter ?? $this->chapter;
        }, 'files');
    }

    public function editGame(int $id): void
    {
        $game = $this->ownGame($id);
        $this->closeDrawer();
        $this->drawer = 'edit';
        $this->editingId = $game->id;
        $this->form = [
            'title' => $game->title,
            'for_staff' => $game->for_staff,
            'for_parents' => $game->for_parents,
            'for_students' => $game->for_students,
        ];
    }

    public function saveGame(GameManager $manager): void
    {
        $game = $this->ownGame((int) $this->editingId);
        $this->validate(GameRequest::editRules('form.'), [], GameRequest::attributesFor('form.'));

        $this->attempt(function () use ($manager, $game) {
            $manager->updateGame($this->me(), $game, $this->form, $this->cover, $this->removeCover);
            $this->toast(__('Game saved.'));
            $this->closeDrawer();
        }, 'form.title');
    }

    public function startReplace(int $id): void
    {
        $game = $this->ownGame($id);
        $this->closeDrawer();
        $this->drawer = 'replace';
        $this->editingId = $game->id;
    }

    public function replaceFile(GameManager $manager): void
    {
        $game = $this->ownGame((int) $this->editingId);
        $this->validate(GameRequest::replaceRules(), [], GameRequest::attributesFor());

        $this->attempt(function () use ($manager, $game) {
            /** @var UploadedFile $file */
            $file = $this->replacement;
            $manager->replaceFile($this->me(), $game, $file);
            $this->toast(__('Game file replaced. Players get the new game from now on.'));
            $this->closeDrawer();
        }, 'replacement');
    }

    public function toggleActive(int $id, GameManager $manager): void
    {
        $game = $this->ownGame($id);

        $this->attempt(function () use ($manager, $game) {
            $manager->setActive($this->me(), $game, ! $game->is_active);
            $this->toast($game->is_active
                ? __('“:title” is on. Players can see it in the phone app now.', ['title' => $game->title])
                : __('“:title” is off. Players no longer see it.', ['title' => $game->title]));
        });
    }

    public function moveGame(int $id, int $step, GameManager $manager): void
    {
        $game = $this->ownGame($id);
        $this->attempt(fn () => $manager->moveGame($this->me(), $game, $step));
    }

    public function removeGame(int $id, GameManager $manager): void
    {
        $game = $this->ownGame($id);

        $this->attempt(function () use ($manager, $game) {
            $manager->removeGame($this->me(), $game);
            $this->toast(__('“:title” removed.', ['title' => $game->title]));
            $this->closeDrawer();
        });
    }

    /** The Preview drawer: the game in a sandboxed frame, from a signed address. */
    public function preview(int $id): void
    {
        $game = $this->ownGame($id);
        $this->closeDrawer();
        $this->drawer = 'preview';
        $this->editingId = $game->id;
        $this->previewUrl = GamePreviewController::entryUrl($game, GamePreviewToken::make($game, $this->me()));
    }

    // ------------------------------------------------------------- reading

    #[Layout('components.layouts.app')]
    public function render(GameFiles $files, GameZip $zip, MainNames $names)
    {
        $general = $this->tab === self::TAB_GENERAL;
        $canTab = $this->canTab($this->tab);

        $classes = $general || ! $canTab ? collect() : ElibraryClass::query()->ordered()->get();

        if ($general || $classes->firstWhere('id', $this->class) === null) {
            $this->class = null;
        }

        $books = ! $canTab || (! $general && $this->class === null) ? collect() : Subject::query()
            ->when($general, fn (Builder $q) => $q->general(), fn (Builder $q) => $q->forClass((int) $this->class))
            ->ordered()
            ->get();

        $book = $books->firstWhere('id', $this->book);

        if ($book === null) {
            $this->book = $this->chapter = null;
        }

        $chapters = $book === null ? collect() : Chapter::query()
            ->where('subject_id', $book->id)
            ->with(['topics' => fn ($q) => $q->ordered()])
            ->ordered()
            ->get();

        if ($chapters->firstWhere('id', $this->chapter) === null) {
            $this->chapter = null;
        }

        $counts = $book === null ? ['chapter' => [], 'topic' => [], 'book' => 0] : $this->counts($book->id);

        // The games shown: the open chapter's (whole chapter and its topics)
        // and, for a general book, the ones on the book itself.
        $openChapter = $this->chapter;
        $shown = $book === null || ($openChapter === null && ! $general) ? collect() : Game::query()
            ->where('subject_id', $book->id)
            ->where(function (Builder $q) use ($openChapter, $general) {
                if ($openChapter !== null) {
                    $q->orWhere('chapter_id', $openChapter);
                }

                if ($general) {
                    $q->orWhereNull('chapter_id');
                }
            })
            ->ordered()
            ->get();

        $editing = in_array($this->drawer, ['edit', 'replace', 'preview'], true) && $this->editingId !== null
            ? Game::query()->find($this->editingId)
            : null;

        $allGames = $this->allGames();

        return view('livewire.smart-class.games.manage', [
            'canClass' => $this->canTab(self::TAB_CLASS),
            'canGeneral' => $this->canTab(self::TAB_GENERAL),
            'general' => $general,
            'classes' => $classes,
            'books' => $books,
            'chosenBook' => $book,
            'chapters' => $chapters,
            'counts' => $counts,
            'bookGames' => $shown->whereNull('chapter_id')->values(),
            'chapterGames' => $shown->whereNotNull('chapter_id')->whereNull('topic_id')->values(),
            'topicGames' => $shown->whereNotNull('topic_id')->groupBy('topic_id'),
            'uploaders' => $names->users($shown->pluck('uploaded_by')->merge($allGames->pluck('uploaded_by'))),
            'allGames' => $allGames,
            'editing' => $editing,
            'maxLabel' => $files->maxLabel(),
            'maxBytes' => $files->maxBytes(),
            'maxPerUpload' => GameManager::MAX_PER_UPLOAD,
            'zipRules' => $this->drawer === 'upload' || $this->drawer === 'replace' ? $zip->browserRules() : null,
            'uploadPlace' => $this->drawer === 'upload' ? $this->placeWords($book, $chapters) : null,
            'prompt' => $this->drawer === 'upload' ? $this->prompt($book, $chapters) : null,
        ])->title(__('Manage Games'));
    }

    /**
     * Every game this person may manage (class books with games.manage,
     * general books with games.general), newest first, with its place.
     *
     * @return LengthAwarePaginator<int, Game>
     */
    private function allGames()
    {
        $class = $this->canTab(self::TAB_CLASS);
        $general = $this->canTab(self::TAB_GENERAL);
        $search = trim($this->search);
        $like = '%'.addcslashes($search, '%_\\').'%';

        return Game::query()
            ->whereHas('subject', function (Builder $q) use ($class, $general) {
                if (! $class) {
                    $q->general();
                } elseif (! $general) {
                    $q->classSubjects();
                }
            })
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('sc_games.title', 'like', $like)
                ->orWhereHas('subject', fn (Builder $b) => $b->where('name', 'like', $like)
                    ->orWhereHas('elibraryClass', fn (Builder $c) => $c->where('name', 'like', $like)))
                ->orWhereHas('chapter', fn (Builder $c) => $c->where('name', 'like', $like)->orWhere('number', $search))
                ->orWhereHas('topic', fn (Builder $t) => $t->where('name', 'like', $like))))
            ->with(['subject.elibraryClass', 'chapter', 'topic'])
            ->orderByDesc('sc_games.created_at')
            ->orderByDesc('sc_games.id')
            ->paginate(self::ALL_PER_PAGE, ['*'], self::ALL_PAGE);
    }

    /**
     * How many games (any state, not removed) sit on each chapter (whole
     * chapter), each topic, and the book itself.
     *
     * @return array{chapter: array<int, int>, topic: array<int, int>, book: int}
     */
    private function counts(int $bookId): array
    {
        $rows = Game::query()
            ->where('subject_id', $bookId)
            ->selectRaw('chapter_id, topic_id, COUNT(*) AS n')
            ->groupBy('chapter_id', 'topic_id')
            ->toBase()
            ->get();

        $out = ['chapter' => [], 'topic' => [], 'book' => 0];

        foreach ($rows as $row) {
            $n = (int) $row->n;

            if ($row->chapter_id === null) {
                $out['book'] += $n;
            } elseif ($row->topic_id === null) {
                $out['chapter'][(int) $row->chapter_id] = ($out['chapter'][(int) $row->chapter_id] ?? 0) + $n;
            } else {
                $out['topic'][(int) $row->topic_id] = $n;
            }
        }

        return $out;
    }

    /**
     * "Class V · Mathematics · Ch 3 Fractions · Adding fractions": where the
     * upload goes.
     *
     * @param  Collection<int, Chapter>  $chapters
     */
    private function placeWords(?Subject $book, Collection $chapters): string
    {
        return implode(' · ', $this->placeParts($book, $chapters));
    }

    /**
     * @param  Collection<int, Chapter>  $chapters
     * @return list<string>
     */
    private function placeParts(?Subject $book, Collection $chapters): array
    {
        if ($book === null) {
            return [];
        }

        $class = $book->sc_class_id === null ? null : ElibraryClass::query()->find($book->sc_class_id);
        $chapter = $this->uploadChapter === null ? null : $chapters->firstWhere('id', $this->uploadChapter);
        $topic = $chapter === null || $this->uploadTopic === null ? null : $chapter->topics->firstWhere('id', $this->uploadTopic);

        return array_values(array_filter([
            $class?->name,
            $book->name,
            $chapter === null ? null : self::chapterName($chapter),
            $topic?->name,
        ], fn ($part) => $part !== null && $part !== ''));
    }

    /**
     * The claude.ai prompt (resources/games/game-prompt.md) with the place
     * filled in.
     *
     * @param  Collection<int, Chapter>  $chapters
     */
    private function prompt(?Subject $book, Collection $chapters): string
    {
        $file = resource_path('games/game-prompt.md');
        $text = is_file($file) ? (string) file_get_contents($file) : '';

        $class = $book?->sc_class_id === null ? null : ElibraryClass::query()->find($book->sc_class_id);
        $chapter = $this->uploadChapter === null ? null : $chapters->firstWhere('id', $this->uploadChapter);
        $topic = $chapter === null || $this->uploadTopic === null ? null : $chapter->topics->firstWhere('id', $this->uploadTopic);

        return strtr($text, [
            '{{class}}' => $class?->name ?? __('General (no class)'),
            '{{book}}' => $book->name ?? '',
            '{{chapter}}' => $chapter === null ? __('Whole book') : self::chapterName($chapter),
            '{{topic}}' => $topic?->name ?? ($chapter === null ? __('Whole book') : __('Whole chapter')),
        ]);
    }

    /** "Ch 3 Fractions", or the name alone when the chapter has no number. */
    public static function chapterName(Chapter $chapter): string
    {
        $number = trim((string) $chapter->number);

        return $number === '' ? $chapter->name : __('Ch :number', ['number' => $number]).' '.$chapter->name;
    }

    /** @return list<string> */
    public static function playersOf(Game $game): array
    {
        return array_values(array_filter([
            $game->for_staff ? __('Staff') : null,
            $game->for_parents ? __('Parents') : null,
            $game->for_students ? __('Students') : null,
        ]));
    }

    /** "Fraction Pizza.zip" -> "Fraction Pizza". */
    public static function titleFrom(string $fileName): string
    {
        $title = trim((string) preg_replace('/\.zip$/i', '', $fileName));
        $title = trim((string) preg_replace('/[_]+/', ' ', $title));

        return mb_substr($title === '' ? $fileName : $title, 0, 200);
    }

    // ------------------------------------------------------------- helpers

    private function me(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function scope(): GamesScope
    {
        return app(GamesScope::class);
    }

    private function canTab(string $tab): bool
    {
        return match ($tab) {
            self::TAB_CLASS => $this->scope()->canManageClassBooks($this->me()),
            self::TAB_GENERAL => $this->scope()->canManageGeneral($this->me()),
            default => false,
        };
    }

    /** The book picked, if it still fits the tab and class. */
    private function chosenBook(): ?Subject
    {
        if ($this->book === null) {
            return null;
        }

        $book = Subject::query()->find($this->book);

        if ($book === null) {
            return null;
        }

        return $this->tab === self::TAB_GENERAL
            ? ($book->isGeneral() ? $book : null)
            : ($book->sc_class_id !== null && $book->sc_class_id === $this->class ? $book : null);
    }

    private function assertTab(Subject $book): void
    {
        abort_unless($this->canTab($book->isGeneral() ? self::TAB_GENERAL : self::TAB_CLASS), 403);
    }

    /** A game this person may manage; 404 when it is not there, 403 when it is not theirs. */
    private function ownGame(int $id): Game
    {
        $game = Game::query()->findOrFail($id);
        app(GameManager::class)->assertManagesGame($this->me(), $game);

        return $game;
    }

    private function resetForm(): void
    {
        $this->form = ['title' => '', 'for_staff' => true, 'for_parents' => true, 'for_students' => true];
    }

    /**
     * Run a save. A refused zip goes to the centred box (its reason names
     * the file); any other "no" sits beside the field it is about, or is a
     * toast.
     */
    private function attempt(callable $work, ?string $field = null): void
    {
        try {
            $work();
        } catch (DomainRefusal $e) {
            if ($e->field === 'files' || ($field === 'replacement' && in_array($e->field, ['files', 'replacement'], true))) {
                $this->problem = $e->getMessage();

                return;
            }

            $key = match ($e->field) {
                'readers' => 'form.readers',
                'cover' => 'cover',
                'title' => 'form.title',
                default => $this->drawer === null ? null : $field,
            };

            if ($key !== null) {
                $this->addError($key, $e->getMessage());
            } else {
                $this->toastError($e->getMessage());
            }
        }
    }
}
