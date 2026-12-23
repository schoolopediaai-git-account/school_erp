<?php

namespace App\Livewire\Library;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\Staff;
use App\Models\Student;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryBorrower;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryFineService;
use App\Services\Library\LibraryMembershipService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\LibraryScope;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The counter (LIBRARY_PLAN.md §7; L-13): the librarian's main page. Two
 * jobs, one at a time, each with one big box that a barcode scanner types
 * into (the code, then Enter) as well as a person does.
 *
 *   Lend      - the box first finds the borrower (name, admission number,
 *               employee code, or the ID card's barcode, which carries the
 *               same number; or pick them from a class), then takes book
 *               numbers or a title into a list, each one checked as it goes
 *               in. "Lend" sends the list in one go.
 *   Take back - the box takes a book number and shows who has it; Enter
 *               again (or the button) takes it back. Damaged and Lost are
 *               buttons beside it.
 *
 * Renew and "Wrong entry" sit on the borrower's books in hand. After every
 * action the box empties and takes the focus again, so the next scan lands
 * in it. All the rules live in LibraryCirculationService and
 * LibraryMembershipService; this screen only asks them and says the answer.
 */
class Counter extends Component
{
    use InteractsWithToasts;

    public const MODE_LEND = 'lend';

    public const MODE_RETURN = 'return';

    /** Done just now, kept on the page for reassurance. */
    private const RECENT = 6;

    #[Url]
    public string $mode = self::MODE_LEND;

    /** The borrower, "student:12" or "staff:4" - in the URL so Members can link here. */
    #[Url]
    public string $who = '';

    /** The big box. */
    public string $term = '';

    /** What was last typed and matched several things, to list them. */
    public string $searched = '';

    /** Picking a borrower from a class instead of typing. */
    public ?int $class = null;

    public ?int $section = null;

    /** Copies in the lending list. @var list<int> */
    public array $basket = [];

    /** The return date, Y-m-d. */
    public string $dueOn = '';

    /** Why more than the limit is lent, when it is. */
    public string $overrideReason = '';

    /** A plain sentence under the box: ['kind' => error|warning|info, 'text' => ..., 'copy' => ?int]. @var array<string, mixed>|null */
    public ?array $notice = null;

    /** The copy shown for taking back. */
    public ?int $returning = null;

    /** Damaged or lost, waiting for the confirm. */
    public ?string $confirmingCondition = null;

    /** What a damaged or lost copy is charged - the book's price until the librarian changes it. */
    public string $fineAmount = '';

    /** The fine being waived, and why (L-20). */
    public ?int $waiving = null;

    public string $waiveReason = '';

    /** A staff member's fine being marked paid in cash. */
    public ?int $collecting = null;

    /** The entry being cancelled as a mistake, and why. */
    public ?int $cancelling = null;

    public string $cancelReason = '';

    /** @var list<array{kind: string, text: string, at: string, fines?: list<int>}> */
    public array $recent = [];

    public function mount(): void
    {
        abort_unless(Gate::allows('library.counter'), 403);

        if (! in_array($this->mode, [self::MODE_LEND, self::MODE_RETURN], true)) {
            $this->mode = self::MODE_LEND;
        }

        if ($this->who !== '' && $this->person() === null) {
            $this->who = '';
        }

        $this->dueOn = $this->defaultDue();
    }

    public function switchMode(string $mode): void
    {
        $this->mode = $mode === self::MODE_RETURN ? self::MODE_RETURN : self::MODE_LEND;
        $this->term = '';
        $this->searched = '';
        $this->notice = null;
        $this->returning = null;
        $this->focusBox();
    }

    /** The big box was sent - Enter, or the scanner's Enter. */
    public function go(): void
    {
        $term = trim($this->term);
        $this->term = '';
        $this->searched = '';
        $this->notice = null;

        if ($this->library() === null) {
            return;
        }

        if ($this->mode === self::MODE_RETURN) {
            $term === '' ? ($this->returning ? $this->takeBack() : null) : $this->findForReturn($term);
        } elseif ($term !== '') {
            $this->who === '' ? $this->findBorrower($term) : $this->findBook($term);
        }

        $this->focusBox();
    }

    /* ------------------------------------------------------------ lend */

    public function pick(string $who): void
    {
        $this->who = $who;

        if ($this->person() === null) {
            $this->who = '';

            return;
        }

        $this->basket = [];
        $this->overrideReason = '';
        $this->dueOn = $this->defaultDue();
        $this->searched = '';
        $this->notice = null;
        $this->resetValidation();
        $this->focusBox();
    }

    /** Done with this borrower - the next one in the queue. */
    public function clearBorrower(): void
    {
        $this->who = '';
        $this->basket = [];
        $this->overrideReason = '';
        $this->searched = '';
        $this->notice = null;
        $this->dueOn = $this->defaultDue();
        $this->resetValidation();
        $this->focusBox();
    }

    /** A new class always starts with no section chosen. */
    public function updatedClass(): void
    {
        $this->section = null;
    }

    /** A non-member at a library that does not make members by itself: "make a member now?" - yes. */
    #[Can('library.counter:add')]
    public function makeMember(LibraryMembershipService $membership): void
    {
        $library = $this->library();
        $person = $this->person();

        if ($library === null || $person === null) {
            return;
        }

        try {
            $membership->memberFor($library, $person);
        } catch (DomainRefusal $refusal) {
            $this->notice = ['kind' => 'error', 'text' => $refusal->getMessage()];

            return;
        }

        $this->toast(__(':name is now a member of :library.', ['name' => $person->fullName(), 'library' => $library->name]));
        $this->focusBox();
    }

    /** A title from the search: put a copy from the shelf in the list. */
    public function addBook(int $bookId, LibraryCirculationService $circulation): void
    {
        $library = $this->library();
        $book = $library ? LibraryBook::query()->where('library_id', $library->id)->find($bookId) : null;

        if ($book === null) {
            return;
        }

        $this->term = '';
        $this->searched = '';
        $copy = $circulation->shelfCopy($book, $this->basket);

        if ($copy === null) {
            $this->notice = ['kind' => 'error', 'text' => __('No copy of “:title” is on the shelf now.', ['title' => $book->title])];
        } else {
            $this->addCopy($copy);
        }

        $this->focusBox();
    }

    /** A book number picked from the suggestions under the box. */
    public function addSuggestedCopy(int $copyId): void
    {
        $copy = $this->ownCopy($copyId);
        $this->term = '';
        $this->searched = '';
        $this->notice = null;

        if ($copy !== null) {
            $this->addCopy($copy);
        }

        $this->focusBox();
    }

    public function removeFromBasket(int $copyId): void
    {
        $this->basket = array_values(array_diff($this->basket, [$copyId]));
        $this->notice = null;
        $this->focusBox();
    }

    #[Can('library.counter:add')]
    public function lend(LibraryCirculationService $circulation, LibraryMembershipService $membership): void
    {
        $library = $this->library();
        $person = $this->person();

        if ($library === null || $person === null) {
            return;
        }

        $this->resetValidation();

        if ($this->basket === []) {
            $this->notice = ['kind' => 'error', 'text' => __('Scan or type at least one book number.')];
            $this->focusBox();

            return;
        }

        $this->validate(
            ['dueOn' => ['required', 'date_format:Y-m-d']],
            ['dueOn.required' => __('Pick the return date.'), 'dueOn.date_format' => __('Enter the date as dd/mm/yyyy.')],
        );

        $due = Carbon::createFromFormat('Y-m-d', $this->dueOn)->startOfDay();

        try {
            if (! $membership->isMember($library, $person)) {
                throw new DomainRefusal($membership->borrowerFor($library, $person)->note ?? __(':name is not a member.', ['name' => $person->fullName()]));
            }

            $member = $membership->memberFor($library, $person);
            $copies = LibraryCopy::query()->withTrashed()->whereKey($this->basket)->get()->all();
            $issues = $circulation->issue($member, $copies, $due, $this->overrideReason);
        } catch (DomainRefusal $refusal) {
            match ($refusal->field) {
                'override_reason' => $this->addError('overrideReason', $refusal->getMessage()),
                'due_on' => $this->addError('dueOn', $refusal->getMessage()),
                default => $this->notice = ['kind' => 'error', 'text' => $refusal->getMessage()],
            };

            return;
        }

        $message = trans_choice(
            '{1}1 book given to :name — return by :date.|[2,*]:count books given to :name — return by :date.',
            $issues->count(),
            ['count' => $issues->count(), 'name' => $person->fullName(), 'date' => $issues->first()->due_on->format('d/m/Y')],
        );

        $this->toast($message);
        $this->remember('lend', $message);
        $this->clearBorrower();
    }

    /* ------------------------------------------------------- take back */

    /** Take back the copy on show: fine, or - after the confirm - damaged or lost. */
    public function takeBack(?string $condition = null, ?LibraryCirculationService $circulation = null): void
    {
        if ($this->denies('library.counter:edit')) {
            return;
        }

        $circulation ??= app(LibraryCirculationService::class);
        $condition ??= $this->confirmingCondition ?? LibraryIssue::CONDITION_OK;
        $this->confirmingCondition = null;
        $copy = $this->ownCopy($this->returning);

        if ($copy === null) {
            $this->returning = null;

            return;
        }

        $open = $circulation->openIssueFor($copy);
        $name = $open?->member?->name() ?? '';

        try {
            $issue = $circulation->return($copy, $condition, $condition === LibraryIssue::CONDITION_OK ? null : $this->fineAmount);
        } catch (DomainRefusal $refusal) {
            // A mistyped amount: the dialog stays open on it.
            if ($refusal->field === 'fine_amount') {
                $this->confirmingCondition = $condition;
                $this->addError('fineAmount', $refusal->getMessage());

                return;
            }

            $this->notice = ['kind' => 'error', 'text' => $refusal->getMessage()];
            $this->returning = null;
            $this->focusBox();

            return;
        }

        $this->fineAmount = '';
        $this->resetValidation('fineAmount');

        $title = $copy->book?->title ?? $copy->accession_no;
        $late = $issue->due_on->lessThan(Carbon::parse($issue->returned_at)->startOfDay())
            ? (int) $issue->due_on->diffInDays(Carbon::parse($issue->returned_at)->startOfDay())
            : 0;

        $message = match ($condition) {
            LibraryIssue::CONDITION_DAMAGED => __('Book returned: “:title” (:no) from :name. Marked damaged.', ['title' => $title, 'no' => $copy->accession_no, 'name' => $name]),
            LibraryIssue::CONDITION_LOST => __('“:title” (:no) marked lost. :name had it.', ['title' => $title, 'no' => $copy->accession_no, 'name' => $name]),
            default => __('Book returned: “:title” (:no) from :name.', ['title' => $title, 'no' => $copy->accession_no, 'name' => $name]),
        };

        if ($late > 0) {
            $message .= ' '.trans_choice('{1}It was 1 day late.|[2,*]It was :count days late.', $late, ['count' => $late]);
        }

        /** @var Collection<int, LibraryFine> $fines */
        $fines = $issue->getRelation('fines');

        foreach ($fines as $fine) {
            $message .= ' '.self::fineSentence($fine);
        }

        $this->returning = null;
        $this->toast($message);
        $this->remember($condition === LibraryIssue::CONDITION_OK && $fines->isEmpty() ? 'return' : 'warning', $message, $fines->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->focusBox();
    }

    /** "₹12.00 late fine added to the fees." - or, for staff, collect it in cash. */
    public static function fineSentence(LibraryFine $fine): string
    {
        $what = match ($fine->kind) {
            LibraryFine::KIND_LOST => __(':amount for the lost book', ['amount' => Money::rupees((float) $fine->amount)]),
            LibraryFine::KIND_DAMAGED => __(':amount for the damage', ['amount' => Money::rupees((float) $fine->amount)]),
            default => __(':amount late fine', ['amount' => Money::rupees((float) $fine->amount)]),
        };

        return $fine->inFees()
            ? __(':what added to the fees.', ['what' => $what])
            : __(':what — not in the fees, take it in cash.', ['what' => $what]);
    }

    public function confirmCondition(string $condition): void
    {
        if ($this->denies('library.counter:edit')) {
            return;
        }

        $this->confirmingCondition = in_array($condition, [LibraryIssue::CONDITION_DAMAGED, LibraryIssue::CONDITION_LOST], true) ? $condition : null;
        $this->resetValidation('fineAmount');
        $this->fineAmount = '';

        // The book's price, ready to change - where this library charges.
        $library = $this->library();
        $copy = $this->ownCopy($this->returning);
        $open = $copy ? app(LibraryCirculationService::class)->openIssueFor($copy) : null;

        if ($this->confirmingCondition && $library?->fine_enabled && $open) {
            $open->setRelation('copy', $copy);
            $this->fineAmount = app(LibraryFineService::class)->bookPrice($open) ?? '0';
        }
    }

    public function cancelCondition(): void
    {
        $this->confirmingCondition = null;
        $this->fineAmount = '';
        $this->resetValidation('fineAmount');
        $this->focusBox();
    }

    /* ------------------------------------------------------------ fines */

    public function askWaive(int $fineId): void
    {
        if ($this->denies('library.counter:edit') || $this->ownFine($fineId) === null) {
            return;
        }

        $this->waiving = $fineId;
        $this->waiveReason = '';
        $this->resetValidation('waiveReason');
    }

    public function closeWaive(): void
    {
        $this->waiving = null;
        $this->waiveReason = '';
        $this->resetValidation('waiveReason');
        $this->focusBox();
    }

    /** Waive the fine, with the reason: off the student's fees, or off the staff member's account. */
    #[Can('library.counter:edit')]
    public function waiveFine(LibraryFineService $fines): void
    {
        $fine = $this->ownFine($this->waiving);

        if ($fine === null) {
            $this->closeWaive();

            return;
        }

        $this->validate(
            ['waiveReason' => ['required', 'string', 'max:255']],
            ['waiveReason.required' => __('Write why you are removing the fine.')],
        );

        try {
            $fines->waive($fine, $this->waiveReason);
        } catch (DomainRefusal $refusal) {
            $this->addError('waiveReason', $refusal->getMessage());

            return;
        }

        $message = __(':amount fine removed for :name (:kind).', [
            'amount' => Money::rupees((float) $fine->amount),
            'kind' => mb_strtolower(LibraryFine::kindLabel($fine->kind)),
            'name' => $fine->member?->name() ?? '',
        ]);

        $this->closeWaive();
        $this->toast($message);
        $this->remember('warning', $message);
    }

    public function askCollect(int $fineId): void
    {
        if ($this->denies('library.counter:edit') || $this->ownFine($fineId) === null) {
            return;
        }

        $this->collecting = $fineId;
    }

    public function closeCollect(): void
    {
        $this->collecting = null;
        $this->focusBox();
    }

    /** A staff member's fine, paid in cash at the library. */
    #[Can('library.counter:edit')]
    public function collectFine(LibraryFineService $fines): void
    {
        $fine = $this->ownFine($this->collecting);
        $this->collecting = null;

        if ($fine === null) {
            return;
        }

        try {
            $fines->markCollected($fine);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $message = __(':amount fine paid in cash by :name.', ['amount' => Money::rupees((float) $fine->amount), 'name' => $fine->member?->name() ?? '']);
        $this->toast($message);
        $this->remember('return', $message);
        $this->focusBox();
    }

    /** Show a book out of the library for taking back (from the title search). */
    public function showReturn(int $copyId): void
    {
        $this->term = '';
        $this->searched = '';
        $this->notice = null;

        if ($this->ownCopy($copyId) !== null) {
            $this->mode = self::MODE_RETURN;
            $this->returning = $copyId;
        }

        $this->focusBox();
    }

    public function closeReturn(): void
    {
        $this->returning = null;
        $this->focusBox();
    }

    /* ----------------------------------------------- renew, wrong entry */

    #[Can('library.counter:edit')]
    public function renew(int $issueId, LibraryCirculationService $circulation): void
    {
        $issue = $this->ownIssue($issueId);

        if ($issue === null) {
            return;
        }

        try {
            $issue = $circulation->renew($issue);
        } catch (DomainRefusal $refusal) {
            $this->toastError($refusal->getMessage());

            return;
        }

        $message = __('More days given: :name now returns “:title” by :date.', [
            'title' => $issue->copy?->book?->title ?? '—',
            'name' => $issue->member?->name() ?? '',
            'date' => $issue->due_on->format('d/m/Y'),
        ]);

        $this->toast($message);
        $this->remember('renew', $message);
        $this->focusBox();
    }

    public function confirmCancel(int $issueId, LibraryCirculationService $circulation): void
    {
        if ($this->denies('library.counter:delete')) {
            return;
        }

        $issue = $this->ownIssue($issueId);

        if ($issue === null) {
            return;
        }

        // The rule the service applies, said before the dialog rather than after it.
        if (! $circulation->canCancel($issue)) {
            $this->toastError(__('This entry is more than a day old. Only the admin can delete it now.'));

            return;
        }

        $this->cancelling = $issue->id;
        $this->cancelReason = '';
        $this->resetValidation('cancelReason');
    }

    public function closeCancel(): void
    {
        $this->cancelling = null;
        $this->cancelReason = '';
        $this->resetValidation('cancelReason');
        $this->focusBox();
    }

    #[Can('library.counter:delete')]
    public function cancelEntry(LibraryCirculationService $circulation): void
    {
        $issue = $this->ownIssue($this->cancelling);

        if ($issue === null) {
            $this->closeCancel();

            return;
        }

        $this->validate(
            ['cancelReason' => ['required', 'string', 'max:255']],
            ['cancelReason.required' => __('Write why the entry was wrong.')],
        );

        try {
            $circulation->cancel($issue, $this->cancelReason);
        } catch (DomainRefusal $refusal) {
            $this->addError('cancelReason', $refusal->getMessage());

            return;
        }

        $message = __('Wrong entry deleted. “:title” is back on the shelf and not with :name.', [
            'title' => $issue->copy?->book?->title ?? '—',
            'name' => $issue->member?->name() ?? '',
        ]);

        if ($this->returning === $issue->library_copy_id) {
            $this->returning = null;
        }

        $this->closeCancel();
        $this->toast($message);
        $this->remember('warning', $message);
    }

    #[Layout('components.layouts.app')]
    public function render(LibraryMembershipService $membership, LibraryCirculationService $circulation)
    {
        $library = $this->library();
        $borrower = null;
        $member = null;
        $inHand = collect();
        $basketRows = [];
        $overLimit = false;
        $results = collect();
        $classList = collect();
        $bookResults = collect();
        $suggestions = [];
        $returnResults = collect();
        $returnIssue = null;
        $canMakeMember = false;
        $owed = collect();

        if ($library !== null) {
            $person = $this->person();

            if ($this->mode === self::MODE_LEND && $person !== null) {
                $borrower = $membership->borrowerFor($library, $person);
                $member = $this->memberOf($library, $borrower);
                // "Make a member now?" - only where it would be allowed: a
                // student of this library's classes (or of none), staff where
                // staff borrow.
                $canMakeMember = ! $borrower->isMember && ($person instanceof Staff
                    ? $library->staff_allowed
                    : in_array($membership->libraryFor($person)?->id, [null, $library->id], true));
                $inHand = $circulation->booksInHand($member);
                $owed = app(LibraryFineService::class)->owedBy($member);

                $copies = LibraryCopy::query()->withTrashed()->whereKey($this->basket)->with(['book', 'library'])->get()->keyBy('id');

                foreach ($this->basket as $copyId) {
                    if ($copy = $copies->get($copyId)) {
                        $verdict = $circulation->check($member, $copy, count($this->basket) - 1);
                        $overLimit = $overLimit || $verdict['over_limit'];
                        $basketRows[] = ['copy' => $copy, 'blocks' => $verdict['blocks'], 'warnings' => $verdict['warnings']];
                    }
                }

                if ($this->searched !== '') {
                    $bookResults = $circulation->booksToLend($library, $this->searched);
                }

                $suggestions = $this->suggestions($library, $circulation);
            } elseif ($this->mode === self::MODE_LEND) {
                if ($this->searched !== '') {
                    $results = $membership->findBorrower($library, $this->searched);
                } elseif ($this->class) {
                    $roster = $membership->studentRoster($library, $this->class, $this->section)
                        ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])
                        ->limit(120)
                        ->get();
                    $standings = $membership->standings($library, $roster);
                    $classList = $roster->map(fn (Student $s) => [
                        'student' => $s,
                        'standing' => $standings[$s->id]['standing'],
                        'books' => $standings[$s->id]['books'],
                    ]);
                }
            } else {
                if ($this->returning && $copy = $this->ownCopy($this->returning)) {
                    $returnIssue = $circulation->openIssueFor($copy);
                    $returnIssue?->load(['copy.book', 'member.student.currentEnrollment.schoolClass', 'member.student.currentEnrollment.section', 'member.student.photo', 'member.staff.photo']);

                    if ($returnIssue === null) {
                        $this->returning = null;
                    }
                }

                if ($this->searched !== '') {
                    $returnResults = $circulation->openIssuesByTitle($library, $this->searched);
                }

                $suggestions = $this->returnSuggestions($library);
            }
        }

        return view('livewire.library.counter', [
            'library' => $library,
            'borrower' => $borrower,
            'member' => $member,
            'canMakeMember' => $canMakeMember,
            'inHand' => $inHand,
            'basketRows' => $basketRows,
            'overLimit' => $overLimit,
            'results' => $results,
            'classList' => $classList,
            'bookResults' => $bookResults,
            'suggestions' => $suggestions,
            'returnIssue' => $returnIssue,
            'returnResults' => $returnResults,
            'classes' => $library ? $this->classOptions($library) : [],
            'sections' => $this->sectionOptions(),
            'cancellingIssue' => $this->cancelling ? $this->ownIssue($this->cancelling)?->load(['copy.book', 'member.student', 'member.staff']) : null,
            'finePreview' => $returnIssue ? $this->finePreview($library, $returnIssue) : null,
            'fineEnabled' => (bool) $library?->fine_enabled,
            'owed' => $owed,
            'recentFines' => $this->recentFines(),
            'waivingFine' => $this->waiving ? $this->ownFine($this->waiving) : null,
            'collectingFine' => $this->collecting ? $this->ownFine($this->collecting) : null,
        ]);
    }

    /**
     * The fine for a late book, shown before it is taken back - the figure
     * LibraryFineService will charge, and where it goes.
     */
    private function finePreview(?Library $library, LibraryIssue $issue): ?string
    {
        if ($library === null || ! $library->fine_enabled || $issue->daysLate() === 0) {
            return null;
        }

        $preview = app(LibraryFineService::class)->preview($library, $issue);

        if ($preview['late'] === null) {
            return null;
        }

        return __(':amount (:days) — :where', [
            'amount' => Money::rupees((float) $preview['late']),
            'days' => trans_choice('{1}1 day|[2,*]:count days', $preview['days'], ['count' => $preview['days']]),
            'where' => $preview['in_fees'] ? __('added to the fees when the book comes back') : __('not in the fees, take it in cash'),
        ]);
    }

    /**
     * The fines charged on this page and still owed, for the Waive link
     * beside the line in "Done just now".
     *
     * @return array<int, LibraryFine> fine id => fine
     */
    private function recentFines(): array
    {
        $ids = collect($this->recent)->pluck('fines')->flatten()->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $library = $this->library();

        if ($ids === [] || $library === null) {
            return [];
        }

        $fines = LibraryFine::query()->where('library_id', $library->id)->whereKey($ids)->whereNull('waived_at')->whereNull('collected_at')->get();
        $figures = app(LibraryFineService::class)->figures($fines);

        return $fines->filter(fn (LibraryFine $f) => $figures[$f->id]['outstanding'] > 0.004)->keyBy('id')->all();
    }

    /** A fine of the library being worked in. */
    private function ownFine(?int $fineId): ?LibraryFine
    {
        $library = $this->library();

        return $library && $fineId
            ? LibraryFine::query()->where('library_id', $library->id)->with(['member.student', 'member.staff', 'issue.copy.book'])->find($fineId)
            : null;
    }

    /* --------------------------------------------------------- helpers */

    private function findBorrower(string $term): void
    {
        $library = $this->library();
        $found = app(LibraryMembershipService::class)->findBorrower($library, $term);
        $exact = $found->filter(fn (LibraryBorrower $b) => strcasecmp((string) $b->memberId(), $term) === 0);

        if ($exact->count() === 1 || $found->count() === 1) {
            $one = $exact->count() === 1 ? $exact->first() : $found->first();
            $this->pick($one->type().':'.$one->person->id);

            return;
        }

        if ($found->isNotEmpty()) {
            $this->searched = $term;

            return;
        }

        // A book number typed with nobody chosen: say who has it.
        $copy = app(LibraryBookService::class)->findCopy($term);

        if ($copy !== null && $copy->library_id === $library->id) {
            $open = app(LibraryCirculationService::class)->openIssueFor($copy);
            $this->notice = $open
                ? ['kind' => 'info', 'text' => __('Book :no is with :name. Take it back?', ['no' => $copy->accession_no, 'name' => $open->member?->name()]), 'copy' => $copy->id]
                : ['kind' => 'info', 'text' => __(':no is a book number. First find who is taking the book, then scan it.', ['no' => $copy->accession_no])];

            return;
        }

        $this->notice = ['kind' => 'error', 'text' => __('Nobody found for “:term”. Try part of the name, or the admission number.', ['term' => $term])];
    }

    private function findBook(string $term): void
    {
        $library = $this->library();
        $copy = app(LibraryBookService::class)->findCopy($term);

        if ($copy !== null) {
            $this->addCopy($copy);

            return;
        }

        // The next student's card scanned before anything was added: move to them.
        if ($this->basket === []) {
            $exact = app(LibraryMembershipService::class)->findBorrower($library, $term)
                ->filter(fn (LibraryBorrower $b) => strcasecmp((string) $b->memberId(), $term) === 0);

            if ($exact->count() === 1) {
                $this->pick($exact->first()->type().':'.$exact->first()->person->id);

                return;
            }
        }

        if (app(LibraryCirculationService::class)->booksToLend($library, $term)->isNotEmpty()) {
            $this->searched = $term;

            return;
        }

        $this->notice = ['kind' => 'error', 'text' => __('No book with the number or name “:term” in :library.', ['term' => $term, 'library' => $library->name])];
    }

    /** Check a copy against the borrower; into the list unless something blocks it. */
    private function addCopy(LibraryCopy $copy): void
    {
        $library = $this->library();
        $person = $this->person();

        if ($library === null || $person === null) {
            return;
        }

        if (in_array($copy->id, $this->basket, true)) {
            $this->notice = ['kind' => 'info', 'text' => __('Book :no is already in the list.', ['no' => $copy->accession_no])];

            return;
        }

        $membership = app(LibraryMembershipService::class);
        $member = $this->memberOf($library, $membership->borrowerFor($library, $person));
        $verdict = app(LibraryCirculationService::class)->check($member, $copy, count($this->basket));

        if ($verdict['blocks'] !== []) {
            $this->notice = ['kind' => 'error', 'text' => implode(' ', $verdict['blocks'])];

            return;
        }

        $this->basket[] = $copy->id;
    }

    private function findForReturn(string $term): void
    {
        $library = $this->library();
        $this->returning = null;
        $copy = app(LibraryBookService::class)->findCopy($term);

        if ($copy === null) {
            if (app(LibraryCirculationService::class)->openIssuesByTitle($library, $term)->isNotEmpty()) {
                $this->searched = $term;

                return;
            }

            $this->notice = ['kind' => 'error', 'text' => __('No book with the number “:term” is given out from :library.', ['term' => $term, 'library' => $library->name])];

            return;
        }

        if ($copy->library_id !== $library->id) {
            $theirs = $copy->library;
            $this->notice = ['kind' => 'error', 'text' => app(LibraryScope::class)->libraries()->contains('id', $copy->library_id)
                ? __('Book :no belongs to :library. Switch to it at the top of the page to take it back.', ['no' => $copy->accession_no, 'library' => $theirs?->name])
                : __('Book :no belongs to :library. Send it to that library.', ['no' => $copy->accession_no, 'library' => $theirs?->name ?? __('another library')])];

            return;
        }

        if ($copy->status !== LibraryCopy::STATUS_ISSUED) {
            $this->notice = ['kind' => 'info', 'text' => __('Book :no was not given out. It is marked “:status”.', ['no' => $copy->accession_no, 'status' => mb_strtolower(LibraryCopy::statusLabel($copy->status))])];

            return;
        }

        $this->returning = $copy->id;
    }

    /**
     * Their member row, or - for somebody who is a member without one yet
     * (auto membership) - an unsaved row to check against: no books, not
     * blocked. The real row is made only when a book is lent.
     */
    private function memberOf(Library $library, LibraryBorrower $borrower): LibraryMember
    {
        if ($borrower->member !== null) {
            return $borrower->member->setRelation('library', $library);
        }

        $member = new LibraryMember([
            'library_id' => $library->id,
            'member_type' => $borrower->type(),
            'student_id' => $borrower->isStudent() ? $borrower->person->id : null,
            'staff_id' => $borrower->isStudent() ? null : $borrower->person->id,
            'status' => LibraryMember::STATUS_ACTIVE,
        ]);

        return $member->setRelation('library', $library)->setRelation($borrower->isStudent() ? 'student' : 'staff', $borrower->person);
    }

    private function library(): ?Library
    {
        return app(LibraryScope::class)->current();
    }

    private function person(): Student|Staff|null
    {
        if (! str_contains($this->who, ':')) {
            return null;
        }

        [$type, $id] = explode(':', $this->who, 2);

        return match ($type) {
            'student' => Student::query()->where('status', 'ACTIVE')->with(['currentEnrollment.schoolClass', 'currentEnrollment.section', 'photo'])->find((int) $id),
            'staff' => Staff::query()->where('status', 'ACTIVE')->with('photo')->find((int) $id),
            default => null,
        };
    }

    /** A copy of the library being worked in. */
    /**
     * What drops down under the box while the librarian types a book: copies
     * whose number starts with what was typed, then titles and authors that
     * match. Two letters at least; a scanner's Enter never waits for this.
     *
     * @return list<array{type: string, id: int, title: string, detail: string, available: bool}>
     */
    private function suggestions(Library $library, LibraryCirculationService $circulation): array
    {
        $term = trim($this->term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        $copies = LibraryCopy::query()
            ->where('library_id', $library->id)
            ->where('accession_no', 'like', addcslashes($term, '%_\\').'%')
            ->whereNotIn('id', $this->basket ?: [0])
            ->with('book')
            ->orderBy('accession_no')
            ->limit(5)
            ->get()
            ->map(fn (LibraryCopy $copy) => [
                'type' => 'copy',
                'id' => $copy->id,
                'title' => $copy->accession_no.' · '.($copy->book?->title ?? '—'),
                'detail' => $copy->status === LibraryCopy::STATUS_AVAILABLE ? __('On the shelf') : __('Not on the shelf'),
                'available' => $copy->status === LibraryCopy::STATUS_AVAILABLE,
            ]);

        $books = $circulation->booksToLend($library, $term, 8 - $copies->count())
            ->map(fn (LibraryBook $book) => [
                'type' => 'book',
                'id' => $book->id,
                'title' => $book->title,
                'detail' => trim(($book->author ? $book->author.' · ' : '').trans_choice('{0}None on the shelf|{1}1 on the shelf|[2,*]:count on the shelf', $book->available_count)),
                'available' => $book->available_count > 0,
            ]);

        return $copies->concat($books)->values()->all();
    }

    /**
     * The same drop-down on Take back, from the books that are out only: a
     * book number that starts with what was typed, or a title / author.
     *
     * @return list<array{type: string, id: int, title: string, detail: string, available: bool}>
     */
    private function returnSuggestions(Library $library): array
    {
        $term = trim($this->term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        return LibraryIssue::query()
            ->open()
            ->where('library_id', $library->id)
            ->where(fn ($q) => $q
                ->whereHas('copy', fn ($c) => $c->where('accession_no', 'like', addcslashes($term, '%_\\').'%'))
                ->orWhereHas('copy.book', fn ($b) => $b->search($term)))
            ->with(['copy.book', 'member.student.currentEnrollment.schoolClass', 'member.student.currentEnrollment.section', 'member.staff'])
            ->orderBy('due_on')
            ->limit(8)
            ->get()
            ->map(function (LibraryIssue $issue) {
                $person = $issue->member?->student ?? $issue->member?->staff;
                $enrolment = $issue->member?->student?->currentEnrollment;
                $who = trim(($person?->fullName() ?? '—').($enrolment ? ' · '.$enrolment->schoolClass?->name.($enrolment->section ? '-'.$enrolment->section->name : '') : ''));
                $late = $issue->daysLate();

                return [
                    'type' => 'issue',
                    'id' => $issue->library_copy_id,
                    'title' => $issue->copy->accession_no.' · '.($issue->copy->book?->title ?? '—'),
                    'detail' => __('With :who', ['who' => $who]).' · '.($late > 0
                        ? trans_choice('{1}1 day late|[2,*]:count days late', $late)
                        : __('Return by :date', ['date' => $issue->due_on->format('d/m/Y')])),
                    'available' => $late <= 0,
                ];
            })
            ->values()
            ->all();
    }

    private function ownCopy(?int $copyId): ?LibraryCopy
    {
        $library = $this->library();

        return $library && $copyId ? LibraryCopy::query()->withTrashed()->where('library_id', $library->id)->with('book')->find($copyId) : null;
    }

    /** An open entry of the library being worked in. */
    private function ownIssue(?int $issueId): ?LibraryIssue
    {
        $library = $this->library();

        return $library && $issueId
            ? LibraryIssue::query()->open()->where('library_id', $library->id)->with(['copy.book', 'member.student', 'member.staff'])->find($issueId)
            : null;
    }

    private function defaultDue(): string
    {
        return today()->addDays($this->library()->loan_days ?? 15)->toDateString();
    }

    /** @param  list<int>  $fines  fines charged by this action, for their Waive link */
    private function remember(string $kind, string $text, array $fines = []): void
    {
        array_unshift($this->recent, ['kind' => $kind, 'text' => $text, 'at' => now()->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('H:i'), 'fines' => $fines]);
        $this->recent = array_slice($this->recent, 0, self::RECENT);
    }

    /** The box takes the focus again, so the next scan lands in it. */
    private function focusBox(): void
    {
        $this->dispatch('counter-focus');
    }

    /** @return array<int, string> the classes this library serves, in school order */
    private function classOptions(Library $library): array
    {
        return array_intersect_key(
            app(ClassSectionOptions::class)->classes(),
            array_flip($library->classes()->pluck('school_classes.id')->all()),
        );
    }

    /** @return array<int, string> */
    private function sectionOptions(): array
    {
        $library = $this->library();

        if (! $this->class || $library === null || ! $library->classes()->whereKey($this->class)->exists()) {
            return [];
        }

        return app(ClassSectionOptions::class)->sections($this->class);
    }
}
