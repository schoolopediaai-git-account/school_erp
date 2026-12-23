<?php

use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Services\ResultService;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Tests\TestCase;

require_once __DIR__.'/../fixture.php';

/*
| The exam questions (Data/Topics/Exams.php), on the chatbot school:
|
|   Half Yearly, Class VI, one written paper of 100 in English and Maths
|   (33 to pass):
|     VI A  Rahul Sharma 80 + 90 = 170 (85%, rank 2)
|           Rohan Gupta  95 + 92 = 187 (93.5%, rank 1)
|           Rahul Verma  20 + 50       (not passed: English)
|     VI B  Bela Singh   70 + (Maths not entered)
|   Periodic Test 1, Class VI, papers set, no marks.
|
| "Annual" is a result made from Half Yearly and published.
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);

    $this->english = $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'pass_percent' => 33]);
    $this->maths = $structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'pass_percent' => 33]);

    foreach ([$this->english, $this->maths] as $subject) {
        $structure->assignSubject($this->six, $subject);
        $subject->update(['theory_pass_marks' => 33]);
    }

    $paper = function (string $name) use ($exams) {
        $exam = $exams->saveExam(['name' => $name, 'kind' => 'TERM', 'starts_on' => '2026-09-01', 'ends_on' => '2026-09-01', 'classes' => [$this->six->id]]);
        app(MarkDistributionService::class)->save($exam, [$this->six->id], [['title' => 'Written', 'source' => 'WRITTEN', 'marks' => '100']]);

        foreach ([$this->english, $this->maths] as $subject) {
            $exams->savePaper($exam, $this->six, $subject, ['exam_on' => '2026-09-01']);
        }

        return $exam->fresh();
    };

    $this->halfYearly = $paper('Half Yearly');
    $this->periodic = $paper('Periodic Test 1');

    $enter = function ($section, $subject, array $values) {
        $part = app(MarkDistributionService::class)->components($this->halfYearly, $this->six)->first()->id;
        $rows = collect($values)->mapWithKeys(fn ($v, $id) => [$id => [$part => $v]])->all();
        expect(app(MarkEntryService::class)->saveRows($this->halfYearly, $this->six, $section, $subject, $rows, $this->admin)['errors'])->toBe([]);
    };

    $enter($this->a, $this->english, [$this->rahulS->id => '80', $this->rohan->id => '95', $this->rahulV->id => '20']);
    $enter($this->a, $this->maths, [$this->rahulS->id => '90', $this->rohan->id => '92', $this->rahulV->id => '50']);
    $enter($this->b, $this->english, [$this->bela->id => '70']);

    app(TeachingScope::class)->forget();
});

if (! function_exists('examsAsk')) {
    function examsAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }

    /** Rohan Gupta's parent, with a login on his family. */
    function examsParent(): User
    {
        $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
        Guardian::create(['school_id' => test()->school->id, 'family_id' => test()->rohan->fresh()->family_id, 'name' => 'Rohan’s father', 'user_id' => $parent->id]);
        app(ParentScope::class)->forget();
        app(RoleAbilities::class)->forget();

        return $parent;
    }

    /** Teaches Maths in VI A, class teacher of nothing, on Marks register. */
    function examsSubjectTeacher(TestCase $test): User
    {
        $user = chatbotStaffUser($test, chatbotClassTeacherRole(['students.view', 'exam.marks.register', 'exam.marks.enter']));
        SubjectTeacher::create([
            'school_id' => test()->school->id, 'academic_session_id' => test()->session->id, 'staff_id' => $user->staff->id,
            'school_class_id' => test()->six->id, 'section_id' => test()->a->id, 'subject_id' => test()->maths->id,
        ]);
        app(TeachingScope::class)->forget();

        return $user;
    }

    /** "Annual", made from Half Yearly for Class VI; published unless told not to. */
    function examsResult(bool $publish = true): void
    {
        $results = app(ResultService::class);
        $setup = $results->save([
            'name' => 'Annual', 'report_title' => 'Annual Report Card', 'compartment_limit' => '0',
            'classes' => [test()->six->id], 'exams' => [test()->halfYearly->id => '100'],
        ]);
        $results->generate($setup, test()->admin);

        if ($publish) {
            $results->publish($setup->fresh(), test()->admin);
        }
    }
}

// ------------------------------------------------------------ the rule engine

it('lists this session’s exams', function () {
    $reply = examsAsk($this->admin, 'list of exams this session');

    expect($reply->matchedKey)->toBe('intent:exam_list')
        ->and($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('2 exams', 'Half Yearly', 'Periodic Test 1');
});

it('gives a student’s marks in a named exam, with the total, percentage and rank', function () {
    $reply = examsAsk($this->admin, 'Rahul Sharma marks in half yearly');

    expect($reply->matchedKey)->toBe('intent:exam_student_marks')
        ->and($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('Rahul Sharma (Class VI A) in Half Yearly', 'English: 80 / 100', 'Maths: 90 / 100', 'Total: 170 / 200', '85%', 'rank 2');
});

it('reads the latest exam with marks when none is named, and says who has not passed', function () {
    $reply = examsAsk($this->admin, 'Rahul Verma result in the exam');

    expect($reply->matchedKey)->toBe('intent:exam_student_marks')
        ->and($reply->text)->toContain('Half Yearly', 'English: 20 / 100', 'Not passed in: English')
        ->and($reply->text)->not->toContain('rank');
});

it('names the toppers of a section', function () {
    $reply = examsAsk($this->admin, 'toppers of class VI A in half yearly');

    expect($reply->matchedKey)->toBe('intent:exam_toppers')
        ->and($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('1. Rohan Gupta — 187 / 200 (93.5%)', '2. Rahul Sharma — 170 / 200 (85%)')
        ->and($reply->text)->not->toContain('Rahul Verma', 'Bela');
});

it('lists who has not passed, and who is below a percentage', function () {
    $failed = examsAsk($this->admin, 'who failed in half yearly in class VI A');

    expect($failed->matchedKey)->toBe('intent:exam_failing')
        ->and($failed->text)->toContain('1 of 3 students in Class VI A did not pass Half Yearly', 'Rahul Verma (English)')
        ->and($failed->text)->not->toContain('Rohan');

    $below = examsAsk($this->admin, 'students below 90 percent in half yearly class VI A');

    expect($below->matchedKey)->toBe('intent:exam_failing')
        ->and($below->text)->toContain('below 90%', 'Rahul Sharma (85%)', 'Rahul Verma (not passed)')
        ->and($below->text)->not->toContain('Rohan');
});

it('says which subject lists are pending - every list for the office, only her own for a teacher', function () {
    $all = examsAsk($this->admin, 'which marks are pending in half yearly');

    expect($all->matchedKey)->toBe('intent:exam_marks_pending')
        ->and($all->text)->toContain('4 of 4', 'Class VI A English (filled, not submitted)', 'Class VI B Maths (not started)');

    // A subject teacher of VI A Maths: that one list only.
    $own = examsAsk(examsSubjectTeacher($this), 'which marks are pending in half yearly');

    expect($own->matchedKey)->toBe('intent:exam_marks_pending')
        ->and($own->text)->toContain('1 of 1 of your subject lists', 'Class VI A Maths (filled, not submitted)')
        ->and($own->text)->not->toContain('English', 'VI B');
});

// ------------------------------------------------------------ role and scope

it('refuses a section’s toppers to a role without Results', function () {
    // The shipped teacher has Marks register, not Results.
    $reply = examsAsk($this->teacher, 'toppers of class VI A in half yearly');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->not->toContain('Rohan');
});

it('keeps a class teacher to her own section', function () {
    $ct = chatbotTeacherWith($this, ['students.view', 'exams.results', 'exam.marks.register']);

    $own = examsAsk($ct, 'toppers in half yearly');
    expect($own->outcome)->toBe(ChatReply::ANSWERED)
        ->and($own->text)->toContain('Toppers of Class VI A', 'Rohan Gupta');

    $other = examsAsk($ct, 'toppers of class VI B in half yearly');
    expect($other->outcome)->toBe(ChatReply::DENIED)
        ->and($other->text)->not->toContain('Bela');

    // Bela is in VI B - not one of hers.
    $bela = examsAsk($ct, 'Bela Singh marks in half yearly');
    expect($bela->text)->not->toContain('70 / 100');
});

it('gives a subject teacher no student’s marks - she sees no class’s students', function () {
    $reply = examsAsk(examsSubjectTeacher($this), 'Rohan Gupta marks in half yearly');

    expect($reply->outcome)->not->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->not->toContain('92', '95');
});

// ------------------------------------------------------------ parents

it('gives a parent their own child’s published result, never the rank or another child', function () {
    $parent = examsParent();

    expect(examsAsk($parent, 'my child result')->text)->toContain('no result has been published yet');

    examsResult();
    $reply = examsAsk($parent, 'my child result');

    expect($reply->matchedKey)->toBe('intent:exam_child_result')
        ->and($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('Rohan Gupta — Annual Report Card', 'English: 95 / 100', 'Total: 187 / 200', '93.5%')
        ->and($reply->text)->not->toContain('Rahul', 'Bela', 'rank', 'Rank');
});

it('shows a parent nothing of an unpublished result', function () {
    $parent = examsParent();
    examsResult(publish: false);

    expect(examsAsk($parent, 'my son marks')->text)->toContain('no result has been published yet')
        ->not->toContain('187');
});

it('gives a parent only the results of the session picked in the top bar', function () {
    $parent = examsParent();
    examsResult();

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2024-25',
        'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false,
    ]);
    $parent->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect(examsAsk($parent, 'my child result')->text)->toContain('no result has been published yet')
        ->not->toContain('187');
});

// ------------------------------------------------------------ the AI tool, and what is not ours

it('answers the same through the AI tool', function () {
    $this->actingAs($this->admin);
    $out = app(AnswerTools::class)->run($this->admin, false, 'exam_toppers', [
        'class_id' => $this->six->id, 'section_id' => $this->a->id, 'exam' => 'Half Yearly', 'top' => 1,
    ]);

    expect($out['ok'])->toBeTrue()
        ->and($out['text'])->toContain('1. Rohan Gupta')
        ->and($out['text'])->not->toContain('Rahul Sharma');

    // A teacher without Results may not use the tool at all.
    expect(app(AnswerTools::class)->run($this->teacher, false, 'exam_toppers', ['class_id' => $this->six->id])['ok'])->toBeFalse();
});

it('leaves a “how do I” question to the help articles', function () {
    $reply = examsAsk($this->admin, 'how do I enter marks');

    expect((string) $reply->matchedKey)->not->toStartWith('intent:exam_');
});
