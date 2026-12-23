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
use App\Services\PermissionService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\GradeScaleTemplates;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Grade scales (M11-05, simple-grades-plan.md): a name and a list of grades,
| versioned by date, started from templates that are data. A subject picks
| its scale; one scale grades the total. The old part + class matching stays
| for a subject with no scale of its own.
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

it('names no board and no report card part in a template', function () {
    foreach (GradeScaleTemplates::all() as $key => $template) {
        $words = $template['name'].' '.$template['note'];

        expect($words)->not->toMatch('/CBSE|ICSE|scholastic/i', $key)
            ->and($template)->not->toHaveKeys(['kind', 'boards']);
    }

    expect(array_key_first(GradeScaleTemplates::all()))->toBe('percentage-five');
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

it('still feeds the old matching from a template, for a subject with no scale of its own', function () {
    $scale = $this->scales->createFromTemplate('cbse-scholastic-8');
    $use = $scale->uses->sole();

    expect($use->report_card_part_id)->toBe(app(LookupCatalogue::class)->id('subject_kind', 'SCHOLASTIC'))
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
    $this->scales->setUses($general, [app(LookupCatalogue::class)->id('subject_kind', 'CO_SCHOLASTIC')], []);
    expect($this->scales->scaleFor($maths, $this->one))->toBeNull();

    // Switched off, it grades nothing.
    $this->scales->rename($cbse, $cbse->name, false);
    expect($this->scales->scaleFor($maths, $this->six))->toBeNull();
});

it('refuses bands that would leave marks without a grade', function (array $rows, string $field) {
    $scale = $this->scales->create('Test');

    try {
        $this->scales->saveBands($scale->versions->first(), $rows);
        $this->fail('Saved bands that should have been refused.');
    } catch (DomainRefusal $e) {
        expect($e->field)->toBe($field);
    }
})->with([
    'no zero' => [[['grade' => 'A', 'min' => 50], ['grade' => 'B', 'min' => 10]], 'bands'],
    'same start' => [[['grade' => 'A', 'min' => 0], ['grade' => 'B', 'min' => 0]], 'bands'],
    'over 100' => [[['grade' => 'A', 'min' => 101], ['grade' => 'B', 'min' => 0]], 'bands.0.min'],
    'first without a percent' => [[['grade' => 'A'], ['grade' => 'B', 'min' => 0]], 'bands.0.min'],
    'last without a percent' => [[['grade' => 'A', 'min' => 50], ['grade' => 'B']], 'bands.1.min'],
    'twice' => [[['grade' => 'A', 'min' => 50], ['grade' => 'a', 'min' => 0]], 'bands.1.grade'],
    'one grade' => [[['grade' => 'A']], 'bands'],
    'bad point' => [[['grade' => 'A', 'point' => 'ten'], ['grade' => 'B']], 'bands.0.point'],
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

it('adds grades one at a time from the form, starting a new list, as on the old ERP', function () {
    $page = Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->assertSee('No scales yet')
        ->assertSet('gradeForm.scale', 'new')
        ->assertDontSee('How grades are given')
        ->assertDontSee('Subject categories')
        // A new list needs its name.
        ->set('gradeForm.grade', 'A')
        ->call('saveGrade')
        ->assertHasErrors('gradeForm.name')
        ->set('gradeForm.name', 'A – C')
        ->set('gradeForm.min', '62')
        ->assertSee('100')
        ->set('gradeForm.point', '10')
        ->set('gradeForm.remark', 'Outstanding')
        ->call('saveGrade')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    $scale = GradeScale::sole();

    $page->assertSet('gradeForm.scale', (string) $scale->id)
        ->assertSet('gradeForm.grade', '')
        ->assertSee('62 – 100')
        // Not reaching 0 % yet is said, not refused.
        ->assertSee('Marks below 62 % get no grade yet')
        ->set('gradeForm.grade', 'C')
        ->set('gradeForm.min', '0')
        ->set('gradeForm.fail', true)
        ->call('saveGrade')
        ->assertHasNoErrors()
        ->set('gradeForm.grade', 'B')
        ->set('gradeForm.min', '32')
        ->assertSee('below 62')
        ->call('saveGrade')
        ->assertHasNoErrors()
        ->assertSee('32 – below 62')
        ->assertDontSee('Marks below')
        // A grade without a % in a list with them is refused on its box.
        ->set('gradeForm.grade', 'D')
        ->call('saveGrade')
        ->assertHasErrors('gradeForm.min')
        // The same grade twice too.
        ->set('gradeForm.grade', 'a')
        ->set('gradeForm.min', '50')
        ->call('saveGrade')
        ->assertHasErrors('gradeForm.grade');

    $bands = $scale->fresh()->versions->first()->bands;

    expect($bands->pluck('grade')->all())->toBe(['A', 'B', 'C'])
        ->and((float) $bands[0]->grade_point)->toBe(10.0)
        ->and($bands[0]->remark)->toBe('Outstanding')
        ->and($bands[2]->is_fail)->toBeTrue()
        ->and($scale->fresh()->kind)->toBe(GradeScale::BOTH);
});

it('changes and removes one grade, the removal asked first', function () {
    $scale = $this->scales->createFromTemplate('percentage-five');
    $version = $scale->versions->first();

    $page = Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->call('editGrade', $version->id, 1)
        ->assertSet('gradeForm.grade', 'B')
        ->assertSet('gradeForm.min', '60')
        ->assertSee('Change grade')
        ->assertSee('below 80')
        ->set('gradeForm.min', '65')
        ->set('gradeForm.remark', 'Very good indeed')
        ->call('saveGrade')
        ->assertHasNoErrors()
        ->assertSet('editIndex', null);

    $b = $version->fresh('bands')->bands->firstWhere('grade', 'B');
    expect((float) $b->min_percent)->toBe(65.0)->and($b->remark)->toBe('Very good indeed');

    $page->call('confirmRemoveGrade', $version->id, 4)
        ->assertSee('Remove grade E?')
        ->call('cancelRemoveGrade');

    expect($version->fresh('bands')->bands)->toHaveCount(5);

    $page->call('confirmRemoveGrade', $version->id, 4)
        ->call('removeGrade')
        ->assertDispatched('toast', variant: 'success');

    expect($version->fresh('bands')->bands->pluck('grade')->all())->toBe(['A', 'B', 'C', 'D']);
});

it('keeps only picked grades in a list with no percentages', function () {
    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->set('gradeForm.name', 'Activities')
        ->set('gradeForm.grade', 'Good')
        ->call('saveGrade')
        ->assertHasNoErrors()
        ->set('gradeForm.grade', 'Fair')
        ->call('saveGrade')
        ->assertHasNoErrors()
        ->assertSee('Picked only')
        ->call('settings', GradeScale::sole()->id)
        ->assertSee('Not possible yet: every grade needs a %')
        // Another list of the same name is refused.
        ->set('gradeForm.scale', 'new')
        ->set('gradeForm.name', 'Activities')
        ->set('gradeForm.grade', 'X')
        ->call('saveGrade')
        ->assertHasErrors('gradeForm.name');

    expect(GradeScale::sole()->kind)->toBe(GradeScale::DIRECT);
});

it('will not change a version somebody has been graded on', function () {
    $scale = $this->scales->createFromTemplate('percentage-five');
    $this->scales->lock($scale->versions->first());

    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->assertSee('so it is read-only')
        ->set('gradeForm.scale', (string) $scale->id)
        ->assertSee('so it cannot change')
        ->set('gradeForm.grade', 'Z')
        ->set('gradeForm.min', '5')
        ->call('saveGrade')
        ->assertHasErrors('gradeForm')
        // A new version from a date is the way, from the list's settings.
        ->call('settings', $scale->id)
        ->set('newVersionFrom', '2026-10-01')
        ->call('newVersion')
        ->assertHasNoErrors()
        ->assertSet('gradeForm.scale', (string) $scale->id)
        ->call('saveGrade')
        ->assertHasNoErrors();

    $versions = $scale->fresh()->versions;

    expect($versions)->toHaveCount(2)
        ->and($versions->first()->bands->pluck('grade')->all())->toContain('Z')
        ->and($versions->last()->bands->pluck('grade')->all())->not->toContain('Z');
});

it('starts a list from a ready one, in a drawer, and renames it in settings', function () {
    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->call('openTemplates')
        ->assertSet('template', 'percentage-five')
        ->assertSee('A ready list is only a start')
        ->assertSee('A1 – E (8 grades)')
        ->assertDontSee('CBSE')
        ->set('template', 'cbse-scholastic-8')
        ->call('createFromTemplate')
        ->assertHasNoErrors()
        ->assertSet('showTemplates', false)
        ->assertSee('91 – 100')
        // Twice is refused in the drawer.
        ->call('openTemplates')
        ->set('template', 'cbse-scholastic-8')
        ->call('createFromTemplate')
        ->assertHasErrors('template')
        ->call('closeTemplates')
        ->call('settings', GradeScale::sole()->id)
        ->set('scaleForm.name', 'Main grades')
        ->call('saveScale')
        ->assertHasNoErrors()
        ->set('newVersionFrom', '2026-04-01')
        ->call('newVersion')
        ->assertHasErrors('newVersion.effective_from');

    expect(GradeScale::sole()->name)->toBe('Main grades');
});

it('uses one scale for the total, asked first, and never a scale without percentages', function () {
    $five = $this->scales->createFromTemplate('percentage-five');
    $eight = $this->scales->createFromTemplate('cbse-scholastic-8');
    $picked = $this->scales->createFromTemplate('cbse-coscholastic-3');

    $page = Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->assertSee('No scale is used for the total yet')
        ->call('$set', 'confirmingTotal', $five->id)
        ->assertSee('Use “A – E (5 grades)” for the total?')
        ->call('useForTotal')
        ->assertDispatched('toast', variant: 'success')
        ->assertSet('confirmingTotal', null)
        ->assertSee('Used for the total')
        ->assertDontSee('No scale is used for the total yet');

    expect($five->fresh()->for_total)->toBeTrue();

    // Moving it says which scale it moves from.
    $page->call('$set', 'confirmingTotal', $eight->id)
        ->assertSee('instead of “A – E (5 grades)”')
        ->call('useForTotal');

    expect($eight->fresh()->for_total)->toBeTrue()
        ->and($five->fresh()->for_total)->toBeFalse();

    // A scale whose grades are only picked cannot grade a percentage.
    $page->call('$set', 'confirmingTotal', $picked->id)
        ->call('useForTotal')
        ->assertDispatched('toast', variant: 'error');

    // Nor one that does not reach 0 % yet.
    $this->scales->removeGrade($five->versions->first(), 4);
    $page->call('$set', 'confirmingTotal', $five->id)
        ->call('useForTotal')
        ->assertDispatched('toast', variant: 'error');

    expect($this->scales->totalScale()?->id)->toBe($eight->id);

    // ...and the total scale is not deleted from under the report cards.
    $page->call('$set', 'confirmingDelete', $eight->id)
        ->call('delete')
        ->assertDispatched('toast', variant: 'error');

    expect(GradeScale::find($eight->id))->not->toBeNull();
});

it('says how many subjects use each scale, and keeps a scale they use', function () {
    $three = $this->scales->createFromTemplate('three-grades-62-32');
    $art = $this->structure->saveSubject(['code' => 'ART', 'name' => 'Art']);
    $music = $this->structure->saveSubject(['code' => 'MUS', 'name' => 'Music']);
    $this->scales->setSubjectScale($art, $three->id);
    $this->scales->setSubjectScale($music, $three->id);

    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->assertSee('Used by 2 subjects')
        ->call('settings', $three->id)
        ->assertSee('Art, Music')
        ->call('$set', 'confirmingDelete', $three->id)
        ->call('delete')
        ->assertDispatched('toast', variant: 'error');

    expect(GradeScale::find($three->id))->not->toBeNull();

    $this->scales->setSubjectScale($art, null);
    $this->scales->setSubjectScale($music, null);

    Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->assertSee('Used by no subject')
        ->call('$set', 'confirmingDelete', $three->id)
        ->call('delete')
        ->assertDispatched('toast', variant: 'success');

    expect(GradeScale::find($three->id))->toBeNull();
});

it('removes a version only after the confirm box', function () {
    $scale = $this->scales->createFromTemplate('percentage-five');
    $second = $this->scales->newVersion($scale, '2026-10-01');

    $page = Livewire::actingAs($this->admin)
        ->test(GradeScales::class)
        ->call('pickVersion', $scale->id, $second->id)
        ->assertSee('From 01/10/2026')
        ->call('settings', $scale->id)
        ->call('$set', 'confirmingVersion', $second->id)
        ->assertSee('Remove this version?')
        ->call('$set', 'confirmingVersion', null);

    expect($scale->versions()->count())->toBe(2);

    $page->call('$set', 'confirmingVersion', $second->id)
        ->call('deleteVersion')
        ->assertHasNoErrors();

    expect($scale->versions()->count())->toBe(1);
});

it('shows the lists but no form to somebody who may only look', function () {
    $this->scales->createFromTemplate('percentage-five');
    $viewer = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'grades_viewer'], ['name' => 'Grades viewer', 'scope' => 'staff'])->id]);
    app(PermissionService::class)->setMany(Role::where('code', 'grades_viewer')->sole(), ['exams.grades'], true);

    Livewire::actingAs($viewer)
        ->test(GradeScales::class)
        ->assertSee('A – E (5 grades)')
        ->assertDontSee('Percent from')
        ->assertDontSee('Start from a ready list')
        ->call('editGrade', GradeScale::sole()->versions->first()->id, 0)
        ->call('saveGrade')
        ->assertDispatched('toast', variant: 'error');
});

it('keeps the page from somebody who may not set exams up', function () {
    $teacher = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher'])->id]);

    $this->actingAs($teacher)->get('/exams/grades')->assertForbidden();
    $this->actingAs($this->admin)->get('/exams/grades')->assertOk()->assertSee('Grade scales');
});

it('keeps percentages on a scale and lets it grade both ways', function () {
    $scales = app(GradeScaleService::class);
    $scale = $scales->create('Primary both');
    $version = $scale->versions()->first();

    $version = $scales->saveBands($version, [['grade' => 'A', 'min' => '60'], ['grade' => 'B', 'min' => '0']]);

    expect($scale->fresh()->convertsMarks())->toBeTrue()
        ->and($scale->fresh()->givesDirectly())->toBeTrue()
        ->and($scale->fresh()->kindLabel())->toBe('From marks or picked')
        ->and($version->bandFor(75)->grade)->toBe('A');

    // Percentages taken off: the grades are only picked.
    $scales->saveBands($version, [['grade' => 'A'], ['grade' => 'B']]);

    expect($scale->fresh()->kind)->toBe(GradeScale::DIRECT)
        ->and($scale->fresh()->kindLabel())->toBe('Picked only');
});
