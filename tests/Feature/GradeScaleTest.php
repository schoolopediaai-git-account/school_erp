<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Exams\GradeScales;
use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\GradeScale;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\GradeScaleService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\GradeScaleTemplates;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Grade scales (M11-05): versioned by date, applied by report card part and
| class, started from templates that are data.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);

    $this->scales = app(GradeScaleService::class);
    $this->structure = app(AcademicStructureService::class);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
});

function examOn(string $day): Exam
{
    return new Exam(['starts_on' => $day, 'ends_on' => $day]);
}

it('ships only templates that would save', function () {
    foreach (array_keys(GradeScaleTemplates::all()) as $key) {
        $scale = $this->scales->createFromTemplate($key);

        expect($scale->versions->first()->bands)->not->toBeEmpty();
        $scale->delete();
    }
});

it('puts the school’s own board’s templates first', function () {
    expect(array_key_first(GradeScaleTemplates::ordered('ICSE')))->toBe('icse-supw')
        ->and(array_key_first(GradeScaleTemplates::ordered('CBSE')))->toStartWith('cbse-');
});

it('turns a percentage into the band it reaches, without rounding it up', function () {
    $scale = $this->scales->createFromTemplate('cbse-scholastic-8');
    $version = $scale->versions->first();

    expect($version->bandFor(91)->grade)->toBe('A1')
        ->and($version->bandFor(90.5)->grade)->toBe('A2')
        ->and($version->bandFor(33)->grade)->toBe('D')
        ->and($version->bandFor(12)->grade)->toBe('E')
        ->and($version->bandFor(12)->is_fail)->toBeTrue()
        ->and((float) $version->bandFor(95)->grade_point)->toBe(10.0);
});

it('applies a template where it is usually used', function () {
    $scale = $this->scales->createFromTemplate('cbse-scholastic-8');
    $use = $scale->uses->sole();

    expect($use->report_card_part_id)->toBe(app(LookupCatalogue::class)->id('report_card_part', 'SCHOLASTIC'))
        ->and($use->school_class_id)->toBe($this->six->id);
});

it('picks the most particular scale for a subject, and a marks scale for marks shown as a grade', function () {
    $general = $this->scales->createFromTemplate('percentage-five');           // everywhere
    $cbse = $this->scales->createFromTemplate('cbse-scholastic-8');            // scholastic, VI
    $coScholastic = $this->scales->createFromTemplate('cbse-coscholastic-3');  // co-scholastic, VI

    $maths = $this->structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'result_as' => 'MARKS_TO_GRADE']);
    $art = $this->structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'category' => 'CO_SCHOLASTIC']);

    expect($this->scales->scaleFor($maths, $this->six)->is($cbse))->toBeTrue()
        ->and($this->scales->scaleFor($maths, $this->one)->is($general))->toBeTrue()
        ->and($this->scales->scaleFor($art, $this->six)->is($coScholastic))->toBeTrue();

    // A direct scale can never turn marks into a grade.
    $this->scales->setUses($coScholastic, [], []);
    $this->scales->setUses($general, [app(LookupCatalogue::class)->id('report_card_part', 'CO_SCHOLASTIC')], []);
    expect($this->scales->scaleFor($maths, $this->one))->toBeNull();

    // Switched off, it grades nothing.
    $this->scales->rename($cbse, $cbse->name, false);
    expect($this->scales->scaleFor($maths, $this->six))->toBeNull();
});

it('refuses bands that would leave marks without a grade', function (string $kind, array $rows, string $field) {
    $scale = $this->scales->create('Test', $kind);

    try {
        $this->scales->saveBands($scale->versions->first(), $rows);
        $this->fail('Saved bands that should have been refused.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe($field);
    }
})->with([
    'no zero' => ['MARKS', [['grade' => 'A', 'min' => 50], ['grade' => 'B', 'min' => 10]], 'bands'],
    'same start' => ['MARKS', [['grade' => 'A', 'min' => 0], ['grade' => 'B', 'min' => 0]], 'bands'],
    'over 100' => ['MARKS', [['grade' => 'A', 'min' => 101], ['grade' => 'B', 'min' => 0]], 'bands.0.min'],
    'no percent' => ['MARKS', [['grade' => 'A'], ['grade' => 'B', 'min' => 0]], 'bands.0.min'],
    'twice' => ['MARKS', [['grade' => 'A', 'min' => 50], ['grade' => 'a', 'min' => 0]], 'bands.1.grade'],
    'one grade' => ['DIRECT', [['grade' => 'A']], 'bands'],
    'direct with percent' => ['DIRECT', [['grade' => 'A', 'min' => 50], ['grade' => 'B']], 'bands.0.min'],
    'bad point' => ['DIRECT', [['grade' => 'A', 'point' => 'ten'], ['grade' => 'B']], 'bands.0.point'],
]);

it('grades an exam on the version in force on its first day, and keeps a used version as it was', function () {
    $scale = $this->scales->createFromTemplate('percentage-five');
    $first = $scale->versions->first();

    $this->scales->lock($first);

    expect(fn () => $this->scales->saveBands($first, [['grade' => 'X', 'min' => 0], ['grade' => 'Y', 'min' => 50]]))
        ->toThrow(DomainRefusal::class);

    $second = $this->scales->newVersion($scale, '2026-10-01', 'Principal’s note, 28 Sep');
    $this->scales->saveBands($second, [['grade' => 'P', 'min' => 40], ['grade' => 'F', 'min' => 0, 'fail' => true]]);

    $maths = $this->structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'result_as' => 'MARKS_TO_GRADE']);

    expect($this->scales->versionFor($maths, $this->six, examOn('2026-09-15'))->is($first))->toBeTrue()
        ->and($this->scales->versionFor($maths, $this->six, examOn('2026-10-01'))->is($second))->toBeTrue()
        ->and($first->fresh('bands')->bandFor(55)->grade)->toBe('C')
        ->and($second->fresh('bands')->bandFor(55)->grade)->toBe('P')
        ->and($second->bands)->toHaveCount(5); // copied, before its own were saved

    expect(fn () => $this->scales->newVersion($scale, '2026-10-01'))->toThrow(DomainRefusal::class);
    expect(fn () => $this->scales->deleteVersion($first->fresh()))->toThrow(DomainRefusal::class);

    $this->scales->deleteVersion($second->fresh());
    expect($scale->versions()->count())->toBe(1);
});

it('will not delete a scale somebody has been graded on', function () {
    $scale = $this->scales->createFromTemplate('percentage-five');
    $this->scales->lock($scale->versions->first());

    expect(fn () => $this->scales->delete($scale))->toThrow(DomainRefusal::class);
});

it('sets a scale up on screen', function () {
    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->assertSee('No scales yet')
        ->call('startAdding')
        ->assertSet('template', 'cbse-scholastic-8')
        ->assertSee('not a verified rule')
        ->call('createFromTemplate')
        ->assertHasNoErrors()
        ->assertSee('A1')
        ->set('bands.0.min', '90')
        ->set('reference', 'CBSE circular')
        ->call('saveBands')
        ->assertHasNoErrors()
        ->set('bands.1.min', '90')
        ->call('saveBands')
        ->assertHasErrors('bands')
        ->set('scaleForm.name', 'Scholastic')
        ->set('scaleForm.classes', [(string) $this->one->id])
        ->call('saveScale')
        ->assertHasNoErrors()
        ->set('newVersionFrom', '2026-04-01')
        ->call('newVersion')
        ->assertHasErrors('newVersion.effective_from');

    $scale = GradeScale::sole();

    expect($scale->name)->toBe('Scholastic')
        ->and((float) $scale->versions->first()->bands->first()->min_percent)->toBe(90.0)
        ->and($scale->versions->first()->reference)->toBe('CBSE circular')
        ->and($scale->uses->pluck('school_class_id')->all())->toBe([$this->one->id]);
});

it('starts an empty scale and refuses a name twice', function () {
    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->call('startAdding')
        ->set('blank', ['name' => 'Activities', 'kind' => 'DIRECT'])
        ->call('createBlank')
        ->assertHasNoErrors()
        ->assertSet('bands', [
            ['grade' => '', 'min' => '', 'point' => '', 'remark' => '', 'fail' => false],
            ['grade' => '', 'min' => '', 'point' => '', 'remark' => '', 'fail' => false],
        ])
        ->set('bands.0.grade', 'Good')
        ->set('bands.1.grade', 'Fair')
        ->call('saveBands')
        ->assertHasNoErrors()
        ->call('startAdding')
        ->set('blank', ['name' => 'Activities', 'kind' => 'MARKS'])
        ->call('createBlank')
        ->assertHasErrors('blank.name');
});

it('keeps the page from somebody who may not set exams up', function () {
    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    $this->actingAs($teacher)->get('/exams/grades')->assertForbidden();
    $this->actingAs($this->admin)->get('/exams/grades')->assertOk()->assertSee('Grade scales');
});
