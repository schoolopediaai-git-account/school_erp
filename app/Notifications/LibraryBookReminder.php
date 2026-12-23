<?php

namespace App\Notifications;

use App\Models\Library\LibraryIssue;
use App\Notifications\Concerns\PushesToPhones;
use App\Support\Push\Audience;
use Illuminate\Notifications\Notification;

/**
 * "Please return the library book" (LIBRARY_PLAN.md §8, L-14) - sent from
 * the Late books page to a student's parents, or to a member of staff who
 * has the book themselves.
 *
 * A database notification, so it rings the bell on the web and is listed by
 * GET /api/v1/notifications - which is how the parent app sees it. Sent
 * through LibraryOverdueService::remind(), which sends it at most once per
 * person per book per day (the `on` date below).
 */
class LibraryBookReminder extends Notification
{
    use PushesToPhones;

    public function __construct(
        private readonly LibraryIssue $issue,
        private readonly string $on,
    ) {}

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $issue = $this->issue;
        $member = $issue->member;
        $book = $issue->copy?->book?->title ?? __('a library book');
        $days = $issue->daysLate();

        return [
            'kind' => 'library.reminder',
            'icon' => 'library',
            'accent' => 'error',
            'title' => $member?->isStudent()
                ? __('Please return :name’s library book', ['name' => $member->name()])
                : __('Please return the library book'),
            'body' => __('“:book” (book number :no) from :library had to come back by :due. It is :days. Please bring it back to the library.', [
                'book' => $book,
                'no' => $issue->copy?->accession_no ?? '—',
                'library' => $issue->library?->name ?? __('the library'),
                'due' => $issue->due_on->format('d/m/Y'),
                'days' => trans_choice('{1}1 day late|[2,*]:count days late', $days, ['count' => $days]),
            ]),
            'url' => route('notifications.index', [], false),
            'library_issue_id' => $issue->id,
            'library_id' => $issue->library_id,
            'student_id' => $member?->student_id,
            'book' => $book,
            'accession_no' => $issue->copy?->accession_no,
            'due_on' => $issue->due_on->toDateString(),
            'days_late' => $days,
            'on' => $this->on,
        ];
    }

    /** A student's late book goes to the parents; a staff member's own, to them as staff. */
    public function audience(object $notifiable): string
    {
        return $this->issue->member?->isStudent() ? Audience::PARENT : Audience::STAFF;
    }

    /**
     * The phone push (FcmChannel): plain words for a lock screen - a first
     * name at most, never marks, money or anything else about the child.
     *
     * @return array{title: string, body: string, route: string, type: string, id: string}
     */
    public function toFcm(object $notifiable): array
    {
        $member = $this->issue->member;
        $name = $member?->isStudent() ? $member->student?->first_name : null;

        return [
            'title' => __('Please return the library book'),
            'body' => $name
                ? __(':name’s library book is late. Please bring it back to the library.', ['name' => $name])
                : __('Your library book is late. Please bring it back to the library.'),
            'route' => '/more/library',
            'type' => 'library.reminder',
            'id' => (string) $this->issue->id,
        ];
    }
}
