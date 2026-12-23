<?php

use App\Models\ClassTeacher;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use Tests\TestCase;

require_once __DIR__.'/../fixture.php';

/*
| Who teaches what, on the chatbot fixture's school:
|
|   VI A  class teacher Asha Rao; Mathematics Asha, English Bikram Das
|   VI B  class teacher Bikram Das; Mathematics Asha, English nobody yet
|   VI    Sanskrit is optional ("Third language")
*/

if (! function_exists('chatbotAcademicsSchool')) {
    function chatbotAcademicsSchool(TestCase $test): void
    {
        chatbotSchool($test);
        $school = $test->school->id;
        $session = $test->session->id;

        $test->teacher->staff->update(['first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Rao']);
        $test->bikram = Staff::factory()->create(['school_id' => $school, 'first_name' => 'Bikram', 'middle_name' => null, 'last_name' => 'Das']);

        $test->maths = Subject::create(['school_id' => $school, 'code' => 'MATH', 'name' => 'Mathematics', 'category' => 'SCHOLASTIC', 'sort_order' => 1]);
        $test->english = Subject::create(['school_id' => $school, 'code' => 'ENG', 'name' => 'English', 'category' => 'SCHOLASTIC', 'sort_order' => 2]);
        $test->sanskrit = Subject::create(['school_id' => $school, 'code' => 'SKT', 'name' => 'Sanskrit', 'category' => 'SCHOLASTIC', 'sort_order' => 3]);

        $test->six->subjects()->attach($test->maths->id, ['school_id' => $school, 'is_active' => true, 'periods_per_week' => 6]);
        $test->six->subjects()->attach($test->english->id, ['school_id' => $school, 'is_active' => true, 'periods_per_week' => 5]);
        $test->six->subjects()->attach($test->sanskrit->id, ['school_id' => $school, 'is_active' => true, 'periods_per_week' => 2, 'is_optional' => true, 'option_group' => 'Third language']);

        ClassTeacher::create(['school_id' => $school, 'academic_session_id' => $session, 'school_class_id' => $test->six->id, 'section_id' => $test->b->id, 'staff_id' => $test->bikram->id]);

        $give = fn ($section, Subject $subject, int $staffId) => SubjectTeacher::create([
            'school_id' => $school, 'academic_session_id' => $session,
            'school_class_id' => $test->six->id, 'section_id' => $section->id, 'subject_id' => $subject->id, 'staff_id' => $staffId,
        ]);
        $give($test->a, $test->maths, $test->teacher->staff->id);
        $give($test->a, $test->english, $test->bikram->id);
        $give($test->b, $test->maths, $test->teacher->staff->id);

        // Rohan Gupta's (VI A) parent.
        $test->parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
        Guardian::create(['school_id' => $school, 'family_id' => $test->rohan->fresh()->family_id, 'name' => 'Rohan’s father', 'user_id' => $test->parent->id]);

        app(TeachingScope::class)->forget();
    }
}

if (! function_exists('chatbotAcademicsAsk')) {
    function chatbotAcademicsAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}

beforeEach(function () {
    chatbotAcademicsSchool($this);
});

it('names a section’s class teacher, and every section’s for a class', function () {
    $one = chatbotAcademicsAsk($this->teacher, 'who is class teacher of 6 b');

    expect($one->matchedKey)->toBe('intent:academics_class_teacher')
        ->and($one->text)->toBe('The class teacher of VI / B is Bikram Das.');

    $class = chatbotAcademicsAsk($this->admin, 'class teacher of class VI');
    expect($class->text)->toContain('VI / A: Asha Rao')
        ->and($class->text)->toContain('VI / B: Bikram Das')
        ->and(collect($class->links)->pluck('label')->all())->toBe(['Open class teachers']);

    // A teacher has no Class teachers page, so no button to it.
    expect($one->links)->toBe([]);
});

it('tells a teacher their own classes and subjects', function () {
    $reply = chatbotAcademicsAsk($this->teacher, 'which subjects do i teach');

    expect($reply->matchedKey)->toBe('intent:academics_my_classes')
        ->and($reply->text)->toContain('You are class teacher of VI / A.')
        ->and($reply->text)->toContain('Mathematics: VI / A, VI / B')
        ->and($reply->text)->not->toContain('English');

    expect(chatbotAcademicsAsk($this->admin, 'my subjects')->text)->toContain('Your login is not linked');
});

it('says who teaches a subject in a section, or in every section', function () {
    $reply = chatbotAcademicsAsk($this->teacher, 'who teaches english in VI A');

    expect($reply->matchedKey)->toBe('intent:academics_subject_teacher')
        ->and($reply->text)->toBe('Bikram Das teaches English in VI / A.');

    expect(chatbotAcademicsAsk($this->admin, 'who teaches maths in class 6')->text)
        ->toContain('Mathematics in VI:')
        ->toContain('VI / A: Asha Rao')
        ->toContain('VI / B: Asha Rao');

    $sheet = chatbotAcademicsAsk($this->admin, 'who teaches which subject in 6 B');
    expect($sheet->text)->toContain('Subject teachers of VI / B:')
        ->and($sheet->text)->toContain('English: nobody yet')
        ->and($sheet->text)->toContain('Sanskrit: nobody yet');

    // Asked again - now a learned way of asking, which carries no text.
    expect(chatbotAcademicsAsk($this->teacher, 'who teaches english in VI A')->text)->toBe('Bikram Das teaches English in VI / A.');
});

it('lists a class’s subjects with the optional one marked', function () {
    $reply = chatbotAcademicsAsk($this->admin, 'subjects of class 6');

    expect($reply->matchedKey)->toBe('intent:academics_class_subjects')
        ->and($reply->text)->toContain('Class VI has 3 subjects:')
        ->and($reply->text)->toContain('Mathematics (6 periods a week)')
        ->and($reply->text)->toContain('Sanskrit (optional – Third language, 2 periods a week)');
});

it('refuses who-teaches-what to a role with none of its pages', function () {
    $user = chatbotStaffUser($this, chatbotRole('fees_only', ['fees.collect']));

    expect(chatbotAcademicsAsk($user, 'who is class teacher of 6 b')->outcome)->toBe(ChatReply::DENIED)
        ->and(chatbotAcademicsAsk($user, 'who teaches english in VI A')->outcome)->toBe(ChatReply::DENIED)
        ->and(chatbotAcademicsAsk($user, 'subjects of class 6')->outcome)->toBe(ChatReply::DENIED);
});

it('gives a parent their own child’s teachers and subjects - never another section’s', function () {
    $teachers = chatbotAcademicsAsk($this->parent, 'who is my child class teacher');

    expect($teachers->matchedKey)->toBe('intent:academics_child_teachers')
        ->and($teachers->text)->toContain('Rohan (VI / A): class teacher Asha Rao.')
        ->and($teachers->text)->toContain('English: Bikram Das')
        ->and($teachers->text)->not->toContain('VI / B');

    // Sanskrit is optional and Rohan did not choose it.
    $subjects = chatbotAcademicsAsk($this->parent, 'which subjects does my son study');
    expect($subjects->matchedKey)->toBe('intent:academics_child_subjects')
        ->and($subjects->text)->toBe('Rohan (VI / A) studies 2 subjects: Mathematics, English.');

    // Naming another section changes nothing: still the parent's own child.
    expect(chatbotAcademicsAsk($this->parent, 'who is class teacher of 6 b')->text)->toContain('Rohan (VI / A)')
        ->not->toContain('VI / B');
});

it('answers through the AI tool, and only for the role', function () {
    $run = app(AnswerTools::class)->run($this->admin, false, 'academics_subject_teacher', ['class_id' => $this->six->id, 'section_id' => $this->a->id, 'subject' => 'maths']);

    expect($run['ok'])->toBeTrue()
        ->and($run['reply']->text)->toBe('Asha Rao teaches Mathematics in VI / A.');

    expect(app(AnswerTools::class)->run($this->parent, true, 'academics_class_teacher', ['class_id' => $this->six->id])['ok'])->toBeFalse();
});

it('leaves “how do I set the class teacher” to the help', function () {
    expect(chatbotAcademicsAsk($this->admin, 'how do I set the class teacher')->matchedKey ?? '')->not->toStartWith('intent:academics_');
});
