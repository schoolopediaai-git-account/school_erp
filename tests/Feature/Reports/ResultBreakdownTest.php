<?php

use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Result;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Reports\Breakdowns\ResultBreakdown;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;

require_once __DIR__.'/ResultBreakdownFixture.php';

/*
| Reports -> Students · class-wise, "Exam result": the roll split by the
| stored result of one result setup - by overall grade, or passed / not.
| The fixture is described in ResultBreakdownFixture.php.
*/

beforeEach(function () {
    buildResultBreakdownFixture($this);
    $this->breakdown = app(ResultBreakdown::class);
    $this->grade = ['exam' => (string) $this->setup->id, 'by' => 'grade'];
    $this->pass = ['exam' => (string) $this->setup->id, 'by' => 'pass'];
});

it('offers the result setups newest first, and starts on the latest one made', function () {
    $unmade = unmadeResultSetup($this);

    $filters = $this->breakdown->filters();

    expect($this->breakdown->key())->toBe('result')
        ->and(array_keys($filters))->toBe(['exam', 'by'])
        ->and($filters['exam']['options'])->toBe([
            (string) $unmade->id => 'Annual result (not made yet)',
            (string) $this->setup->id => 'Term 1 result',
        ])
        ->and($filters['by']['options'])->toHaveKeys(['grade', 'pass'])
        ->and($this->breakdown->defaults())->toBe(['exam' => (string) $this->setup->id, 'by' => 'grade']);
});

it('lists the grades in the grade scale’s order, "No result yet" last and muted', function () {
    // The marks scale only - the co-scholastic scale is given directly and
    // never grades an overall result.
    expect($this->breakdown->values($this->grade))->toBe([
        'A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D', 'E' => 'E', 'none' => 'No result yet',
    ])->and($this->breakdown->mutedValues())->toBe(['none']);
});

it('counts the grades class by class and section by section', function () {
    // Dev is INCOMPLETE (Maths missing) and Esha's class has no result.
    expect($this->breakdown->counts($this->admin, $this->grade, null, null, 'class'))->toBe([
        $this->eight->id => ['A' => 1, 'D' => 2, 'none' => 1],
        $this->seven->id => ['none' => 1],
    ]);

    $bySection = $this->breakdown->counts($this->admin, $this->grade, $this->eight->id, null, 'section');
    expect($bySection[$this->a->id])->toEqualCanonicalizing(['A' => 1, 'D' => 1])
        ->and($bySection[$this->b->id])->toEqualCanonicalizing(['D' => 1, 'none' => 1]);
});

it('splits by pass or fail on the result’s own status', function () {
    expect($this->breakdown->values($this->pass))->toBe([
        'pass' => 'Passed', 'fail' => 'Not passed', 'none' => 'No result yet',
    ]);

    $counts = $this->breakdown->counts($this->admin, $this->pass, null, null, 'class');
    expect($counts[$this->eight->id])->toEqualCanonicalizing(['pass' => 1, 'fail' => 2, 'none' => 1])
        ->and($counts[$this->seven->id])->toBe(['none' => 1]);
});

it('offers Compartment when the result allows one', function () {
    $this->setup->update(['compartment_limit' => 1]);
    Result::query()->where('student_id', $this->bela->id)->update(['status' => Result::COMPARTMENT]);

    expect(array_keys($this->breakdown->values($this->pass)))->toBe(['pass', 'compartment', 'fail', 'none'])
        ->and($this->breakdown->counts($this->admin, $this->pass, $this->eight->id, $this->a->id, 'section'))
        ->toEqualCanonicalizing([$this->a->id => ['pass' => 1, 'compartment' => 1]]);
});

it('lists the students in a value, in class and roll order', function () {
    $ids = fn (string $value, array $filters, ?int $class = null) => $this->breakdown
        ->students($this->admin, $filters, $value, $class, null)->pluck('id')->map(fn ($id) => (int) $id)->all();

    expect($ids('D', $this->grade))->toBe([$this->bela->id, $this->chirag->id])
        ->and($ids('A', $this->grade))->toBe([$this->aarav->id])
        // Ordered by class id, as every list on the page is: Class VIII was
        // created first, so Dev comes before Esha.
        ->and($ids('none', $this->grade))->toBe([$this->dev->id, $this->esha->id])
        ->and($ids('none', $this->grade, $this->seven->id))->toBe([$this->esha->id])
        ->and($ids('fail', $this->pass))->toBe([$this->bela->id, $this->chirag->id])
        ->and($ids('X', $this->grade))->toBe([]);
});

it('gives the total, percentage, grade and result for a page of students', function () {
    $students = $this->breakdown->students($this->admin, $this->pass, 'fail', null, null)->get()
        ->push($this->esha);

    $columns = $this->breakdown->listColumns($this->pass, $students);

    expect(array_keys($columns))->toBe(['Total', '%', 'Grade', 'Result'])
        ->and($columns['Total'][$this->bela->id])->toBe('70 / 200')
        ->and($columns['%'][$this->bela->id])->toBe('35')
        ->and($columns['Grade'][$this->bela->id])->toBe('D')
        ->and($columns['Result'][$this->bela->id])->toBe('Not passed')
        ->and($columns['Total'][$this->esha->id])->toBe('—')
        ->and($columns['Result'][$this->esha->id])->toBe('No result yet');

    expect(array_keys($this->breakdown->listColumns($this->grade, $students)))->toBe(['Total', '%', 'Grade']);
});

it('puts everybody in "No result yet" for a result not made yet', function () {
    $filters = ['exam' => (string) unmadeResultSetup($this)->id, 'by' => 'grade'];

    expect($this->breakdown->counts($this->admin, $filters, null, null, 'class'))->toBe([
        $this->eight->id => ['none' => 4],
        $this->seven->id => ['none' => 1],
    ]);

    $nothing = ['exam' => null, 'by' => 'grade'];
    expect($this->breakdown->values($nothing))->toBe(['none' => 'No result yet'])
        ->and(array_sum($this->breakdown->counts($this->admin, $nothing, null, null, 'class')[$this->eight->id]))->toBe(4)
        ->and($this->breakdown->students($this->admin, $nothing, 'none', null, null)->count())->toBe(5);
});

it('counts only the sections a class teacher teaches', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'class_teacher')->value('id')]);
    app(RoleAbilities::class)->forget();
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->b->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    expect($this->breakdown->counts($teacher, $this->grade, null, null, 'class'))->toEqualCanonicalizing([
        $this->eight->id => ['D' => 1, 'none' => 1],
    ])->and($this->breakdown->students($teacher, $this->grade, 'D', null, null)->pluck('id')->map(fn ($id) => (int) $id)->all())
        ->toBe([$this->chirag->id]);
});

it('offers only the result setups of the session picked in the top bar', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2024-25',
        'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    $this->actingAs($this->admin);
    app(SchoolContext::class)->forget();

    $breakdown = app(ResultBreakdown::class);

    expect($breakdown->filters()['exam']['options'])->toBe([])
        ->and($breakdown->defaults()['exam'])->toBeNull()
        // A setup of another session typed into the URL is no result at all.
        ->and($breakdown->counts($this->admin, $this->grade, null, null, 'class'))->toBe([]);
});
