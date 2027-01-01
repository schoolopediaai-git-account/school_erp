<?php

use App\Models\ChildLeaveRequest;
use App\Models\LeaveRequest;
use App\Models\Role;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\LeaveService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The leave questions: a person's own balance and applications, the staff
| applications waiting for approval, the parents' notes waiting for the
| class teacher, and a parent's own child's notes.
|
| Wednesday 9 September 2026 (the chatbot fixture). Casual leave is 6 days a
| year. The fixture's teacher has taken 1 and is waiting on 1 more; Meena
| Iyer has taken 2 and is waiting on 1. Parents have asked leave for Rahul
| Verma (VI A, the teacher's section) and Bela Singh (VI B).
*/

if (! function_exists('leaveTopicAsk')) {
    function leaveTopicAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}

beforeEach(function () {
    chatbotSchool($this);

    $this->meena = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Meena', 'last_name' => 'Iyer', 'middle_name' => null, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
    ]);

    $leave = app(LeaveService::class);
    $casual = $leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 6, 'is_paid' => true, 'half_day_allowed' => true]);
    $leave->allotYear();

    $request = fn (Staff $staff, string $from, string $to, float $days, string $status) => LeaveRequest::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $staff->id, 'leave_type_id' => $casual->id,
        'from_date' => $from, 'to_date' => $to, 'days' => $days, 'status' => $status,
    ]);

    $request($this->teacher->staff, '2026-09-01', '2026-09-01', 1, LeaveRequest::APPROVED);
    $request($this->teacher->staff, '2026-09-14', '2026-09-14', 1, LeaveRequest::PENDING);
    $request($this->meena, '2026-08-10', '2026-08-11', 2, LeaveRequest::APPROVED);
    $request($this->meena, '2026-09-15', '2026-09-15', 1, LeaveRequest::PENDING);

    $note = fn (Student $student, $section, string $status) => ChildLeaveRequest::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
        'school_class_id' => $this->six->id, 'section_id' => $section->id,
        'from_date' => '2026-09-10', 'to_date' => '2026-09-11', 'days' => 2, 'reason' => 'Fever.', 'status' => $status,
    ]);
    $note($this->rahulV, $this->a, ChildLeaveRequest::PENDING);
    $note($this->bela, $this->b, ChildLeaveRequest::PENDING);

    $this->parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $this->rahulV->fresh()->family->father->update(['user_id' => $this->parent->id]);
    app(TeachingScope::class)->forget();
});

// ------------------------------------------------------------ my own

it('gives a teacher her own leave balance and nobody else\'s', function () {
    $reply = leaveTopicAsk($this->teacher, 'my leave balance');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:leave_balance')
        ->and($reply->text)->toContain('Your leave this session')
        ->and($reply->text)->toContain('Casual leave: 5 of 6 left, 1 taken, 1 waiting')
        ->and($reply->text)->not->toContain('4 of 6');

    // Naming somebody else needs leave.manage: a teacher still gets her own.
    $named = leaveTopicAsk($this->teacher, 'leave balance of Meena');
    expect($named->text)->toContain('Your leave')->and($named->text)->not->toContain('Meena', '4 of 6');

    expect(leaveTopicAsk($this->teacher, 'how many leaves do I have left')->matchedKey)->toBe('intent:leave_balance');
});

it('lets someone who manages leave name a member of staff', function () {
    $reply = leaveTopicAsk($this->admin, 'leave balance of Meena');

    expect($reply->text)->toContain('Meena Iyer\'s leave this session')
        ->and($reply->text)->toContain('Casual leave: 4 of 6 left, 2 taken, 1 waiting')
        ->and(collect($reply->links)->pluck('label')->all())->toContain('Open Staff leave');

    // The admin has no staff record of her own.
    expect(leaveTopicAsk($this->admin, 'my leave balance')->text)->toContain('not linked to a staff record');
});

it('lists a teacher\'s own applications', function () {
    $reply = leaveTopicAsk($this->teacher, 'status of my leave');

    expect($reply->matchedKey)->toBe('intent:leave_my_requests')
        ->and($reply->text)->toContain('2 leave applications this session, 1 waiting')
        ->and($reply->text)->toContain('Casual leave, 14/09/2026 (1 day) - Waiting')
        ->and($reply->text)->not->toContain('15/09/2026');
});

// ------------------------------------------------------------ deciding

it('lists the staff applications waiting for approval, to those who approve', function () {
    $reply = leaveTopicAsk($this->admin, 'pending leave requests');

    expect($reply->matchedKey)->toBe('intent:leave_pending')
        ->and($reply->text)->toContain('2 staff leave applications are waiting')
        ->and($reply->text)->toContain('Meena Iyer: Casual leave, 15/09/2026 (1 day)')
        ->and($reply->text)->toContain($this->teacher->staff->fullName().': Casual leave, 14/09/2026');

    $denied = leaveTopicAsk($this->teacher, 'leave requests to approve');
    expect($denied->outcome)->toBe(ChatReply::DENIED)->and($denied->text)->not->toContain('Meena');
});

it('gives the class teacher only her own section\'s leave requests', function () {
    $reply = leaveTopicAsk($this->teacher, 'student leave pending');

    expect($reply->matchedKey)->toBe('intent:leave_child_notes')
        ->and($reply->text)->toContain('1 leave request from parents is waiting')
        ->and($reply->text)->toContain('Rahul Verma (VI / A)')
        ->and($reply->text)->not->toContain('Bela');

    // The older name still finds it.
    expect(leaveTopicAsk($this->teacher, 'leave notes pending')->matchedKey)->toBe('intent:leave_child_notes');
    expect(leaveTopicAsk($this->admin, 'pending leave requests from parents')->text)->toContain('Rahul Verma', 'Bela Singh');
});

// ------------------------------------------------------------ parents

it('tells a parent what became of their own child\'s note only', function () {
    $reply = leaveTopicAsk($this->parent, 'status of my child leave request');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:leave_child_status')
        ->and($reply->text)->toContain('Rahul, 10/09')
        ->and($reply->text)->toContain('Waiting')
        ->and($reply->text)->not->toContain('Bela');

    // A parent never reaches the staff queue.
    expect(leaveTopicAsk($this->parent, 'pending leave requests')->text)->not->toContain('Meena');
});

// ------------------------------------------------------------ not taken

it('leaves "how do I apply for leave" to the help articles', function () {
    $reply = leaveTopicAsk($this->teacher, 'how do I apply for leave');

    // At most a "Did you mean" - never a balance read out as the answer.
    expect($reply->outcome)->not->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->not->toContain('of 6 left');
});

it('runs as an AI tool, as the asking person', function () {
    $run = app(AnswerTools::class)->run($this->teacher, false, 'leave_balance', []);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('5 of 6 left');

    expect(app(AnswerTools::class)->run($this->teacher, false, 'leave_pending', [])['ok'])->toBeFalse();
});
