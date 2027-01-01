<?php

namespace App\Services\Library;

use App\Exceptions\DomainRefusal;
use App\Models\Library\Library;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryIssueEvent;
use App\Models\Library\LibraryMember;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\LibraryScope;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lending and taking back (LIBRARY_PLAN.md §7): issue, return, renew, and
 * cancelling a wrong entry. Every step writes a library_issue_events row.
 *
 * **What stops an issue and what only warns.** check() answers with two
 * lists. A *block* cannot be lent past: the copy is out, lost, damaged,
 * withdrawn or the other library's, the member is blocked, or - when the
 * library says so - the member has a late book. A *warning* is shown and
 * may be lent past: a late book (by default), and the member's limit, which
 * needs a reason written down (override_reason).
 *
 * **Two counters, one book.** issue() locks the copies' rows and the
 * member's row, reads them again under the lock and only then writes; the
 * unique key on library_issues.open_copy_id refuses a second open issue of
 * the same copy underneath that. Whoever comes second is told the book has
 * just gone out.
 */
class LibraryCirculationService
{
    /** A librarian may cancel their entry within this many hours; after it, Library setup only. */
    public const CANCEL_HOURS = 24;

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * What stands in the way of lending this copy to this member.
     * $alsoIssuing counts other copies going out in the same issue, for the
     * limit.
     *
     * @return array{blocks: list<string>, warnings: list<string>, over_limit: bool}
     */
    public function check(LibraryMember $member, LibraryCopy $copy, int $alsoIssuing = 0): array
    {
        $blocks = [];
        $warnings = [];
        $library = $member->library;
        $name = $member->name();

        if ($copy->trashed()) {
            $blocks[] = __('Book :no has been removed from the library.', ['no' => $copy->accession_no]);
        } elseif ($copy->library_id !== $member->library_id) {
            $blocks[] = __('Book :no belongs to :library.', ['no' => $copy->accession_no, 'library' => $copy->library?->name ?? __('another library')]);
        } elseif ($copy->status === LibraryCopy::STATUS_ISSUED) {
            $open = $this->openIssueFor($copy);
            $holder = $open?->member;
            $blocks[] = $holder
                ? __('Book :no is with :name (:detail) since :date.', [
                    'no' => $copy->accession_no,
                    'name' => $holder->name(),
                    'detail' => $this->detailOf($holder),
                    'date' => $open->issued_at->format('d/m/Y'),
                ])
                : __('Book :no is already given out.', ['no' => $copy->accession_no]);
        } elseif ($copy->status !== LibraryCopy::STATUS_AVAILABLE) {
            $blocks[] = __('Book :no is marked :status.', ['no' => $copy->accession_no, 'status' => mb_strtolower(LibraryCopy::statusLabel($copy->status))]);
        }

        if ($member->isBlocked()) {
            $blocks[] = __(':name is stopped from taking books: :reason', ['name' => $name, 'reason' => $member->block_reason ?? '—']);
        }

        $late = $member->openIssues()->overdue()->with('copy.book')->get();

        if ($late->isNotEmpty()) {
            $first = $late->first();
            $message = trans_choice(
                '{1}:name has a late book: “:title” (return by :date).|[2,*]:name has :count late books. The oldest is “:title” (return by :date).',
                $late->count(),
                [
                    'name' => $name,
                    'count' => $late->count(),
                    'title' => $first->copy?->book?->title ?? '—',
                    'date' => $first->due_on->format('d/m/Y'),
                ],
            );

            if ($library->block_when_overdue) {
                $blocks[] = $message.' '.__('No more books can be given until it comes back.');
            } else {
                $warnings[] = $message;
            }
        }

        $limit = $member->isStudent() ? $library->max_books_student : $library->max_books_staff;
        $holding = $member->openIssues()->count();
        $overLimit = $holding + 1 + $alsoIssuing > $limit;

        if ($overLimit) {
            $warnings[] = trans_choice(
                '{0}:name can take only :limit books at a time.|{1}:name already has 1 book. The limit is :limit.|[2,*]:name already has :count books. The limit is :limit.',
                $holding,
                ['name' => $name, 'count' => $holding, 'limit' => $limit],
            );
        }

        return ['blocks' => $blocks, 'warnings' => $warnings, 'over_limit' => $overLimit];
    }

    /**
     * Lend copies to a member in one go. Refused as a whole if any copy is
     * blocked; past the member's limit only with a reason.
     *
     * @param  array<int, LibraryCopy>  $copies
     * @return Collection<int, LibraryIssue>
     */
    public function issue(LibraryMember $member, array $copies, ?Carbon $dueOn = null, ?string $overrideReason = null): Collection
    {
        $ids = collect($copies)->map(fn (LibraryCopy $c) => $c->id)->unique()->values()->all();

        if ($ids === []) {
            throw DomainRefusal::forField('copies', __('Scan or type at least one book number.'));
        }

        $sessionId = $this->context->sessionId();

        if ($sessionId === null) {
            throw new DomainRefusal(__('No school year (academic session) is set up yet. Add one on Academic sessions first.'));
        }

        $library = $member->library;
        $dueOn = ($dueOn ?? today()->addDays($library->loan_days))->copy()->startOfDay();

        if ($dueOn->lessThan(today())) {
            throw DomainRefusal::forField('due_on', __('The return date cannot be in the past.'));
        }

        $overrideReason = trim((string) $overrideReason) !== '' ? mb_substr(trim((string) $overrideReason), 0, 255) : null;

        try {
            return DB::transaction(function () use ($member, $ids, $dueOn, $overrideReason, $sessionId) {
                // The member first, then the copies in id order: every issue
                // takes its locks in the same order, so two never deadlock.
                $member = LibraryMember::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
                $locked = LibraryCopy::query()->withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                $overLimit = false;
                $blocks = [];

                foreach ($ids as $i => $id) {
                    $copy = $locked->get($id);

                    if ($copy === null) {
                        throw DomainRefusal::forField('copies', __('One of these books is not in the library any more.'));
                    }

                    $verdict = $this->check($member, $copy, count($ids) - 1);
                    array_push($blocks, ...$verdict['blocks']);
                    $overLimit = $overLimit || $verdict['over_limit'];
                }

                if ($blocks !== []) {
                    throw DomainRefusal::forField('copies', implode(' ', array_values(array_unique($blocks))));
                }

                if ($overLimit && $overrideReason === null) {
                    $limit = $member->isStudent() ? $member->library->max_books_student : $member->library->max_books_staff;

                    throw DomainRefusal::forField('override_reason', __(':name can take only :limit books at a time. Write why you are giving more.', ['name' => $member->name(), 'limit' => $limit]));
                }

                $now = now();
                $issues = collect();

                foreach ($ids as $id) {
                    $copy = $locked->get($id);

                    $issue = LibraryIssue::create([
                        'library_id' => $member->library_id,
                        'academic_session_id' => $sessionId,
                        'library_copy_id' => $copy->id,
                        'library_member_id' => $member->id,
                        'issued_at' => $now,
                        'due_on' => $dueOn->toDateString(),
                        'issued_by' => auth()->id(),
                        'override_reason' => $overLimit ? $overrideReason : null,
                    ]);

                    $copy->update(['status' => LibraryCopy::STATUS_ISSUED]);
                    $this->log($issue, LibraryIssueEvent::ACTION_ISSUED, $overLimit ? $overrideReason : null);

                    $issues->push($issue->setRelation('copy', $copy)->setRelation('member', $member));
                }

                return $issues;
            });
        } catch (UniqueConstraintViolationException) {
            throw DomainRefusal::forField('copies', __('One of these books was just given out on another computer. Scan it again to see who has it.'));
        }
    }

    /**
     * Take a copy back: found by the copy alone, nobody to look up. Lost or
     * damaged marks the copy so; ok puts it back on the shelf.
     *
     * Where the library charges fines, the fine is charged in the same
     * transaction (LibraryFineService::chargeOnReturn) and comes back on the
     * issue as the `fines` relation. $fineAmount is what the librarian typed
     * for a lost or damaged copy; null charges the book's price. $note is
     * whatever they want to remember about it, and may be empty. $returnedOn
     * is the day it came back when that was before today; the late days and
     * the fine are counted up to it.
     */
    public function return(LibraryCopy $copy, string $condition = LibraryIssue::CONDITION_OK, ?string $fineAmount = null, ?string $note = null, ?Carbon $returnedOn = null): LibraryIssue
    {
        if (! in_array($condition, LibraryIssue::CONDITIONS, true)) {
            throw DomainRefusal::forField('condition', __('Say whether the book came back fine, damaged or lost.'));
        }

        $fines = app(LibraryFineService::class);
        // Refused before anything is written, so a mistyped amount changes nothing.
        $fineAmount = $condition === LibraryIssue::CONDITION_OK ? null : $fines->typedAmount($fineAmount);

        $note = trim((string) $note);

        if (mb_strlen($note) > 255) {
            throw DomainRefusal::forField('return_note', __('Keep the note within 255 letters.'));
        }

        return DB::transaction(function () use ($copy, $condition, $fines, $fineAmount, $note, $returnedOn) {
            $locked = LibraryCopy::query()->withTrashed()->whereKey($copy->id)->lockForUpdate()->firstOrFail();
            $issue = LibraryIssue::query()->open()->where('library_copy_id', $locked->id)->lockForUpdate()->first();

            if ($issue === null) {
                throw new DomainRefusal(__('Book :no was not given out. Nobody has it.', ['no' => $locked->accession_no]));
            }

            $day = ($returnedOn ?? today())->copy()->startOfDay();

            if ($day->greaterThan(today())) {
                throw DomainRefusal::forField('returned_on', __('The book cannot come back on a day after today.'));
            }

            if ($day->lessThan($issue->issued_at->copy()->startOfDay())) {
                throw DomainRefusal::forField('returned_on', __('The book was given on :date. Pick that day or a later one.', ['date' => $issue->issued_at->format('d/m/Y')]));
            }

            // An earlier day keeps the time of now, but is never before the book was given.
            $at = $day->setTimeFrom(now());

            $issue->update([
                'returned_at' => $at->lessThan($issue->issued_at) ? $issue->issued_at : $at,
                'returned_by' => auth()->id(),
                'return_condition' => $condition,
                'return_note' => $note !== '' ? $note : null,
            ]);

            $locked->update(['status' => match ($condition) {
                LibraryIssue::CONDITION_DAMAGED => LibraryCopy::STATUS_DAMAGED,
                LibraryIssue::CONDITION_LOST => LibraryCopy::STATUS_LOST,
                default => LibraryCopy::STATUS_AVAILABLE,
            }]);

            $late = $fines->lateDays($issue);

            $this->log($issue, match ($condition) {
                LibraryIssue::CONDITION_DAMAGED => LibraryIssueEvent::ACTION_DAMAGED,
                LibraryIssue::CONDITION_LOST => LibraryIssueEvent::ACTION_LOST,
                default => LibraryIssueEvent::ACTION_RETURNED,
            }, $late > 0 ? trans_choice('{1}1 day late|[2,*]:count days late', $late, ['count' => $late]) : null);

            $issue->setRelation('copy', $locked->load('book'));

            return $issue->setRelation('fines', $fines->chargeOnReturn($issue, $condition, $fineAmount));
        });
    }

    /** Lend the copy again from today, up to the library's renewals. */
    public function renew(LibraryIssue $issue): LibraryIssue
    {
        return DB::transaction(function () use ($issue) {
            $locked = LibraryIssue::query()->whereKey($issue->id)->lockForUpdate()->firstOrFail();
            $library = Library::query()->findOrFail($locked->library_id);
            $member = $locked->member;

            if (! $locked->isOpen()) {
                throw new DomainRefusal(__('This book has already come back.'));
            }

            if ($member->isBlocked()) {
                throw new DomainRefusal(__(':name is stopped from taking books: :reason', ['name' => $member->name(), 'reason' => $member->block_reason ?? '—']));
            }

            if ($locked->renew_count >= $library->max_renewals) {
                throw new DomainRefusal($library->max_renewals === 0
                    ? __(':library does not give more days.', ['library' => $library->name])
                    : trans_choice('{1}More days were already given once — the most :library allows.|[2,*]More days were already given :count times — the most :library allows.', $library->max_renewals, ['count' => $library->max_renewals, 'library' => $library->name]));
            }

            $was = $locked->due_on->copy();
            $due = today()->addDays($library->loan_days);

            $locked->update([
                'due_on' => $due->toDateString(),
                'renew_count' => $locked->renew_count + 1,
            ]);

            $this->log($locked, LibraryIssueEvent::ACTION_RENEWED, __('Due :from, now :to', ['from' => $was->format('d/m/Y'), 'to' => $due->format('d/m/Y')]));

            return $issue->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Undo an entry made by mistake - the wrong student, the wrong book.
     * The copy goes back on the shelf and the entry stays, marked
     * cancelled. Within a day the librarian may do it; after that only
     * somebody with Library setup.
     */
    public function cancel(LibraryIssue $issue, string $reason): LibraryIssue
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw DomainRefusal::forField('reason', __('Write why the entry was wrong.'));
        }

        return DB::transaction(function () use ($issue, $reason) {
            $locked = LibraryIssue::query()->whereKey($issue->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isOpen()) {
                throw new DomainRefusal(__('Only a book that is still given out can be deleted as a wrong entry. This one has already come back or been deleted.'));
            }

            if ($locked->issued_at->lessThan(now()->subHours(self::CANCEL_HOURS)) && ! Abilities::allows(auth()->user(), LibraryScope::ALL)) {
                throw new DomainRefusal(__('This entry is more than a day old. Only the admin can delete it now.'));
            }

            $copy = LibraryCopy::query()->withTrashed()->whereKey($locked->library_copy_id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
                'cancel_reason' => mb_substr($reason, 0, 255),
            ]);

            if ($copy->status === LibraryCopy::STATUS_ISSUED) {
                $copy->update(['status' => LibraryCopy::STATUS_AVAILABLE]);
            }

            $this->log($locked, LibraryIssueEvent::ACTION_CANCELLED, $reason);

            return $issue->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** The copy's issue that is still open, if it is out. */
    public function openIssueFor(LibraryCopy $copy): ?LibraryIssue
    {
        return LibraryIssue::query()->open()->where('library_copy_id', $copy->id)->with('member')->first();
    }

    /*
     | Reads for the counter (L-13).
     */

    /**
     * The books a member has now, the one due first at the top.
     *
     * @return Collection<int, LibraryIssue>
     */
    public function booksInHand(LibraryMember $member): Collection
    {
        if (! $member->exists) {
            return collect();
        }

        return $member->openIssues()->with('copy.book')->orderBy('due_on')->orderBy('id')->get();
    }

    /**
     * Whether this login may cancel the entry now - the rule cancel()
     * applies, asked before the button is drawn.
     */
    public function canCancel(LibraryIssue $issue, ?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $issue->isOpen() || ! $user instanceof User) {
            return false;
        }

        return $issue->issued_at->greaterThanOrEqualTo(now()->subHours(self::CANCEL_HOURS)) || Abilities::allows($user, LibraryScope::ALL);
    }

    /**
     * Books of the library matching a title, author or ISBN, with how many
     * copies are on the shelf - for lending a book that has no sticker yet.
     *
     * @return Collection<int, LibraryBook>
     */
    public function booksToLend(Library $library, string $term, int $limit = 8): Collection
    {
        if (trim($term) === '') {
            return collect();
        }

        return LibraryBook::query()
            ->where('library_id', $library->id)
            ->search($term)
            ->withCount(['copies as available_count' => fn ($q) => $q->where('status', LibraryCopy::STATUS_AVAILABLE)])
            ->orderBy('title')
            ->limit($limit)
            ->get();
    }

    /** A copy of the book on the shelf, leaving out the ones already chosen. */
    public function shelfCopy(LibraryBook $book, array $exceptIds = []): ?LibraryCopy
    {
        return $book->copies()
            ->where('status', LibraryCopy::STATUS_AVAILABLE)
            ->whereNotIn('id', $exceptIds ?: [0])
            ->orderBy('id')
            ->first();
    }

    /**
     * The books out of the library now, with students or with staff ($type):
     * all of them, or those whose number starts with $term, whose title or
     * author matches it, or whose borrower's name or number does.
     *
     * @return Builder<LibraryIssue>
     */
    public function openIssues(Library $library, string $type, string $term = ''): Builder
    {
        $term = trim($term);

        return LibraryIssue::query()
            ->open()
            ->where('library_id', $library->id)
            ->whereHas('member', fn ($m) => $m->where('member_type', $type))
            ->when($term !== '', fn ($query) => $query->where(fn ($q) => $q
                ->whereHas('copy', fn ($c) => $c->where('accession_no', 'like', addcslashes($term, '%_\\').'%'))
                ->orWhereHas('copy.book', fn ($b) => $b->search($term))
                ->orWhereHas('member.student', fn ($s) => $s->search($term))
                ->orWhereHas('member.staff', fn ($s) => $s->search($term))));
    }

    private function log(LibraryIssue $issue, string $action, ?string $note = null): void
    {
        LibraryIssueEvent::create([
            'library_issue_id' => $issue->id,
            'action' => $action,
            'user_id' => auth()->id(),
            'note' => $note !== null ? mb_substr($note, 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /** "VII / B" for a student, the employee code for staff. */
    private function detailOf(LibraryMember $member): string
    {
        if ($member->isStudent()) {
            return $member->student?->currentEnrollment?->classLabel() ?? '—';
        }

        return (string) ($member->staff?->employee_code ?? __('staff'));
    }
}
