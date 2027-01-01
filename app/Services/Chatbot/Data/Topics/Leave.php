<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\ChildLeaveRequest;
use App\Models\LeaveRequest;
use App\Services\Chatbot\Access;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\ChildLeaveService;
use App\Services\LeaveService;
use App\Support\Access\StaffSelfScope;
use App\Support\Chatbot\ChatReply;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/**
 * Leave questions: a person's own leave balance and applications, the staff
 * applications waiting for a decision, the parents' leave notes waiting for
 * the class teacher - and, for a parent, what became of their child's notes.
 *
 * "My" questions read through StaffSelfScope only, so nobody's balance but
 * the asker's comes back - except for a person with leave.manage, who sees
 * everybody's on the Leave page and may name one here. The parents' notes
 * are ChildLeaveService::query(), which narrows a class teacher to their own
 * sections and a parent to their own children (ParentScope).
 */
class Leave extends Topic
{
    private const RECENT = 5;

    public function __construct(
        private readonly LeaveService $leave,
        private readonly ChildLeaveService $childLeave,
        private readonly StaffSelfScope $self,
        private readonly Staff $staff,
        private readonly Access $access,
    ) {}

    public function questions(): array
    {
        return [
            // Ahead of the others: "my leave balance" holds "my leave" too.
            'leave_balance' => [
                'label' => 'My leave balance',
                'audience' => 'staff',
                'abilities' => ['leave.apply'],
                'words' => [['leave'], ['balance', 'left', 'remaining', 'remain', 'available', 'how many leaves']],
                'examples' => ['My leave balance', 'How many leaves do I have left', 'How many casual leaves are remaining', 'Leave balance of a teacher'],
                'description' => 'The asking staff member\'s own leave balance this session, kind by kind: given, taken, waiting, left. Someone who manages leave may name another member of staff.',
                'properties' => [
                    'name' => DataTopics::PROPERTIES['name'],
                ],
            ],
            'leave_my_requests' => [
                'label' => 'My leave applications',
                'audience' => 'staff',
                'abilities' => ['leave.apply'],
                'words' => [
                    ['my leave', 'my leaves', 'my application', 'my applications', 'my request', 'my requests', 'i applied', 'my pending leave'],
                    ['leave', 'request', 'application', 'statu', 'approved'],
                ],
                'examples' => ['My leave requests', 'Status of my leave', 'Is my leave approved', 'My leave applications'],
                'description' => 'The asking staff member\'s own leave applications this session, newest first, with what became of each.',
                'properties' => [],
            ],
            // Ahead of leave_pending: "leave notes pending" is the parents' notes.
            'leave_child_notes' => [
                'label' => 'Student leave requests waiting for me',
                'audience' => 'staff',
                'abilities' => ['attendance.child-leave'],
                'words' => [['note', 'parent', 'parents', 'child leave', 'children leave', 'student leave', 'students leave'], ['leave']],
                'examples' => ['Student leave pending', 'Pending leave requests from parents', 'Student leave requests waiting'],
                'description' => 'The parents\' leave requests for their children that are waiting for a decision, in the sections this person decides for.',
                'properties' => [
                    'class_id' => DataTopics::PROPERTIES['class_id'],
                    'section_id' => DataTopics::PROPERTIES['section_id'],
                ],
            ],
            'leave_pending' => [
                'label' => 'Staff leave applications to approve',
                'audience' => 'staff',
                'abilities' => ['leave.approve', 'leave.manage'],
                'words' => [['leave'], ['pending', 'waiting', 'approve', 'approval', 'awaiting', 'decide', 'unapproved']],
                'examples' => ['Pending leave requests', 'Leave applications to approve', 'Whose leave is waiting for approval'],
                'description' => 'The staff leave applications waiting for approval, oldest leave first.',
                'properties' => [],
            ],
            'leave_child_status' => [
                'label' => 'My child\'s leave requests',
                'audience' => 'parent',
                'abilities' => [ChildLeaveService::ASK],
                'words' => [['leave'], ['note', 'request', 'application', 'statu', 'approved', 'pending', 'rejected', 'refused', 'waiting', 'applied', 'sent']],
                'examples' => ['Status of my child\'s leave request', 'Is my son\'s leave approved', 'My child leave request'],
                'description' => 'A parent\'s own children\'s leave requests this session, newest first, with the class teacher\'s decision.',
                'properties' => [
                    'child_name' => DataTopics::PROPERTIES['child_name'],
                ],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'leave_balance' => $this->balance($ask),
            'leave_my_requests' => $this->mine($ask),
            'leave_pending' => $this->pending($ask),
            'leave_child_notes' => $this->childNotes($ask),
            'leave_child_status' => $this->childStatus($ask),
            default => $this->denied($ask),
        };
    }

    // ------------------------------------------------------------ answers

    private function balance(Ask $ask): ChatReply
    {
        $manages = $this->access->allows($ask->user, 'leave.manage');
        $person = $manages ? $this->staff->person($ask, lenient: true) : null;

        if ($person instanceof ChatReply) {
            return $person;
        }

        $own = $person === null;

        if ($own) {
            try {
                $person = $this->self->staffOf($ask->user);
            } catch (AuthorizationException) {
                return $this->answered($ask, 'Your login is not linked to a staff record, so there is no leave balance of yours to show.');
            }
        }

        $rows = $this->leave->balances($person);
        $links = [$this->link($ask->user, 'Open Staff leave', 'staff.leave', ['tab' => 'balances', 'person' => $person->id], 'leave.manage')];

        if ($rows->isEmpty()) {
            return $this->answered($ask, 'The school has not set up any kinds of leave yet.', $links);
        }

        $lines = [($own ? 'Your leave' : $person->fullName().'\'s leave').' this session:'];

        foreach ($rows as $row) {
            $waiting = $row['pending'] > 0 ? ', '.$this->number($row['pending']).' waiting' : '';
            $lines[] = $row['left'] === null
                ? '- '.$row['type']->name.': '.$this->number($row['used']).' taken (no limit)'.$waiting
                : '- '.$row['type']->name.': '.$this->number($row['left']).' of '.$this->number($row['total']).' left, '.$this->number($row['used']).' taken'.$waiting;
        }

        return $this->answered($ask, implode("\n", $lines), $links);
    }

    private function mine(Ask $ask): ChatReply
    {
        try {
            $me = $this->self->staffOf($ask->user);
        } catch (AuthorizationException) {
            return $this->answered($ask, 'Your login is not linked to a staff record, so there are no leave applications of yours to show.');
        }

        $requests = $this->leave->requests('ALL', $me->id);

        if ($requests->isEmpty()) {
            return $this->answered($ask, 'You have not applied for any leave this session.');
        }

        $waiting = $requests->where('status', LeaveRequest::PENDING)->count();
        $lines = [sprintf('You have %d leave application%s this session, %d waiting for a decision. The latest:', $requests->count(), $requests->count() === 1 ? '' : 's', $waiting)];

        foreach ($requests->sortByDesc('from_date')->take(self::RECENT) as $request) {
            $lines[] = '- '.$this->requestLine($request).' - '.$request->statusLabel();
        }

        return $this->answered($ask, implode("\n", $lines));
    }

    private function pending(Ask $ask): ChatReply
    {
        /** @var Collection<int, LeaveRequest> $requests */
        $requests = $this->leave->requests(LeaveRequest::PENDING)->sortBy('from_date')->values();
        $links = [$this->link($ask->user, 'Open Staff leave', 'staff.leave', ['tab' => 'requests', 'show' => LeaveRequest::PENDING], 'leave.manage')];

        if ($requests->isEmpty()) {
            return $this->answered($ask, 'No staff leave applications are waiting for a decision.', $links);
        }

        $lines = [sprintf('%d staff leave application%s waiting for a decision:', $requests->count(), $requests->count() === 1 ? ' is' : 's are')];

        foreach ($requests->take((int) config('chatbot.max_names', 30)) as $request) {
            $lines[] = '- '.($request->staff?->fullName() ?? 'Staff').': '.$this->requestLine($request);
        }

        if ($requests->count() > (int) config('chatbot.max_names', 30)) {
            $lines[] = 'and '.($requests->count() - (int) config('chatbot.max_names', 30)).' more.';
        }

        return $this->answered($ask, implode("\n", $lines), $links);
    }

    private function childNotes(Ask $ask): ChatReply
    {
        $notes = $this->childLeave->query($ask->user, array_filter([
            'status' => ChildLeaveRequest::PENDING,
            'school_class_id' => $ask->classId(),
            'section_id' => $ask->sectionId(),
        ]))->get();
        $links = [$this->link($ask->user, 'Open Student leave', 'attendance.child-leave', ['tab' => ChildLeaveRequest::PENDING], 'attendance.child-leave')];

        if ($notes->isEmpty()) {
            return $this->answered($ask, 'No leave requests from parents are waiting for you.', $links);
        }

        $lines = [sprintf('%d leave request%s from parents %s waiting for a decision:', $notes->count(), $notes->count() === 1 ? '' : 's', $notes->count() === 1 ? 'is' : 'are')];

        foreach ($notes->take((int) config('chatbot.max_names', 30)) as $note) {
            $lines[] = '- '.($note->student?->fullName() ?? 'Student').' ('.$note->classLabel().'): '.$note->dateLabel();
        }

        if ($notes->count() > (int) config('chatbot.max_names', 30)) {
            $lines[] = 'and '.($notes->count() - (int) config('chatbot.max_names', 30)).' more.';
        }

        return $this->answered($ask, implode("\n", $lines), $links);
    }

    private function childStatus(Ask $ask): ChatReply
    {
        $children = $this->children($ask);

        if ($children->isEmpty()) {
            return $this->answered($ask, 'No children are linked to your login.');
        }

        $notes = $this->childLeave->query($ask->user, ['status' => 'ALL'])
            ->whereIn('child_leave_requests.student_id', $children->pluck('id'))
            ->reorder()
            ->orderByDesc('from_date')
            ->orderByDesc('id')
            ->limit(self::RECENT)
            ->get();

        if ($notes->isEmpty()) {
            return $this->answered($ask, 'You have not sent any leave requests this session.');
        }

        $lines = ['Your latest leave requests:'];

        foreach ($notes as $note) {
            $lines[] = '- '.($note->student?->first_name ?? 'Child').', '.$note->dateLabel().': '.ChildLeaveRequest::statusLabel((string) $note->status);
        }

        return $this->answered($ask, implode("\n", $lines));
    }

    // ------------------------------------------------------------ helpers

    /** "Casual leave, 10/09/2026 (1 day)". */
    private function requestLine(LeaveRequest $request): string
    {
        $days = (float) $request->days;

        return ($request->leaveType?->name ?? 'Leave').', '.$request->dateLabel().' ('.$this->number($days).' day'.($days == 1.0 ? '' : 's').')';
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
