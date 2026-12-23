<?php

namespace App\Livewire\Library;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryStickerService;
use App\Support\Access\LibraryScope;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Books (LIBRARY_PLAN.md §4; L-09): the current library's books, their
 * copies and each copy's book number, and the sticker sheet (L-11).
 *
 * Thin (ADR-002): the list comes from LibraryBookService::catalogue(), every
 * change goes through LibraryBookService, and which library is shown is
 * LibraryScope's answer (the switcher in the header). A book of another
 * library is never found here - every lookup by id goes through the scope.
 *
 * One drawer, three faces: a book's detail with its copies, the add / edit
 * form, and the sticker chooser. Removing a book or a copy asks in the app's
 * own dialog.
 */
class Books extends Component
{
    use InteractsWithToasts, WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $language = '';

    #[Url]
    public string $status = '';

    /** The book open in the drawer, in the URL so a link opens it. */
    #[Url(as: 'book')]
    public ?int $viewingId = null;

    public bool $showForm = false;

    public ?int $editingId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** Copies to put on the shelf with a new book. */
    public string $copies = '1';

    /** The school's own book numbers for a new book, comma or line separated. */
    public string $bookNumbers = '';

    /** Copies added to the open book. */
    public string $addCount = '1';

    public string $addNumbers = '';

    public ?int $confirmingCopy = null;

    public ?int $confirmingBook = null;

    /** Books ticked on the list, for stickers. @var list<int> */
    public array $picked = [];

    public bool $showStickers = false;

    /** today | range | picked */
    public string $stickerMode = LibraryStickerService::MODE_TODAY;

    public string $stickerFrom = '';

    public string $stickerTo = '';

    /** The first free sticker on a half-used sheet, 1 to 24. */
    public string $stickerStart = '1';

    public function mount(): void
    {
        abort_unless(Gate::allows('library.books'), 403);

        $this->form = $this->blankForm();

        // A ?book= of another library (or of none) simply does not open.
        if ($this->viewingId !== null && $this->findBook($this->viewingId) === null) {
            $this->viewingId = null;
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'category', 'language', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'category', 'language', 'status']);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->category !== '' || $this->language !== '' || $this->status !== '';
    }

    // ================================================================ drawer

    public function view(int $id): void
    {
        $book = $this->findBook($id);

        if ($book === null) {
            return;
        }

        $this->closeDrawer();
        $this->viewingId = $book->id;
    }

    public function closeDrawer(): void
    {
        $this->viewingId = null;
        $this->showForm = false;
        $this->showStickers = false;
        $this->editingId = null;
        $this->form = $this->blankForm();
        $this->copies = '1';
        $this->bookNumbers = '';
        $this->addCount = '1';
        $this->addNumbers = '';
        $this->resetValidation();
    }

    public function startAdding(): void
    {
        if ($this->denies('library.books:add') || $this->library() === null) {
            return;
        }

        $this->closeDrawer();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        if ($this->denies('library.books:edit')) {
            return;
        }

        $book = $this->findBook($id);

        if ($book === null) {
            return;
        }

        $this->closeDrawer();
        $this->editingId = $book->id;
        $this->form = [
            ...$this->blankForm(),
            ...collect($book->only(['title', 'author', 'publisher', 'edition', 'isbn', 'rack', 'notes']))->map(fn ($v) => (string) $v)->all(),
            'published_year' => (string) ($book->published_year ?? ''),
            'price' => (string) ($book->price ?? ''),
            'category_code' => (string) $book->category_code,
            'language_code' => (string) $book->language_code,
        ];
        $this->showForm = true;
    }

    public function save(LibraryBookService $books): void
    {
        if ($this->denies($this->editingId ? 'library.books:edit' : 'library.books:add')) {
            return;
        }

        $book = $this->editingId ? $this->findBook($this->editingId) : null;
        $library = $book?->library ?? $this->library();

        if ($library === null || ($this->editingId && $book === null)) {
            return;
        }

        if (! $this->editingId) {
            $this->validate(
                ['copies' => ['required', 'integer', 'min:1', 'max:'.LibraryBookService::MAX_COPIES]],
                [],
                ['copies' => __('copies')],
            );
        }

        try {
            $saved = $books->save($book, [...$this->form, 'library_id' => $library->id]);

            if (! $this->editingId) {
                try {
                    $books->addCopies($saved, (int) $this->copies, $this->splitNumbers($this->bookNumbers));
                } catch (DomainRefusal $refusal) {
                    // The book is in; only its copies were refused. Open it,
                    // so the librarian adds them there with the reason in view.
                    $this->closeDrawer();
                    $this->viewingId = $saved->id;
                    $this->addNumbers = $this->bookNumbers;
                    $this->toastError(__('“:title” was added, but its copies were not: :reason', ['title' => $saved->title, 'reason' => $refusal->getMessage()]));

                    return;
                }
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }

            return;
        } catch (DomainRefusal $refusal) {
            $this->addError('form.'.($refusal->field ?? 'title'), $refusal->getMessage());
            $this->toastError($refusal->getMessage());

            return;
        }

        $wasEditing = (bool) $this->editingId;
        $copyCount = max((int) $this->copies, count($this->splitNumbers($this->bookNumbers)));
        $this->closeDrawer();
        $this->viewingId = $saved->id;
        $this->toast($wasEditing
            ? __('“:title” saved.', ['title' => $saved->title])
            : trans_choice('{1}“:title” added with 1 copy.|[2,*]“:title” added with :count copies.', $copyCount, ['title' => $saved->title, 'count' => $copyCount]));
    }

    #[Can('library.books:add')]
    public function addCopies(LibraryBookService $books): void
    {
        $book = $this->viewingId ? $this->findBook($this->viewingId) : null;

        if ($book === null) {
            return;
        }

        $this->validate(
            ['addCount' => ['required', 'integer', 'min:0', 'max:'.LibraryBookService::MAX_COPIES]],
            [],
            ['addCount' => __('copies')],
        );

        try {
            $made = $books->addCopies($book, (int) $this->addCount, $this->splitNumbers($this->addNumbers));
        } catch (DomainRefusal $refusal) {
            $this->addError($refusal->field === 'accession_nos' ? 'addNumbers' : 'addCount', $refusal->getMessage());

            return;
        }

        $this->addCount = '1';
        $this->addNumbers = '';
        $this->resetValidation();
        $this->toast(trans_choice('{1}1 copy added: :numbers.|[2,*]:count copies added: :numbers.', $made->count(), [
            'count' => $made->count(),
            'numbers' => $this->numberSpan($made->pluck('accession_no')->all()),
        ]));
    }

    #[Can('library.books:edit')]
    public function setCopyStatus(int $copyId, string $status, LibraryBookService $books): void
    {
        $copy = $this->findCopy($copyId);

        if ($copy === null) {
            return;
        }

        try {
            $books->setCopyStatus($copy, $status);
            $this->toast(__('Book :no is now :status.', ['no' => $copy->accession_no, 'status' => mb_strtolower(LibraryCopy::statusLabel($status))]));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    public function confirmRemoveCopy(int $copyId): void
    {
        if ($this->denies('library.books:delete')) {
            return;
        }

        $this->confirmingCopy = $this->findCopy($copyId)?->id;
    }

    #[Can('library.books:delete')]
    public function removeCopy(LibraryBookService $books): void
    {
        $copy = $this->confirmingCopy ? $this->findCopy($this->confirmingCopy) : null;
        $this->confirmingCopy = null;

        if ($copy === null) {
            return;
        }

        try {
            $books->removeCopy($copy);
            $this->toast(__('Book :no removed.', ['no' => $copy->accession_no]));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    public function confirmRemoveBook(int $id): void
    {
        if ($this->denies('library.books:delete')) {
            return;
        }

        $this->confirmingBook = $this->findBook($id)?->id;
    }

    #[Can('library.books:delete')]
    public function removeBook(LibraryBookService $books): void
    {
        $book = $this->confirmingBook ? $this->findBook($this->confirmingBook) : null;
        $this->confirmingBook = null;

        if ($book === null) {
            return;
        }

        try {
            $books->removeBook($book);
            $this->closeDrawer();
            $this->picked = array_values(array_diff($this->picked, [$book->id]));
            $this->toast(__('“:title” removed.', ['title' => $book->title]));
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());
        }
    }

    // ============================================================== stickers

    public function openStickers(?string $mode = null): void
    {
        $this->closeDrawer();
        $this->stickerMode = in_array($mode, LibraryStickerService::MODES, true)
            ? $mode
            : ($this->picked !== [] ? LibraryStickerService::MODE_BOOKS : LibraryStickerService::MODE_TODAY);
        $this->showStickers = true;
    }

    public function clearPicked(): void
    {
        $this->picked = [];
    }

    /**
     * The sticker sheet's address for what is chosen, and how many stickers
     * it holds - nothing to print, no address.
     *
     * @return array{count: int, url: string|null, error: string|null}
     */
    public function stickerSheet(): array
    {
        $library = $this->library();

        if ($library === null) {
            return ['count' => 0, 'url' => null, 'error' => null];
        }

        $choice = [
            'mode' => $this->stickerMode,
            'from' => $this->stickerFrom,
            'to' => $this->stickerTo,
            'books' => array_map('intval', $this->picked),
            'start' => (int) $this->stickerStart,
        ];

        try {
            $count = app(LibraryStickerService::class)->copies($library, $choice)->count();
        } catch (DomainRefusal $refusal) {
            return ['count' => 0, 'url' => null, 'error' => $refusal->getMessage()];
        }

        return [
            'count' => $count,
            'url' => $count > 0 ? route('library.stickers', ['library' => $library->id, ...array_filter($choice, fn ($v) => $v !== '' && $v !== [])]) : null,
            'error' => null,
        ];
    }

    #[Layout('components.layouts.app')]
    public function render(LibraryBookService $books, LookupCatalogue $lookups)
    {
        $library = $this->library();

        $list = $library
            ? $books->catalogue($library, [
                'search' => $this->search,
                'category' => $this->category,
                'language' => $this->language,
                'status' => $this->status,
            ])->paginate(25)
            : null;

        $viewing = $this->viewingId ? $this->findBook($this->viewingId) : null;
        $copies = $viewing
            ? $viewing->copies()->orderByRaw('LENGTH(accession_no)')->orderBy('accession_no')->get()
            : collect();
        $openIssues = $copies->where('status', LibraryCopy::STATUS_ISSUED)->isNotEmpty()
            ? LibraryIssue::query()->open()
                ->whereIn('library_copy_id', $copies->pluck('id'))
                ->with(['member.student', 'member.staff'])
                ->get()
                ->keyBy('library_copy_id')
            : collect();

        return view('livewire.library.books', [
            'library' => $library,
            'books' => $list,
            'hasBooks' => $library !== null && ($list?->total() > 0 || $library->books()->exists()),
            'categories' => $lookups->options('library_category'),
            'languages' => $lookups->options('library_language'),
            'statuses' => collect(LibraryCopy::STATUSES)->mapWithKeys(fn (string $s) => [$s => LibraryCopy::statusLabel($s)])->all(),
            'viewing' => $viewing,
            'copyRows' => $copies,
            'openIssues' => $openIssues,
            'nextNumber' => ($viewing || ($this->showForm && ! $this->editingId)) && $library ? $books->nextAccessionNo($viewing?->library ?? $library) : null,
            'stickers' => $this->showStickers ? $this->stickerSheet() : null,
            'confirmCopy' => $this->confirmingCopy ? $copies->firstWhere('id', $this->confirmingCopy) : null,
            'confirmBook' => $this->confirmingBook ? $this->findBook($this->confirmingBook) : null,
        ]);
    }

    // ============================================================= internals

    private function library(): ?Library
    {
        return app(LibraryScope::class)->current();
    }

    /** A book of a library this login works in, or null. */
    private function findBook(int $id): ?LibraryBook
    {
        /** @var LibraryBook|null */
        return app(LibraryScope::class)->onLibraries(LibraryBook::query())->with('library')->find($id);
    }

    private function findCopy(int $id): ?LibraryCopy
    {
        /** @var LibraryCopy|null */
        return app(LibraryScope::class)->onLibraries(LibraryCopy::query())->find($id);
    }

    /** @return list<string> */
    private function splitNumbers(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;\r\n]+/', $text) ?: []), fn ($n) => $n !== ''));
    }

    /** "P-0004 to P-0006", or the numbers themselves when there are few. @param list<string> $numbers */
    private function numberSpan(array $numbers): string
    {
        return count($numbers) > 3 ? __(':first to :last', ['first' => $numbers[0], 'last' => end($numbers)]) : implode(', ', $numbers);
    }

    /** @return array<string, string> */
    private function blankForm(): array
    {
        return [
            'title' => '',
            'author' => '',
            'publisher' => '',
            'edition' => '',
            'published_year' => '',
            'isbn' => '',
            'category_code' => '',
            'language_code' => '',
            'rack' => '',
            'price' => '',
            'notes' => '',
        ];
    }
}
