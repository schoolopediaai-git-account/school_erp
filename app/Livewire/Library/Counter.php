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
use App\Models\Role;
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
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The counter (LIBRARY_PLAN.md §7; L-13): the librarian's main page. The big
 * box at the top gives books; the list below it holds every book that is
 * out, and takes them back. A barcode scanner types into either box (the
 * code, then Enter) as well as a person does.
 *
 *   Give      - the box first finds the borrower (name, admission number,
 *               employee code, or the ID card's barcode, which carries the
 *               same number; or pick them from a class), then takes book
 *               numbers or a title into a list, each one checked as it goes
 *               in. "Give" sends the list in one go.
 *   Take back - "Books given out" has one row for each book, with its own
 *               Take back button (owner, 2026-12-31). It opens a pop-up with
 *               who has the book, how late it is and the fine, where the book
 *               is marked good, damaged or lost. A book number scanned into
 *               the list's search opens the same pop-up.
 *
 * Students and staff are two separate sides (owner, 2026-12-31): each has
 * its own tab, people and list of books out. Somebody of the other side
 * typed into the box is answered with a button that opens them there.
 *
 * Renew and "Wrong entry" sit on the same rows. After every action the box
 * just used takes the focus again, so the next scan lands in it. All the
 * rules live in LibraryCirculationService and LibraryMembershipService; this
 * screen only asks them and says the answer.
 */
class Counter extends Component
{
    use InteractsWithToasts, WithPagination;

    public const PEOPLE_STUDENTS = 'students';

    public const PEOPLE_STAFF = 'staff';

    /** Rows of "Books given out" on one page, and the name of its page number. */
    private const OUT_PER_PAGE = 15;

    private const OUT_PAGE = 'out';

    /** The side being worked on: students or staff. */
    #[Url(as: 'for')]
    public string $people = self::PEOPLE_STUDENTS;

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

    /** Picking a staff member from a department, a designation or a role. */
    public ?int $department = null;

    public ?int $designation = null;

    public ?int $role = null;

    /** Copies in the lending list. @var list<int> */
    public array $basket = [];

    /** The return date, Y-m-d. */
    public string $dueOn = '';

    /** Why more than the limit is lent, when it is. */
    public string $overrideReason = '';

    /** A plain sentence under the box: ['kind' => error|warning|info, 'text' => ..., 'copy' => ?int, 'who' => ?string]. @var array<string, mixed>|null */
    public ?array $notice = null;

    /** The search over the books given out. */
    public string $find = '';

    /** A plain sentence over that list: ['kind' => ..., 'text' => ..., 'who' => ?string]. @var array<string, mixed>|null */
    public ?array $outNotice = null;

    /** The copy in the Take back pop-up. */
    public ?int $returning = null;

    /** How it came back: good, damaged or lost. */
    public string $condition = LibraryIssue::CONDITION_OK;

    /** The day the book came back, Y-m-d: today unless it is changed. */
    public string $returnedOn = '';

    /** Anything to remember about the book coming back. Optional. */
    public string $returnNote = '';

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

    public function mount(): void
    {
        abort_unless(Gate::allows('library.counter'), 403);

        if ($this->who !== '' && $this->person() === null) {
            $this->who = '';
        }

        if ($this->people !== self::PEOPLE_STAFF) {
            $this->people = self::PEOPLE_STUDENTS;
        }

        // A link from Members names the person: open their side.
        if ($this->who !== '') {
            $this->people = $this->sideOf($this->who);
        }

        if ($this->people === self::PEOPLE_STAFF && ! $this->hasStaffSide()) {
            $this->people = self::PEOPLE_STUDENTS;
            $this->who = '';
        }

        $this->dueOn = $this->defaultDue();
    }

    /** Students or Staff - the other side starts clean. */
    public function switchPeople(string $people): void
    {
        $this->openSide($people === self::PEOPLE_STAFF && $this->hasStaffSide() ? self::PEOPLE_STAFF : self::PEOPLE_STUDENTS);
        $this->term = '';
        $this->searched = '';
        $this->notice = null;
        $this->focusBox();
    }

    /** The big box was sent - Enter, or the scanner's Enter. */
    public function go(): void
    {
        $term = trim($this->term);
        $this->term = '';
        $this->searched = '';
        $this->notice = null;

        if ($this->library() !== null && $term !== '') {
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

        $this->openSide($this->sideOf($who));
        $this->who = $who;
        $this->term = '';
        $this->basket = [];
        $this->overrideReason = '';
        $this->dueOn = $this->defaultDue();
        $this->searched = '';
        $this->notice = null;
        $this->outNotice = null;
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

    /** Class and section back to nothing chosen; the list goes with them. */
    public function clearClass(): void
    {
        $this->class = null;
        $this->section = null;
        $this->focusBox();
    }

    /** The staff filters back to nothing chosen. */
    public function clearStaffFilters(): void
    {
        $this->reset(['department', 'designation', 'role']);
        $this->focusBox();
    }

    /** A non-member at a library that does not make members by itself: "make a member now?" - yes. */
    #[Can('library.members:add')]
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

        // The books just given are on top of the list below.
        $this->find = '';
        $this->outNotice = null;
        $this->resetPage(self::OUT_PAGE);
        $this->clearBorrower();
    }

    /* ------------------------------------------------------- take back */

    public function updatedFind(): void
    {
        $this->outNotice = null;
        $this->resetPage(self::OUT_PAGE);
    }

    /**
     * Enter (or a scan) in the list's search: a book number opens its Take
     * back pop-up, and so does a name that leaves one book in the list.
     */
    public function findOut(): void
    {
        $term = trim($this->find);
        $this->outNotice = null;
        $this->resetPage(self::OUT_PAGE);
        $library = $this->library();

        if ($library === null || $term === '') {
            return;
        }

        $circulation = app(LibraryCirculationService::class);
        $copy = app(LibraryBookService::class)->findCopy($term);

        if ($copy === null) {
            $matches = $circulation->openIssues($library, $this->memberType(), $term)->limit(2)->get();

            // Several stay in the list to choose from; none, and the list says so.
            if ($matches->count() === 1) {
                $this->showReturn($matches->first()->library_copy_id);
            }

            return;
        }

        $this->find = '';

        if ($copy->library_id !== $library->id) {
            $theirs = $copy->library;
            $this->outNotice = ['kind' => 'error', 'text' => app(LibraryScope::class)->libraries()->contains('id', $copy->library_id)
                ? __('Book :no belongs to :library. Switch to it at the top of the page to take it back.', ['no' => $copy->accession_no, 'library' => $theirs?->name])
                : __('Book :no belongs to :library. Send it to that library.', ['no' => $copy->accession_no, 'library' => $theirs?->name ?? __('another library')])];
        } elseif ($copy->status !== LibraryCopy::STATUS_ISSUED) {
            $this->outNotice = ['kind' => 'info', 'text' => __('Book :no was not given out. It is marked “:status”.', ['no' => $copy->accession_no, 'status' => mb_strtolower(LibraryCopy::statusLabel($copy->status))])];
        } else {
            // With a student or with staff: the pop-up names who has it.
            $this->showReturn($copy->id);
        }

        $this->focusBox('out-box');
    }

    /** Open the Take back pop-up for a book that is out. */
    public function showReturn(int $copyId): void
    {
        $this->term = '';
        $this->searched = '';
        $this->notice = null;
        $this->outNotice = null;
        $this->resetCondition();
        $this->returnNote = '';
        $this->returnedOn = today()->toDateString();
        $this->resetValidation(['returnNote', 'returnedOn']);
        $this->returning = $this->ownCopy($copyId)?->id;
    }

    public function closeReturn(): void
    {
        $this->returning = null;
        $this->returnNote = '';
        $this->returnedOn = '';
        $this->resetValidation(['returnNote', 'returnedOn']);
        $this->resetCondition();
        $this->focusBox('out-box');
    }

    private function resetCondition(): void
    {
        $this->condition = LibraryIssue::CONDITION_OK;
        $this->fineAmount = '';
        $this->resetValidation('fineAmount');
    }

    /** Good, damaged or lost - chosen in the pop-up, saved only by its button. */
    public function chooseCondition(string $condition): void
    {
        $this->resetCondition();

        if (! in_array($condition, [LibraryIssue::CONDITION_DAMAGED, LibraryIssue::CONDITION_LOST], true)) {
            return;
        }

        $this->condition = $condition;

        // The book's price, ready to change - where this library charges.
        $copy = $this->ownCopy($this->returning);
        $open = $copy ? app(LibraryCirculationService::class)->openIssueFor($copy) : null;

        if ($open && $this->library()?->fine_enabled) {
            $open->setRelation('copy', $copy);
            $this->fineAmount = app(LibraryFineService::class)->bookPrice($open) ?? '0';
        }
    }

    /** The day typed in the pop-up, or null when it is not a date. */
    private function returnDay(): ?Carbon
    {
        return Carbon::canBeCreatedFromFormat($this->returnedOn, 'Y-m-d')
            ? Carbon::createFromFormat('Y-m-d', $this->returnedOn)->startOfDay()
            : null;
    }

    /** Take back the copy in the pop-up, as it was marked there. */
    #[Can('library.counter:edit')]
    public function takeBack(LibraryCirculationService $circulation): void
    {
        $condition = $this->condition;
        $copy = $this->ownCopy($this->returning);

        if ($copy === null) {
            $this->closeReturn();

            return;
        }

        $this->resetValidation('returnedOn');
        $day = $this->returnDay();

        if ($day === null) {
            $this->addError('returnedOn', __('Enter the date as dd/mm/yyyy.'));

            return;
        }

        $open = $circulation->openIssueFor($copy);
        $holder = $open?->member;
        $name = $holder?->name() ?? '';

        try {
            $issue = $circulation->return($copy, $condition, $condition === LibraryIssue::CONDITION_OK ? null : $this->fineAmount, $this->returnNote, $day);
        } catch (DomainRefusal $refusal) {
            // A mistyped amount: the pop-up stays open on it.
            if ($refusal->field === 'fine_amount') {
                $this->addError('fineAmount', $refusal->getMessage());

                return;
            }

            if ($refusal->field === 'returned_on') {
                $this->addError('returnedOn', $refusal->getMessage());

                return;
            }

            if ($refusal->field === 'return_note') {
                $this->addError('returnNote', $refusal->getMessage());

                return;
            }

            $this->closeReturn();
            $this->outNotice = ['kind' => 'error', 'text' => $refusal->getMessage()];

            return;
        }

        $title = $copy->book?->title ?? $copy->accession_no;
        $late = app(LibraryFineService::class)->lateDays($issue);

        $message = match ($condition) {
            LibraryIssue::CONDITION_DAMAGED => __('Book returned: “:title” (:no) from :name. Marked damaged.', ['title' => $title, 'no' => $copy->accession_no, 'name' => $name]),
            LibraryIssue::CONDITION_LOST => __('“:title” (:no) marked lost. :name had it.', ['title' => $title, 'no' => $copy->accession_no, 'name' => $name]),
            default => __('Book returned: “:title” (:no) from :name.', ['title' => $title, 'no' => $copy->accession_no, 'name' => $name]),
        };

        $notes = [];

        if ($late > 0) {
            $notes[] = trans_choice('{1}It was 1 day late.|[2,*]It was :count days late.', $late, ['count' => $late]);
        }

        /** @var Collection<int, LibraryFine> $fines */
        $fines = $issue->getRelation('fines');

        foreach ($fines as $fine) {
            $notes[] = self::fineSentence($fine);
        }

        $message = trim($message.' '.implode(' ', $notes));
        $this->closeReturn();
        $this->toast($message);

        // A fine stays on the page, with the way to it: to take the cash, or to remove it.
        if ($fines->isNotEmpty() && $holder) {
            $this->outNotice = [
                'kind' => 'warning',
                'text' => $message,
                'who' => $holder->isStudent() ? 'student:'.$holder->student_id : 'staff:'.$holder->staff_id,
            ];
        }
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

    /* ------------------------------------------------------------ fines */

    public function askWaive(int $fineId): void
    {
        if ($this->denies('library.counter:fine') || $this->ownFine($fineId) === null) {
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
    #[Can('library.counter:fine')]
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
        $this->outNotice = null;
    }

    public function askCollect(int $fineId): void
    {
        if ($this->denies('library.counter:fine') || $this->ownFine($fineId) === null) {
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
    #[Can('library.counter:fine')]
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
        $this->outNotice = null;
        $this->focusBox();
    }

    /* ----------------------------------------------- renew, wrong entry */

    #[Can('library.counter:renew')]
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
        $this->outNotice = null;
        $this->focusBox('out-box');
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

        $this->closeCancel();
        $this->outNotice = null;
        $this->toast($message);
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
        $staffList = collect();
        $staffFilters = ['department' => [], 'designation' => [], 'role' => []];
        $bookResults = collect();
        $suggestions = [];
        $booksOut = null;
        $outOther = 0;
        $returnIssue = null;
        $canMakeMember = false;
        $owed = collect();

        if ($library !== null) {
            $person = $this->person();

            if ($person !== null) {
                $borrower = $membership->borrowerFor($library, $person);
                $member = $this->memberOf($library, $borrower);
                // "Make a member now?" - only where it would be allowed: a
                // student of this library's classes (or of none), staff where
                // staff borrow.
                $canMakeMember = ! $borrower->isMember && Gate::allows('library.members:add') && ($person instanceof Staff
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
            } else {
                $suggestions = $this->peopleSuggestions($library, $membership);

                if ($this->searched !== '') {
                    $results = $membership->findBorrower($library, $this->searched, $this->memberType());
                } elseif ($this->people === self::PEOPLE_STAFF) {
                    $staffFilters = $this->staffFilterOptions($library, $membership);
                    // Nobody is listed until a filter is chosen, as with a class.
                    $roster = $this->department || $this->designation || $this->role
                        ? $membership->staffMembers($library)
                            ->where('status', 'ACTIVE')
                            ->when($this->department, fn ($q) => $q->where('department_id', $this->department))
                            ->when($this->designation, fn ($q) => $q->where('designation_id', $this->designation))
                            ->when($this->role, fn ($q) => $q->where('role_id', $this->role))
                            ->with('photo')
                            ->limit(200)
                            ->get()
                        : collect();
                    $standings = $membership->standings($library, $roster);
                    $staffList = $roster->map(fn (Staff $s) => [
                        'staff' => $s,
                        'standing' => $standings[$s->id]['standing'],
                        'books' => $standings[$s->id]['books'],
                    ]);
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
            }

            $booksOut = $this->booksOut($library, $circulation);

            // Nothing on this side: say when the other one has a match.
            if ($booksOut->isEmpty() && trim($this->find) !== '') {
                $outOther = $circulation->openIssues($library, $this->people === self::PEOPLE_STAFF ? LibraryMember::TYPE_STUDENT : LibraryMember::TYPE_STAFF, $this->find)->count();
            }

            if ($this->returning && $copy = $this->ownCopy($this->returning)) {
                $returnIssue = $circulation->openIssueFor($copy);
                $returnIssue?->load(['copy.book', 'member.student.currentEnrollment.schoolClass', 'member.student.currentEnrollment.section', 'member.student.photo', 'member.staff.photo']);
            }

            if ($returnIssue === null) {
                $this->returning = null;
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
            'staffList' => $staffList,
            'staffFilters' => $staffFilters,
            'staffSide' => $this->hasStaffSide(),
            'bookResults' => $bookResults,
            'suggestions' => $suggestions,
            'returnIssue' => $returnIssue,
            'booksOut' => $booksOut,
            'outOther' => $outOther,
            'classes' => $library ? $this->classOptions($library) : [],
            'sections' => $this->sectionOptions(),
            'cancellingIssue' => $this->cancelling ? $this->ownIssue($this->cancelling)?->load(['copy.book', 'member.student', 'member.staff']) : null,
            'returnLate' => $returnIssue ? app(LibraryFineService::class)->lateDays($returnIssue, $this->returnDay() ?? today()) : 0,
            'finePreview' => $returnIssue ? $this->finePreview($library, $returnIssue) : null,
            'fineEnabled' => (bool) $library?->fine_enabled,
            'owed' => $owed,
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
        if ($library === null || ! $library->fine_enabled) {
            return null;
        }

        $preview = app(LibraryFineService::class)->preview($library, $issue, $this->returnDay());

        if ($preview['late'] === null) {
            return null;
        }

        return __(':amount (:days) — :where', [
            'amount' => Money::rupees((float) $preview['late']),
            'days' => trans_choice('{1}1 day|[2,*]:count days', $preview['days'], ['count' => $preview['days']]),
            'where' => $preview['in_fees'] ? __('added to the fees when the book comes back') : __('not in the fees, take it in cash'),
        ]);
    }

    /** The books this side has now, the last one given on top. */
    private function booksOut(Library $library, LibraryCirculationService $circulation): LengthAwarePaginator
    {
        $page = fn (): LengthAwarePaginator => $circulation->openIssues($library, $this->memberType(), $this->find)
            ->with(['copy.book', 'member.student.currentEnrollment.schoolClass', 'member.student.currentEnrollment.section', 'member.staff'])
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(self::OUT_PER_PAGE, pageName: self::OUT_PAGE);
        $rows = $page();

        // The last book of the last page was taken back.
        if ($rows->isEmpty() && $rows->currentPage() > 1) {
            $this->resetPage(self::OUT_PAGE);
            $rows = $page();
        }

        return $rows;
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
        $found = app(LibraryMembershipService::class)->findBorrower($library, $term, $this->memberType());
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

        if ($this->offerOtherSide($library, $term)) {
            return;
        }

        $this->notice = ['kind' => 'error', 'text' => $this->people === self::PEOPLE_STAFF
            ? __('Nobody found for “:term”. Try part of the name, or the employee code.', ['term' => $term])
            : __('Nobody found for “:term”. Try part of the name, or the admission number.', ['term' => $term])];
    }

    /**
     * Somebody of the other side was typed or scanned here: say so, with a
     * button that opens them on their own side.
     */
    private function offerOtherSide(Library $library, string $term, bool $exactOnly = false): bool
    {
        $toStaff = $this->people === self::PEOPLE_STUDENTS;
        $found = app(LibraryMembershipService::class)
            ->findBorrower($library, $term, $toStaff ? LibraryMember::TYPE_STAFF : LibraryMember::TYPE_STUDENT);
        $exact = $found->filter(fn (LibraryBorrower $b) => strcasecmp((string) $b->memberId(), $term) === 0);
        $found = $exactOnly || $exact->count() === 1 ? $exact : $found;

        if ($found->isEmpty()) {
            return false;
        }

        if ($found->count() === 1) {
            $one = $found->first();
            $this->notice = [
                'kind' => 'info',
                'text' => $toStaff
                    ? __(':name is a staff member. Open them on the Staff side?', ['name' => $one->name()])
                    : __(':name is a student. Open them on the Students side?', ['name' => $one->name()]),
                'who' => $one->type().':'.$one->person->id,
            ];

            return true;
        }

        $this->notice = ['kind' => 'info', 'text' => $toStaff
            ? __('No student found for “:term”, but some staff match. Press Staff at the top to give them a book.', ['term' => $term])
            : __('No staff found for “:term”, but some students match. Press Students at the top to give them a book.', ['term' => $term])];

        return true;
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
            $exact = app(LibraryMembershipService::class)->findBorrower($library, $term, $this->memberType())
                ->filter(fn (LibraryBorrower $b) => strcasecmp((string) $b->memberId(), $term) === 0);

            if ($exact->count() === 1) {
                $this->pick($exact->first()->type().':'.$exact->first()->person->id);

                return;
            }

            if ($this->offerOtherSide($library, $term, exactOnly: true)) {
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

    /** The kind of member this side is about. */
    private function memberType(): string
    {
        return $this->people === self::PEOPLE_STAFF ? LibraryMember::TYPE_STAFF : LibraryMember::TYPE_STUDENT;
    }

    /** The side of a "student:12" / "staff:4". */
    private function sideOf(string $who): string
    {
        return str_starts_with($who, 'staff:') ? self::PEOPLE_STAFF : self::PEOPLE_STUDENTS;
    }

    /** Staff have a side where they borrow, or where one of them did before it was turned off. */
    private function hasStaffSide(): bool
    {
        $library = $this->library();

        return $library !== null && ($library->staff_allowed || $library->members()->whereNotNull('staff_id')->exists());
    }

    /** Move to a side; what was open on the other one is put away. */
    private function openSide(string $people): void
    {
        if ($this->people === $people) {
            return;
        }

        $this->people = $people;
        $this->who = '';
        $this->basket = [];
        $this->overrideReason = '';
        $this->class = null;
        $this->section = null;
        $this->reset(['department', 'designation', 'role']);
        $this->find = '';
        $this->outNotice = null;
        $this->returning = null;
        $this->resetPage(self::OUT_PAGE);
        $this->dueOn = $this->defaultDue();
        $this->resetValidation();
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
     * The same drop-down while the borrower is being typed: this side's
     * students or staff whose name or number matches.
     *
     * @return list<array{type: string, id: string, title: string, detail: string, available: bool}>
     */
    private function peopleSuggestions(Library $library, LibraryMembershipService $membership): array
    {
        $term = trim($this->term);

        if (mb_strlen($term) < 2) {
            return [];
        }

        return $membership->findBorrower($library, $term, $this->memberType())
            ->map(fn (LibraryBorrower $b) => [
                'type' => 'person',
                'id' => $b->type().':'.$b->person->id,
                'title' => $b->name(),
                'detail' => collect([
                    $b->memberId(),
                    $b->detail(),
                    $b->isBlocked() ? __('Stopped from taking books') : ($b->isMember ? null : __('Not a member')),
                ])->filter()->implode(' · '),
                'available' => $b->isMember && ! $b->isBlocked(),
            ])
            ->values()
            ->all();
    }

    /** A copy of the library being worked in. */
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

    /** The box just used takes the focus again, so the next scan lands in it. */
    private function focusBox(string $box = 'counter-box'): void
    {
        $this->dispatch('counter-focus', box: $box);
    }

    /**
     * The departments, designations and roles this library's staff members
     * have, in the school's order - so no choice opens an empty list by itself.
     *
     * @return array{department: array<int, string>, designation: array<int, string>, role: array<int, string>}
     */
    private function staffFilterOptions(Library $library, LibraryMembershipService $membership): array
    {
        $held = $membership->staffMembers($library)->where('status', 'ACTIVE')->reorder()->get(['id', 'department_id', 'designation_id', 'role_id']);
        $catalogue = app(LookupCatalogue::class);
        $options = fn (string $type, string $column) => collect($catalogue->idsOf($type))
            ->intersect($held->pluck($column))
            ->mapWithKeys(fn (int $id) => [$id => (string) $catalogue->label($id)])
            ->all();

        return [
            'department' => $options('department', 'department_id'),
            'designation' => $options('designation', 'designation_id'),
            'role' => Role::query()->whereKey($held->pluck('role_id')->filter()->unique())->ordered()->pluck('name', 'id')->all(),
        ];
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
