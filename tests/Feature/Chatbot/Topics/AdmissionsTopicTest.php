<?php

use App\Models\AdmissionApplication;
use App\Models\AdmissionEnquiry;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\EnquiryService;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The admissions questions (Data/Topics/Admissions.php): enquiries on a day
| or in a month, follow ups due, applications waiting, admissions this
| session - for the front desk, never a teacher, and never stealing
| "Rahul admission date" from the built-in student answer.
|
| Wednesday 9 September 2026 (the chatbot fixture).
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->desk = User::factory()->create(['role_id' => Role::where('code', 'receptionist')->value('id')]);

    $this->enquiry = function (string $child, string $on, array $more = []): AdmissionEnquiry {
        $enquiry = app(EnquiryService::class)->save(null, [
            'child_name' => $child, 'guardian_name' => 'Parent of '.$child, 'mobile' => '9810012345',
            'school_class_id' => $this->six->id, 'children_count' => 1, 'enquired_on' => $on,
            'source_code' => 'NEWSPAPER', 'academic_session_id' => $this->session->id,
        ], $this->admin->id);

        if ($more !== []) {
            $enquiry->forceFill($more)->saveQuietly();
        }

        return $enquiry;
    };

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('counts today\'s enquiries by status, names the children and never the mobiles', function () {
    ($this->enquiry)('Aarav Mehta', '2026-09-09');
    ($this->enquiry)('Diya Kapoor', '2026-09-09', ['status' => AdmissionEnquiry::FOLLOW_UP]);
    ($this->enquiry)('Old Child', '2026-08-20');

    $reply = ($this->ask)($this->desk, 'how many enquiries today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:admission_enquiries')
        ->and($reply->text)->toContain('2 admission enquiries came today')
        ->and($reply->text)->toContain('New 1')->toContain('Follow up 1')
        ->and($reply->text)->toContain('Aarav Mehta')->toContain('Diya Kapoor')
        ->and($reply->text)->not->toContain('Old Child')
        ->and($reply->text)->not->toContain('9810012345')
        ->and(collect($reply->links)->pluck('label')->all())->toContain('Open enquiries');
});

it('counts a month of enquiries, and says when there are none', function () {
    ($this->enquiry)('Aarav Mehta', '2026-09-02');
    ($this->enquiry)('Old Child', '2026-08-20');

    expect(($this->ask)($this->desk, 'enquiries this month')->text)->toContain('1 admission enquiry came in September 2026')
        ->and(($this->ask)($this->desk, 'admission enquiries last month')->text)->toContain('in August 2026')
        ->and(($this->ask)($this->desk, 'how many enquiries today')->text)->toBe('No admission enquiry came today.');
});

it('lists the follow ups due today and counts the late ones', function () {
    ($this->enquiry)('Aarav Mehta', '2026-09-01', ['next_follow_up_on' => '2026-09-09']);
    ($this->enquiry)('Late Child', '2026-09-01', ['next_follow_up_on' => '2026-09-05']);
    ($this->enquiry)('Closed Child', '2026-09-01', ['next_follow_up_on' => '2026-09-09', 'status' => AdmissionEnquiry::REJECTED]);

    $reply = ($this->ask)($this->desk, 'enquiry follow ups due today');

    expect($reply->matchedKey)->toBe('intent:admission_followups_due')
        ->and($reply->text)->toContain('Follow ups due on 09/09/2026: 1 (Aarav Mehta)')
        ->and($reply->text)->toContain('Late from earlier days: 1')
        ->and($reply->text)->not->toContain('Closed Child');
});

it('lists the applications waiting to be checked, oldest first', function () {
    $make = fn (string $first, string $status, string $at, int $serial) => AdmissionApplication::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'serial' => $serial, 'application_no' => 'APP-'.$serial, 'source' => AdmissionApplication::ONLINE,
        'status' => $status, 'first_name' => $first, 'last_name' => 'Das', 'data' => [], 'submitted_at' => $at,
        'school_class_id' => $this->six->id,
    ]);
    $make('Ira', AdmissionApplication::SUBMITTED, '2026-09-08 10:00', 2);
    $make('Kabir', AdmissionApplication::NEEDS_REVIEW, '2026-09-01 10:00', 1);
    $make('Done', AdmissionApplication::APPROVED, '2026-08-01 10:00', 3);
    $make('Halfway', AdmissionApplication::DRAFT, '2026-09-08 10:00', 4);

    $reply = ($this->ask)($this->desk, 'pending online applications');

    expect($reply->matchedKey)->toBe('intent:admission_applications_pending')
        ->and($reply->text)->toContain('2 admission applications are waiting to be checked (1 marked Needs review)')
        ->and($reply->text)->toContain('Oldest first: Kabir Das (APP-1), Ira Das (APP-2)')
        ->and($reply->text)->toContain('1 more still being filled in (draft)')
        ->and($reply->text)->not->toContain('Done Das');
});

it('counts this session\'s admissions - a teacher only in her own classes', function () {
    $admin = ($this->ask)($this->admin, 'how many admissions this session');
    $teacher = ($this->ask)($this->teacher, 'how many admissions this session');

    expect($admin->matchedKey)->toBe('intent:admission_admitted_count')
        ->and($admin->text)->toContain('5 students were admitted this session')
        ->and($teacher->text)->toContain('3 students were admitted this session')
        ->and($teacher->text)->not->toContain('Bela')->not->toContain('Chirag');
});

it('refuses enquiries to a teacher, whose role has no Enquiries', function () {
    ($this->enquiry)('Aarav Mehta', '2026-09-09');

    $reply = ($this->ask)($this->teacher, 'how many enquiries today');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->not->toContain('Aarav');
});

it('leaves "Rahul Sharma admission date" to the built-in student answer', function () {
    $reply = ($this->ask)($this->teacher, 'Rahul Sharma admission date');

    // Only the routing is this file's: the built-in answer's own text is
    // ChatbotDataTest's.
    expect($reply->matchedKey)->toBe('intent:student_info');
});

it('leaves "how do I add an enquiry" to the help', function () {
    config(['chatbot.help_docs' => [...config('chatbot.help_docs'), 'enquiries']]);

    $reply = ($this->ask)($this->desk, 'how do I add an enquiry');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and((string) $reply->matchedKey)->toStartWith('help:enquiries');
});

it('answers as an AI tool, and refuses the tool to a teacher', function () {
    ($this->enquiry)('Aarav Mehta', '2026-09-03');

    $run = app(AnswerTools::class)->run($this->desk, false, 'admission_enquiries', ['month' => 'this_month']);
    $denied = app(AnswerTools::class)->run($this->teacher, false, 'admission_enquiries', ['month' => 'this_month']);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('1 admission enquiry came in September 2026')
        ->and($denied['ok'])->toBeFalse();
});
