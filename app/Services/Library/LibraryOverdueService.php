<?php

namespace App\Services\Library;

use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Library\Library;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryMember;
use App\Models\User;
use App\Notifications\LibraryBookReminder;
use App\Notifications\LibraryOverdue;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Late books (LIBRARY_PLAN.md §8): the list on Library -> Late books, the
 * reminder to the parents, "due back today" on the dashboard, and the
 * librarian's morning summary.
 *
 * Two bands, the same on every screen: **past due** - one day or more past
 * the return date, shown yellow - and **alert** - the library's
 * `due_alert_days` (30 by default) or more, shown red, and the one the
 * librarian is told about each morning.
 *
 * Nothing here checks LibraryScope: the page and any API in front of it must
 * (LibraryScope::authorize / onLibraries), as for every library service.
 */
class LibraryOverdueService
{
    /** The band of the late list: every late book, or only the alert ones. */
    public const BAND_PAST = 'past';

    public const BAND_ALERT = 'alert';

    public const BANDS = [self::BAND_PAST, self::BAND_ALERT];

    /**
     * A book due back within this many days (today included) is "due soon" -
     * the app's amber "Due in 2 days" before it turns late.
     */
    public const DUE_SOON_DAYS = 3;

    public function __construct(private readonly SchoolContext $context) {}

    /**
     * Open issues of this library at least $minDays past their return date.
     *
     * @return Builder<LibraryIssue>
     */
    public function overdue(Library $library, int $minDays = 1, ?Carbon $on = null): Builder
    {
        $on = ($on ?? today())->copy()->startOfDay();

        return LibraryIssue::query()
            ->where('library_issues.library_id', $library->id)
            ->open()
            ->where('library_issues.due_on', '<=', $on->copy()->subDays(max(1, $minDays))->toDateString());
    }

    /** The first day-count of the red band for this library. */
    public function alertDays(Library $library): int
    {
        return max(1, (int) $library->due_alert_days);
    }

    /** "past" or "alert" for one issue; null when it is not late. */
    public function band(LibraryIssue $issue, Library $library, ?Carbon $on = null): ?string
    {
        $days = $issue->daysLate($on);

        return match (true) {
            $days <= 0 => null,
            $days >= $this->alertDays($library) => self::BAND_ALERT,
            default => self::BAND_PAST,
        };
    }

    /**
     * The Late books list: the band, class, section and a search over the
     * borrower and the book, oldest due date first. Picking a class leaves
     * the students of that class only - staff have no class.
     *
     * @param  array{band?: string, class?: int|string|null, section?: int|string|null, search?: string|null}  $filters
     * @return Builder<LibraryIssue>
     */
    public function lateList(Library $library, array $filters = [], ?Carbon $on = null): Builder
    {
        $band = in_array($filters['band'] ?? null, self::BANDS, true) ? $filters['band'] : self::BAND_PAST;
        $classId = (int) ($filters['class'] ?? 0);
        $sectionId = (int) ($filters['section'] ?? 0);
        $search = trim((string) ($filters['search'] ?? ''));
        $sessionId = $this->context->sessionId() ?? 0;

        return $this->overdue($library, $band === self::BAND_ALERT ? $this->alertDays($library) : 1, $on)
            ->when($classId > 0, fn (Builder $q) => $q->whereHas('member', fn (Builder $m) => $m
                ->where('member_type', LibraryMember::TYPE_STUDENT)
                ->whereIn('student_id', Enrollment::query()
                    ->select('student_id')
                    ->where('academic_session_id', $sessionId)
                    ->where('school_class_id', $classId)
                    ->when($sectionId > 0, fn ($e) => $e->where('section_id', $sectionId)))))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $any) => $any
                ->whereHas('member.student', fn (Builder $s) => $s->search($search))
                ->orWhereHas('member.staff', fn (Builder $s) => $s->search($search))
                ->orWhereHas('copy', fn (Builder $c) => $c->where('accession_no', 'like', '%'.$search.'%')
                    ->orWhereHas('book', fn (Builder $b) => $b->where('title', 'like', '%'.$search.'%')))))
            ->with([
                'copy.book',
                'member.student.currentEnrollment.schoolClass',
                'member.student.currentEnrollment.section',
                'member.student.father',
                'member.student.mother',
                'member.staff',
            ])
            ->orderBy('library_issues.due_on')
            ->orderBy('library_issues.id');
    }

    /**
     * Open issues of this library due back today, soonest issued first.
     *
     * @return Builder<LibraryIssue>
     */
    public function dueToday(Library $library, ?Carbon $on = null): Builder
    {
        return LibraryIssue::query()
            ->where('library_issues.library_id', $library->id)
            ->open()
            ->whereDate('library_issues.due_on', ($on ?? today())->toDateString())
            ->with(['copy.book', 'member.student.currentEnrollment.schoolClass', 'member.student.currentEnrollment.section', 'member.staff'])
            ->orderBy('library_issues.issued_at')
            ->orderBy('library_issues.id');
    }

    /** The number to ring about a student's book: father, mother, then the emergency contact. */
    public function contactPhone(LibraryIssue $issue): ?string
    {
        $member = $issue->member;

        if ($member === null) {
            return null;
        }

        if (! $member->isStudent()) {
            return $member->staff?->mobile ?: null;
        }

        $student = $member->student;

        return $student?->father?->mobile ?: ($student?->mother?->mobile ?: ($student?->emergency_mobile ?: null));
    }

    /** "VI / A" for a student, "Staff" for staff. */
    public function classOf(LibraryIssue $issue): ?string
    {
        $member = $issue->member;

        if ($member === null) {
            return null;
        }

        if (! $member->isStudent()) {
            return __('Staff');
        }

        $enrollment = $member->student?->currentEnrollment;

        return $enrollment ? $enrollment->classLabel() : null;
    }

    /**
     * Remind about these late books: each student's parents who sign in (the
     * family's guardians with a login - the parent app reads the same bell),
     * or the member of staff themselves. At most once per person per book per
     * day, however often the button is pressed or by however many people at
     * once - the library row is locked while the day's reminders are read.
     *
     * Books of another library, returned ones and ones not yet late are left
     * out. Returns, per book: sent (somebody was told), already (everybody
     * was told today) and unreachable (nobody to tell - no parent login).
     *
     * @param  iterable<LibraryIssue>  $issues
     * @return array{sent: int, already: int, unreachable: int}
     */
    public function remind(Library $library, iterable $issues, ?Carbon $on = null): array
    {
        $on = ($on ?? today())->copy()->startOfDay();
        $day = $on->toDateString();
        $result = ['sent' => 0, 'already' => 0, 'unreachable' => 0];

        $issues = new EloquentCollection(collect($issues)
            ->filter(fn (LibraryIssue $i) => $i->library_id === $library->id && $i->isOpen() && $i->daysLate($on) > 0)
            ->values()
            ->all());

        if ($issues->isEmpty()) {
            return $result;
        }

        $issues->loadMissing(['library', 'copy.book', 'member.student', 'member.staff']);
        $recipients = $this->recipients($issues);

        DB::transaction(function () use ($library, $issues, $recipients, $day, &$result) {
            Library::query()->whereKey($library->id)->lockForUpdate()->first();

            $userIds = collect($recipients)->flatten()->unique()->values()->all();
            $told = $this->alreadySent(LibraryBookReminder::class, $userIds, $day, 'library_issue_id');
            $users = User::query()->whereKey($userIds)->get()->keyBy('id');

            foreach ($issues as $issue) {
                $ids = $recipients[$issue->id] ?? [];

                if ($ids === []) {
                    $result['unreachable']++;

                    continue;
                }

                $fresh = array_values(array_filter($ids, fn (int $id) => ! isset($told[$id.':'.$issue->id])));

                if ($fresh === []) {
                    $result['already']++;

                    continue;
                }

                Notification::send(
                    $users->only($fresh)->values(),
                    new LibraryBookReminder($issue, $day),
                );
                $result['sent']++;
            }
        });

        return $result;
    }

    /**
     * The morning check (L-15): for every active library with books at or
     * past its alert days, one summary to each of its librarians - "12 books
     * are more than 30 days late" - linking to the late list. Nothing when no
     * book is that late, and nothing twice on the same day: run again, it
     * finds the morning's summaries and stops. Returns how many it sent.
     */
    public function notifyLibrarians(?Carbon $on = null): int
    {
        $on = ($on ?? today())->copy()->startOfDay();
        $day = $on->toDateString();
        $sent = 0;

        foreach (Library::query()->where('is_active', true)->ordered()->get() as $library) {
            $late = $this->overdue($library, $this->alertDays($library), $on)->count();

            if ($late === 0) {
                continue;
            }

            $pastDue = $this->overdue($library, 1, $on)->count();

            $sent += DB::transaction(function () use ($library, $late, $pastDue, $day) {
                Library::query()->whereKey($library->id)->lockForUpdate()->first();

                $userIds = $this->librarianUserIds($library);
                $told = $this->alreadySent(LibraryOverdue::class, $userIds, $day, 'library_id');
                $fresh = array_values(array_filter($userIds, fn (int $id) => ! isset($told[$id.':'.$library->id])));

                if ($fresh === []) {
                    return 0;
                }

                $users = User::query()->whereKey($fresh)->get();
                Notification::send($users, new LibraryOverdue($library, $late, $pastDue, $day));

                return $users->count();
            });
        }

        return $sent;
    }

    /**
     * The logins of a library's librarians (library_staff), active staff with
     * a login that is not blocked.
     *
     * @return list<int>
     */
    public function librarianUserIds(Library $library): array
    {
        return User::query()
            ->whereNull('blocked_at')
            ->whereIn('id', $library->librarians()->where('staff.status', 'ACTIVE')->whereNotNull('staff.user_id')->select('staff.user_id'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Who each late book's reminder goes to: user ids, keyed by issue id.
     *
     * @param  Collection<int, LibraryIssue>  $issues
     * @return array<int, list<int>>
     */
    private function recipients(Collection $issues): array
    {
        $families = $issues->map(fn (LibraryIssue $i) => $i->member?->student?->family_id)->filter()->unique()->values();

        $parents = $families->isEmpty()
            ? collect()
            : Guardian::query()
                ->whereIn('family_id', $families)
                ->whereNotNull('user_id')
                ->whereIn('user_id', User::query()->whereNull('blocked_at')->select('id'))
                ->get(['family_id', 'user_id'])
                ->groupBy('family_id')
                ->map(fn (Collection $rows) => $rows->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all());

        $staffUsers = User::query()
            ->whereNull('blocked_at')
            ->whereKey($issues->map(fn (LibraryIssue $i) => $i->member?->isStudent() ? null : $i->member?->staff?->user_id)->filter()->values()->all())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $issues->mapWithKeys(function (LibraryIssue $issue) use ($parents, $staffUsers) {
            $member = $issue->member;

            if ($member?->isStudent()) {
                return [$issue->id => $parents->get($member->student?->family_id, [])];
            }

            $userId = (int) ($member?->staff?->user_id ?? 0);

            return [$issue->id => in_array($userId, $staffUsers, true) ? [$userId] : []];
        })->all();
    }

    /**
     * What of this notification these people were already sent on this day,
     * as "userId:subjectId" keys - read from the notifications themselves, so
     * there is no second record to keep in step.
     *
     * @param  class-string  $type
     * @param  list<int>  $userIds
     * @return array<string, true>
     */
    private function alreadySent(string $type, array $userIds, string $day, string $subjectKey): array
    {
        if ($userIds === []) {
            return [];
        }

        // The day's notifications of this kind, a few per person at most; the
        // date and subject are read off the data in PHP rather than with JSON
        // SQL, which MariaDB and MySQL spell differently.
        return DatabaseNotification::query()
            ->where('type', $type)
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereIn('notifiable_id', $userIds)
            ->where('created_at', '>=', Carbon::parse($day)->subDay())
            ->get(['notifiable_id', 'data'])
            ->filter(fn (DatabaseNotification $n) => ($n->data['on'] ?? null) === $day)
            ->mapWithKeys(fn (DatabaseNotification $n) => [$n->notifiable_id.':'.($n->data[$subjectKey] ?? 0) => true])
            ->all();
    }
}
