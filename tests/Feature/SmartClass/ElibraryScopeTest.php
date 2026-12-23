<?php

use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\LoginControlService;
use App\Support\Access\Abilities;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;

/*
| Who may read and manage which E-library PDFs (docs/design/smart-class-
| elibrary-plan.md 3.3, 8; E13.3): E-library classes are the E-library's own
| list and nobody is kept to a class - every reader sees every class; the
| "who can read it" ticks and the on/off switches decide; managing is the
| ability alone, on every class. canRead() and readableDocuments() must give
| the same answer.
|
| E-library classes V and IX. Mathematics is a class subject of each;
| Novel is a general subject with a PDF on the subject, on a chapter and on
| a topic.
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $user = fn (string $code, string $scope = 'staff') => User::factory()->create(['role_id' => $role($code, $scope)->id]);

    $this->teacher = $user('teacher');
    $this->clerk = $user('clerk');
    $this->principal = $user('principal');
    $this->librarian = $user('librarian');
    $this->student = $user('student', 'student');
    $this->parent = $user('parent', 'parent');

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->nine = ElibraryClass::factory()->create(['name' => 'Class IX', 'sort_order' => 9]);
    $fiveMaths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $nineMaths = Subject::factory()->inClass($this->nine)->create(['name' => 'Mathematics']);
    $fiveChapter = Chapter::factory()->create(['subject_id' => $fiveMaths->id]);
    $fiveTopic = Topic::factory()->create(['chapter_id' => $fiveChapter->id]);
    $nineTopic = Topic::factory()->create(['chapter_id' => Chapter::factory()->create(['subject_id' => $nineMaths->id])->id]);
    $novel = Subject::factory()->general()->create(['name' => 'Novel']);
    $novelChapter = Chapter::factory()->create(['subject_id' => $novel->id]);
    $novelTopic = Topic::factory()->create(['chapter_id' => $novelChapter->id]);

    $this->docs = [
        'five' => Document::factory()->onTopic($fiveTopic)->create(),
        'fiveWhole' => Document::factory()->wholeChapter($fiveChapter)->create(),
        'nine' => Document::factory()->onTopic($nineTopic)->create(),
        'novel' => Document::factory()->create(['subject_id' => $novel->id]),
        'novelChapter' => Document::factory()->wholeChapter($novelChapter)->create(),
        'novelTopic' => Document::factory()->onTopic($novelTopic)->create(),
        'fiveNoParents' => Document::factory()->onTopic($fiveTopic)->readers(parents: false)->create(),
        'fiveNoStaff' => Document::factory()->onTopic($fiveTopic)->readers(staff: false)->create(),
        'novelNoStudents' => Document::factory()->readers(students: false)->create(['subject_id' => $novel->id]),
        'fiveOff' => Document::factory()->onTopic($fiveTopic)->inactive()->create(),
    ];

    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->scope = app(ElibraryScope::class);
});

/**
 * The PDFs a person may open, by their keys - asked one at a time (canRead)
 * and as one query (readableDocuments); the two must agree.
 *
 * @return list<string>
 */
function elibraryReadable(User $user): array
{
    $scope = app(ElibraryScope::class);
    $docs = test()->docs;

    $oneByOne = collect($docs)->filter(fn (Document $d) => $scope->canRead($user, $d->fresh() ?? $d))->keys()->sort()->values()->all();
    $ids = $scope->readableDocuments(Document::query(), $user)->pluck('id')->all();
    $inSql = collect($docs)->filter(fn (Document $d) => in_array($d->id, $ids, true))->keys()->sort()->values()->all();

    expect($inSql)->toBe($oneByOne);

    return $oneByOne;
}

it('lets every staff role read every class - a teacher too - by the staff tick', function () {
    $all = ['five', 'fiveNoParents', 'fiveWhole', 'nine', 'novel', 'novelChapter', 'novelNoStudents', 'novelTopic'];

    expect($this->scope->audience($this->teacher))->toBe(ElibraryScope::STAFF)
        ->and(elibraryReadable($this->teacher))->toBe($all)
        ->and(elibraryReadable($this->clerk))->toBe($all)
        ->and(elibraryReadable($this->principal))->toBe($all);
});

it('lets a parent read every class, not just a child’s, by the parents’ tick', function () {
    expect($this->scope->audience($this->parent))->toBe(ElibraryScope::PARENT)
        ->and($this->scope->readAbility($this->parent))->toBe(Abilities::CHILD_ELIBRARY)
        ->and($this->scope->tickColumn($this->parent))->toBe('for_parents')
        ->and(elibraryReadable($this->parent))->toBe(['five', 'fiveNoStaff', 'fiveWhole', 'nine', 'novel', 'novelChapter', 'novelNoStudents', 'novelTopic']);
});

it('lets a student read every class by the students’ tick', function () {
    expect($this->scope->audience($this->student))->toBe(ElibraryScope::STUDENT)
        ->and($this->scope->readAbility($this->student))->toBe('elibrary.view')
        ->and(elibraryReadable($this->student))->toBe(['five', 'fiveNoParents', 'fiveNoStaff', 'fiveWhole', 'nine', 'novel', 'novelChapter', 'novelTopic']);
});

it('opens nothing without the reading tick, and nothing to nobody', function () {
    $control = app(LoginControlService::class);
    $control->setAbility($this->clerk, 'elibrary.view', false, $this->principal);
    $control->setAbility($this->parent, 'elibrary.child', false, $this->principal);
    app(RoleAbilities::class)->forget();

    expect(elibraryReadable($this->clerk))->toBe([])
        ->and(elibraryReadable($this->parent))->toBe([])
        ->and($this->scope->canReadAny($this->clerk))->toBeFalse()
        ->and($this->scope->canReadAny(null))->toBeFalse()
        ->and($this->scope->audience(null))->toBeNull()
        ->and($this->scope->tickColumn(null))->toBeNull();
});

it('lets elibrary.manage manage every class and elibrary.general the general subjects, staff only', function () {
    expect($this->scope->canManageClassSubjects($this->teacher))->toBeTrue()
        ->and($this->scope->canManageGeneral($this->teacher))->toBeFalse()
        ->and($this->scope->canManageClassSubjects($this->principal))->toBeTrue()
        ->and($this->scope->canManageGeneral($this->principal))->toBeTrue()
        // The librarian: general subjects only; the clerk nothing.
        ->and($this->scope->canManageClassSubjects($this->librarian))->toBeFalse()
        ->and($this->scope->canManageGeneral($this->librarian))->toBeTrue()
        ->and($this->scope->canManageClassSubjects($this->clerk))->toBeFalse()
        ->and($this->scope->canManageGeneral($this->clerk))->toBeFalse()
        // A parent or a student never manages.
        ->and($this->scope->canManageClassSubjects($this->parent))->toBeFalse()
        ->and($this->scope->canManageGeneral($this->parent))->toBeFalse()
        ->and($this->scope->canManageClassSubjects($this->student))->toBeFalse();

    // Every class alike - V and IX - and whoever manages a PDF may open it to check it, ticks and switches aside.
    expect($this->scope->canManageDocument($this->teacher, $this->docs['five']))->toBeTrue()
        ->and($this->scope->canManageDocument($this->teacher, $this->docs['nine']))->toBeTrue()
        ->and($this->scope->canRead($this->teacher, $this->docs['fiveNoStaff']))->toBeFalse()
        ->and($this->scope->canManageDocument($this->teacher, $this->docs['fiveNoStaff']))->toBeTrue()
        ->and($this->scope->canManageDocument($this->teacher, $this->docs['fiveOff']))->toBeTrue()
        // General subject PDFs - on the subject, a chapter or a topic - go by elibrary.general.
        ->and($this->scope->canManageDocument($this->teacher, $this->docs['novel']))->toBeFalse()
        ->and($this->scope->canManageDocument($this->teacher, $this->docs['novelTopic']))->toBeFalse()
        ->and($this->scope->canManageDocument($this->librarian, $this->docs['novel']))->toBeTrue()
        ->and($this->scope->canManageDocument($this->librarian, $this->docs['novelChapter']))->toBeTrue()
        ->and($this->scope->canManageDocument($this->librarian, $this->docs['five']))->toBeFalse();

    // Taking the tick away takes the managing away.
    app(LoginControlService::class)->setAbility($this->teacher, 'elibrary.manage', false, $this->principal);
    app(RoleAbilities::class)->forget();

    expect($this->scope->canManageClassSubjects($this->teacher))->toBeFalse()
        ->and($this->scope->canManageDocument($this->teacher, $this->docs['five']))->toBeFalse();
});

it('hides a PDF once it, its subject, class, chapter or topic is switched off or removed', function () {
    $five = $this->docs['five'];

    expect($this->scope->canRead($this->clerk, $five))->toBeTrue();

    $five->topic->update(['is_active' => false]);
    expect($this->scope->canRead($this->clerk, $five->fresh()))->toBeFalse();
    $five->topic->update(['is_active' => true]);

    $five->chapter->update(['is_active' => false]);
    expect($this->scope->canRead($this->clerk, $five->fresh()))->toBeFalse();
    $five->chapter->update(['is_active' => true]);

    // The E-library class switched off: all of Class V goes, Class IX and the general shelf stay.
    $this->five->update(['is_active' => false]);
    expect($this->scope->canRead($this->clerk, $five->fresh()))->toBeFalse()
        ->and(elibraryReadable($this->clerk))->toBe(['nine', 'novel', 'novelChapter', 'novelNoStudents', 'novelTopic']);
    $this->five->update(['is_active' => true]);

    // The class removed: the same.
    $this->five->delete();
    expect(elibraryReadable($this->clerk))->toBe(['nine', 'novel', 'novelChapter', 'novelNoStudents', 'novelTopic']);
    $this->five->restore();

    $five->subject->update(['is_active' => false]);
    expect($this->scope->canRead($this->clerk, $five->fresh()))->toBeFalse()
        ->and(elibraryReadable($this->clerk))->toBe(['nine', 'novel', 'novelChapter', 'novelNoStudents', 'novelTopic']);
    $five->subject->update(['is_active' => true]);

    // A general subject's chapter switched off hides only the PDFs under it.
    $this->docs['novelChapter']->chapter->update(['is_active' => false]);
    expect(elibraryReadable($this->clerk))->toBe(['five', 'fiveNoParents', 'fiveWhole', 'nine', 'novel', 'novelNoStudents']);
    $this->docs['novelChapter']->chapter->update(['is_active' => true]);

    $five->delete();
    expect($this->scope->canRead($this->clerk, $five))->toBeFalse();
});
