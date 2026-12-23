<?php

use App\Models\BellSchedule;
use App\Models\BellSlot;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\Timetable;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use Tests\TestCase;

require_once __DIR__.'/../fixture.php';

/*
| The routine in the chat, on Wednesday 9 September 2026 at 10:00 - period 3:
|
|   bell   P1 8:00-8:45, P2 8:45-9:30, break, P3 9:50-10:35, P4 10:35-11:20
|   VI A   P1 Mathematics (Asha), P3 English (Bikram), P4 Mathematics (Asha)
|   VI B   P3 Mathematics (Asha); Monday P1 English (Bikram)
|
| Asha is the fixture's teacher (class teacher of VI A); Chitra teaches
| nothing this week, so she is the one free teacher now.
*/

if (! function_exists('chatbotRoutineSchool')) {
    function chatbotRoutineSchool(TestCase $test): void
    {
        chatbotSchool($test);
        $school = $test->school->id;

        $test->teacher->staff->update(['first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Rao', 'is_teaching' => true, 'status' => 'ACTIVE']);
        $test->bikram = Staff::factory()->create(['school_id' => $school, 'first_name' => 'Bikram', 'middle_name' => null, 'last_name' => 'Das', 'is_teaching' => true, 'status' => 'ACTIVE']);
        $test->chitra = Staff::factory()->create(['school_id' => $school, 'first_name' => 'Chitra', 'middle_name' => null, 'last_name' => 'Sen', 'is_teaching' => true, 'status' => 'ACTIVE']);

        $test->maths = Subject::create(['school_id' => $school, 'code' => 'MATH', 'name' => 'Mathematics', 'category' => 'SCHOLASTIC']);
        $test->english = Subject::create(['school_id' => $school, 'code' => 'ENG', 'name' => 'English', 'category' => 'SCHOLASTIC']);

        foreach ([$test->maths, $test->english] as $subject) {
            $test->six->subjects()->attach($subject->id, ['school_id' => $school, 'is_active' => true, 'periods_per_week' => 6]);
        }

        $asha = $test->teacher->staff->id;
        $give = fn ($section, Subject $subject, int $staffId) => SubjectTeacher::create([
            'school_id' => $school, 'academic_session_id' => $test->session->id,
            'school_class_id' => $test->six->id, 'section_id' => $section->id, 'subject_id' => $subject->id, 'staff_id' => $staffId,
        ]);
        $give($test->a, $test->maths, $asha);
        $give($test->a, $test->english, $test->bikram->id);
        $give($test->b, $test->maths, $asha);

        $bell = BellSchedule::create(['school_id' => $school, 'name' => 'Main', 'is_default' => true, 'days' => [1 => 4, 2 => 4, 3 => 4, 4 => 4, 5 => 4, 6 => 4]]);
        $times = [[1, '08:00', '08:45'], [2, '08:45', '09:30'], [null, '09:30', '09:50'], [3, '09:50', '10:35'], [4, '10:35', '11:20']];

        foreach ($times as $i => [$period, $from, $to]) {
            BellSlot::create([
                'school_id' => $school, 'bell_schedule_id' => $bell->id, 'sequence' => $i + 1,
                'kind' => $period ? BellSlot::PERIOD : BellSlot::BREAK, 'period_no' => $period, 'starts_at' => $from, 'ends_at' => $to,
            ]);
        }

        $test->routine = Timetable::create([
            'school_id' => $school, 'academic_session_id' => $test->session->id, 'name' => 'Term 1',
            'status' => Timetable::PUBLISHED, 'effective_from' => '2026-06-01', 'published_at' => now(),
        ]);
        $at = [1 => ['08:00', '08:45'], 2 => ['08:45', '09:30'], 3 => ['09:50', '10:35'], 4 => ['10:35', '11:20']];
        $put = fn ($section, Subject $subject, int $staffId, int $weekday, int $period) => TimetableEntry::create([
            'school_id' => $school, 'timetable_id' => $test->routine->id, 'school_class_id' => $test->six->id, 'section_id' => $section->id,
            'subject_id' => $subject->id, 'staff_id' => $staffId, 'weekday' => $weekday, 'period_no' => $period,
            'starts_at' => $at[$period][0], 'ends_at' => $at[$period][1],
        ]);
        $put($test->a, $test->maths, $asha, 3, 1);
        $put($test->a, $test->english, $test->bikram->id, 3, 3);
        $put($test->a, $test->maths, $asha, 3, 4);
        $put($test->b, $test->maths, $asha, 3, 3);
        $put($test->b, $test->english, $test->bikram->id, 1, 1);

        // Rohan Gupta's (VI A) parent.
        $test->parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
        Guardian::create(['school_id' => $school, 'family_id' => $test->rohan->fresh()->family_id, 'name' => 'Rohan’s father', 'user_id' => $test->parent->id]);

        app(TeachingScope::class)->forget();
    }
}

if (! function_exists('chatbotRoutineAsk')) {
    function chatbotRoutineAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}

beforeEach(function () {
    chatbotRoutineSchool($this);
});

it('gives a teacher their own periods today, with the section of each', function () {
    $reply = chatbotRoutineAsk($this->teacher, 'my periods today');

    expect($reply->matchedKey)->toBe('intent:timetable_my_day')
        ->and($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('Your periods on today (Wednesday) (3)')
        ->and($reply->text)->toContain('1. 8:00 am – 8:45 am Mathematics, VI / A')
        ->and($reply->text)->toContain('3. 9:50 am – 10:35 am Mathematics, VI / B')
        ->and($reply->text)->not->toContain('English')
        ->and(collect($reply->links)->pluck('url')->first())->toContain('show=teacher');
});

it('answers a teacher’s next period, and a weekday’s', function () {
    expect(chatbotRoutineAsk($this->teacher, 'what is my next period')->text)
        ->toBe('Next: 4. 10:35 am – 11:20 am Mathematics, VI / A')
        ->and(chatbotRoutineAsk($this->teacher, 'my timetable on monday')->text)->toContain('You have no periods on Monday');
});

it('reads a section’s day with its free periods, and what is on now', function () {
    $day = chatbotRoutineAsk($this->admin, 'timetable of VI A today');

    expect($day->matchedKey)->toBe('intent:timetable_section_day')
        ->and($day->text)->toContain('VI / A on today (Wednesday):')
        ->and($day->text)->toContain('2. Free period')
        ->and($day->text)->toContain('3. 9:50 am – 10:35 am English, Bikram Das');

    $now = chatbotRoutineAsk($this->teacher, 'which period is going on now in VI A');

    expect($now->matchedKey)->toBe('intent:timetable_section_day')
        ->and($now->text)->toContain('Now (10:00 am): 3. 9:50 am – 10:35 am English, Bikram Das')
        ->and($now->text)->toContain('Next: 4. 10:35 am – 11:20 am Mathematics, Asha Rao');
});

it('asks which section when only the class is named', function () {
    $reply = chatbotRoutineAsk($this->admin, 'timetable of class VI today');

    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and(collect($reply->suggestions)->pluck('label')->all())->toBe(['VI / A', 'VI / B']);
});

it('lists the teachers free now - for the office, not a teacher', function () {
    $clerk = chatbotStaffUser($this, Role::where('code', 'clerk')->value('id'));
    $reply = chatbotRoutineAsk($clerk, 'which teachers are free now');

    expect($reply->matchedKey)->toBe('intent:timetable_free_teachers')
        ->and($reply->text)->toContain('Chitra Sen')
        ->and($reply->text)->not->toContain('Asha Rao')
        ->and($reply->text)->not->toContain('Bikram Das');

    expect(chatbotRoutineAsk($clerk, 'free teachers in period 2')->text)->toContain('in period 2')
        ->and(chatbotRoutineAsk($clerk, 'free teachers in period 2')->text)->toContain('Asha Rao');

    expect(chatbotRoutineAsk($this->teacher, 'which teachers are free now')->outcome)->toBe(ChatReply::DENIED);
});

it('refuses the routine to a role without Timetable', function () {
    $user = chatbotStaffUser($this, chatbotRole('no_routine', ['students.view']));

    expect(chatbotRoutineAsk($user, 'timetable of VI A today')->outcome)->toBe(ChatReply::DENIED)
        ->and(chatbotRoutineAsk($user, 'my periods today')->outcome)->toBe(ChatReply::DENIED);
});

it('says so when no timetable is published', function () {
    $this->routine->update(['status' => Timetable::DRAFT]);

    expect(chatbotRoutineAsk($this->teacher, 'my periods today')->text)->toBe('No timetable has been published yet.');
});

it('gives a parent their own child’s day only', function () {
    $reply = chatbotRoutineAsk($this->parent, 'my child timetable today');

    expect($reply->matchedKey)->toBe('intent:timetable_child_day')
        ->and($reply->text)->toContain('Rohan (VI / A) on today (Wednesday):')
        ->and($reply->text)->toContain('English, Bikram Das')
        ->and($reply->text)->not->toContain('VI / B');

    // A staff question is never a parent's.
    expect(chatbotRoutineAsk($this->parent, 'timetable of VI B today')->text)->not->toContain('VI / B on');
});

it('answers the same through the AI tool', function () {
    $run = app(AnswerTools::class)->run($this->admin, false, 'timetable_section_day', ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'when' => 'now']);

    expect($run['ok'])->toBeTrue()
        ->and($run['reply']->text)->toContain('Now (10:00 am): 3. 9:50 am – 10:35 am Mathematics, Asha Rao');

    $monday = app(AnswerTools::class)->run($this->admin, false, 'timetable_section_day', ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'weekday' => 'monday']);
    expect($monday['reply']->text)->toContain('Monday, 14/09/2026')
        ->and($monday['reply']->text)->toContain('1. 8:00 am – 8:45 am English, Bikram Das');

    expect(app(AnswerTools::class)->run($this->parent, true, 'timetable_section_day', ['class_id' => $this->six->id])['ok'])->toBeFalse();
});

it('leaves “how do I make the timetable” to the help', function () {
    expect(chatbotRoutineAsk($this->admin, 'how do I make the timetable')->matchedKey ?? '')->not->toStartWith('intent:timetable_');
});
