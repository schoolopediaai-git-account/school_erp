<?php

use App\Models\LeaveRequest;
use App\Models\Role;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\LeaveService;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The staff questions: the count, who is away on a day, one person's month,
| one person's details, and a person's own attendance - asked as the office,
| refused to a teacher, and never stealing the students' "who is absent".
|
| Wednesday 9 September 2026 (the chatbot fixture). On the staff register
| today: Meena Iyer absent, Suresh Kumar on approved leave, the fixture's
| teacher present.
*/

if (! function_exists('staffTopicAsk')) {
    function staffTopicAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}

beforeEach(function () {
    chatbotSchool($this);

    $this->meena = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Meena', 'last_name' => 'Iyer', 'middle_name' => null,
        'is_teaching' => true, 'department_code' => 'MATHS', 'designation_code' => 'PGT',
        'mobile' => '9811111111', 'joined_on' => '2020-06-01', 'status' => 'ACTIVE',
        'gross_salary' => 55000,
    ]);
    $this->suresh = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Suresh', 'last_name' => 'Kumar', 'middle_name' => null,
        'is_teaching' => false, 'department_code' => 'SCIENCE',
        'mobile' => '9822222222', 'joined_on' => '2021-06-01', 'status' => 'ACTIVE',
    ]);

    $casual = app(LeaveService::class)->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 6, 'is_paid' => true, 'half_day_allowed' => true]);

    LeaveRequest::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->suresh->id, 'leave_type_id' => $casual->id,
        'from_date' => '2026-09-09', 'to_date' => '2026-09-09', 'days' => 1, 'status' => LeaveRequest::APPROVED,
    ]);

    $mark = fn (Staff $staff, string $date, string $status) => StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $staff->id, 'date' => $date, 'status' => $status,
    ]);

    $mark($this->meena, '2026-09-09', 'A');
    $mark($this->suresh, '2026-09-09', 'LV');
    $mark($this->teacher->staff, '2026-09-09', 'P');

    // Meena's September so far: present, absent, present, absent (today).
    foreach (['2026-09-01' => 'P', '2026-09-02' => 'A', '2026-09-03' => 'P'] as $day => $status) {
        $mark($this->meena, $day, $status);
    }

    // The teacher's own September: present twice, late once, today present.
    foreach (['2026-09-01' => 'P', '2026-09-02' => 'L', '2026-09-03' => 'P'] as $day => $status) {
        $mark($this->teacher->staff, $day, $status);
    }

    $this->clerk = chatbotStaffUser($this, Role::where('code', 'clerk')->value('id'));
});

// ------------------------------------------------------------ the day

it('tells the office which staff are absent or on leave today', function () {
    $reply = staffTopicAsk($this->admin, 'which staff are absent today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:staff_attendance_day')
        ->and($reply->text)->toContain('09/09/2026')
        ->and($reply->text)->toContain('Absent: Meena Iyer')
        ->and($reply->text)->toContain('On leave: Suresh Kumar')
        ->and(collect($reply->links)->pluck('label')->all())->toContain('Open Staff attendance');

    expect(staffTopicAsk($this->clerk, 'which teachers are on leave today')->text)->toContain('On leave: Suresh Kumar');
});

it('leaves "who is absent today" to the students\' answer', function () {
    $reply = staffTopicAsk($this->admin, 'who is absent today');

    expect($reply->matchedKey)->toBe('intent:absentees_today')
        ->and($reply->text)->toContain('Rahul Sharma')
        ->and($reply->text)->not->toContain('Meena');
});

it('says the staff register is not marked, with the approved leave', function () {
    $this->travelTo(now()->addDay()->setTime(10, 0));

    $reply = staffTopicAsk($this->admin, 'staff attendance today');

    expect($reply->matchedKey)->toBe('intent:staff_attendance_day')
        ->and($reply->text)->toContain('10/09/2026 is not marked yet');
});

it('refuses a teacher the staff register', function () {
    $reply = staffTopicAsk($this->teacher, 'which staff are absent today');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->matchedKey)->toBe('intent:staff_attendance_day')
        ->and($reply->text)->not->toContain('Meena');
});

// ------------------------------------------------------------ one person

it('gives one staff member\'s month by name', function () {
    $reply = staffTopicAsk($this->admin, 'teacher Meena attendance this month');

    expect($reply->matchedKey)->toBe('intent:staff_attendance_month')
        ->and($reply->text)->toContain('Meena Iyer\'s attendance in September 2026')
        ->and($reply->text)->toContain('present 2, absent 2')
        ->and($reply->text)->toContain('50% of 4 days marked');
});

it('gives a staff member\'s details without the salary', function () {
    $reply = staffTopicAsk($this->admin, 'details of teacher Meena');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:staff_details')
        ->and($reply->text)->toContain('Meena Iyer')
        ->and($reply->text)->toContain('Joined on 01/06/2020')
        ->and($reply->text)->toContain('+91 9811111111')
        ->and($reply->text)->not->toContain('55000', '55,000');

    // "phone" alone would be a student's field; with a staff word it is this.
    expect(staffTopicAsk($this->clerk, 'phone number of Suresh sir')->text)->toContain('+91 9822222222');
});

it('asks which one when two staff share the name', function () {
    $other = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Meena', 'last_name' => 'Rao', 'status' => 'ACTIVE']);

    $reply = staffTopicAsk($this->admin, 'details of teacher Meena');

    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and(collect($reply->suggestions)->pluck('key')->all())->toContain('intent:staff_details?staff='.$other->id);

    $picked = app(ChatbotService::class)->pick($this->admin, (int) $reply->logId, 'intent:staff_details?staff='.$other->id);

    expect($picked->text)->toContain('Meena Rao')->and($picked->text)->not->toContain('Iyer');
});

it('refuses a teacher another staff member\'s details', function () {
    $reply = staffTopicAsk($this->teacher, 'phone number of teacher Meena');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->not->toContain('9811111111');
});

// ------------------------------------------------------------ counts and self

it('counts the staff, teaching and not', function () {
    $reply = staffTopicAsk($this->admin, 'how many staff are there');

    // The fixture's teacher and clerk, Meena and Suresh.
    expect($reply->matchedKey)->toBe('intent:staff_count')
        ->and($reply->text)->toContain('4 staff are on the roll: 3 teaching and 1 non-teaching');
});

it('gives a teacher her own attendance and nobody else\'s', function () {
    $reply = staffTopicAsk($this->teacher, 'my attendance this month');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:staff_my_attendance')
        ->and($reply->text)->toContain('Your attendance in September 2026: present 3, absent 0, late 1')
        ->and($reply->text)->not->toContain('Meena');

    expect(staffTopicAsk($this->admin, 'my attendance this month')->text)->toContain('not linked to a staff record');
});

it('runs as an AI tool under the same permission', function () {
    $run = app(AnswerTools::class)->run($this->admin, false, 'staff_attendance_day', ['date' => 'today']);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('Absent: Meena Iyer');

    expect(app(AnswerTools::class)->run($this->teacher, false, 'staff_details', ['name' => 'Meena'])['ok'])->toBeFalse();
});
