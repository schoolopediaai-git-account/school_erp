<?php

use App\Livewire\Academics\ClassTeachers;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\SubjectTeacher;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\PermissionService;
use App\Services\TeacherAssignmentService;
use App\Services\TimetableSetupService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Database\Seeders\SchoolSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| Academics -> Class teachers: every section's class teacher and subject
| teachers, set in one place.
*/

beforeEach(function () {
    $this->seed(SchoolSeeder::class);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->structure = app(AcademicStructureService::class);

    $this->six = SchoolClass::create(['code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['name' => 'A']);
    $this->b = Section::create(['name' => 'B']);
    $this->structure->assignSection($this->six, $this->a);
    $this->structure->assignSection($this->six, $this->b);

    $this->maths = $this->structure->saveSubject(['code' => 'MATH', 'name' => 'Mathematics', 'type' => 'THEORY']);
    $this->art = $this->structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'type' => 'THEORY']);
    $this->structure->assignSubject($this->six, $this->maths);
    $this->structure->assignSubject($this->six, $this->art);

    $this->anita = Staff::factory()->create(['first_name' => 'Anita', 'last_name' => 'Rao', 'status' => 'ACTIVE', 'is_teaching' => true]);
    $this->bala = Staff::factory()->create(['first_name' => 'Bala', 'last_name' => 'Iyer', 'status' => 'ACTIVE', 'is_teaching' => true]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

it('opens on the first section with a gap and lists every subject, timetabled or not', function () {
    Livewire::actingAs($this->admin)->test(ClassTeachers::class)
        ->assertOk()
        ->assertSet('class', $this->six->id)
        ->assertSet('section', $this->a->id)
        ->assertSee('Mathematics')->assertSee('Art')
        ->assertSee('Not in the timetable')
        ->assertViewHas('done', 0)->assertSee('sections have every teacher.');

    $this->actingAs($this->admin)->get(route('academics.teachers'))->assertOk();
});

it('saves the class teacher and the subject teachers together, on Save only', function () {
    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->b->id])
        ->test(ClassTeachers::class)
        ->set('classTeacher', (string) $this->bala->id)
        ->set('teacherOf.'.$this->maths->id, (string) $this->anita->id)
        ->assertNotDispatched('toast')
        ->assertSee('2 changes not saved');

    // A pick is only a pick.
    expect(ClassTeacher::count())->toBe(0)->and(SubjectTeacher::count())->toBe(0);

    $screen->call('save')
        ->assertDispatched('toast', variant: 'success')
        ->assertDontSee('changes not saved')
        ->assertSet('savedClassTeacher', (string) $this->bala->id);

    expect(ClassTeacher::sole()->only(['staff_id', 'section_id']))->toBe(['staff_id' => $this->bala->id, 'section_id' => $this->b->id])
        ->and(SubjectTeacher::sole()->only(['staff_id', 'subject_id', 'section_id']))->toBe(['staff_id' => $this->anita->id, 'subject_id' => $this->maths->id, 'section_id' => $this->b->id])
        // Giving a subject records that she can teach it.
        ->and($this->anita->canTeach()->pluck('subjects.id')->all())->toBe([$this->maths->id]);
});

it('refuses one teacher as class teacher of two sections', function () {
    app(TeacherAssignmentService::class)->setClassTeacher($this->six, $this->a, $this->anita);

    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->b->id])
        ->test(ClassTeachers::class)
        ->assertSee('already class teacher of VI / A')
        ->set('classTeacher', (string) $this->anita->id)
        ->set('teacherOf.'.$this->maths->id, (string) $this->bala->id)
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    // All or nothing: the subject pick is not saved either.
    expect(ClassTeacher::count())->toBe(1)->and(SubjectTeacher::count())->toBe(0);
});

it('gives a section\'s teachers to the other sections, one subject or all', function () {
    $assign = app(TeacherAssignmentService::class);
    $assign->setSubjectTeacher($this->six, $this->a, $this->maths, $this->anita);
    $assign->setSubjectTeacher($this->six, $this->a, $this->art, $this->bala);

    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(ClassTeachers::class)
        ->assertSee('Same for every section')
        ->call('spread', $this->maths->id);

    expect(SubjectTeacher::where('section_id', $this->b->id)->pluck('staff_id', 'subject_id')->all())->toBe([$this->maths->id => $this->anita->id]);

    $screen->call('spread', null)->assertDispatched('toast', variant: 'success');

    expect(SubjectTeacher::where('section_id', $this->b->id)->pluck('staff_id', 'subject_id')->all())
        ->toEqualCanonicalizing([$this->maths->id => $this->anita->id, $this->art->id => $this->bala->id]);
});

it('moves to the next section that still needs somebody', function () {
    $assign = app(TeacherAssignmentService::class);
    $assign->setClassTeacher($this->six, $this->a, $this->anita);
    $assign->setSubjectTeacher($this->six, $this->a, $this->maths, $this->anita);
    $assign->setSubjectTeacher($this->six, $this->a, $this->art, $this->bala);

    Livewire::actingAs($this->admin)->test(ClassTeachers::class)
        ->assertSet('section', $this->b->id)
        ->call('open', $this->six->id, $this->a->id)
        ->assertSee('Every teacher chosen')
        ->call('nextSection')
        ->assertSet('section', $this->b->id);
});

it('never touches a section or subject of another class', function () {
    $seven = SchoolClass::create(['code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $c = Section::create(['name' => 'C']);
    $this->structure->assignSection($seven, $c);

    expect(fn () => Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(ClassTeachers::class)
        ->set('section', $c->id)
        ->set('classTeacher', (string) $this->anita->id)
        ->call('save'))
        ->toThrow(ModelNotFoundException::class);

    expect(ClassTeacher::count())->toBe(0);
});

it('shows a teacher without Edit the sheet, locked; a plain teacher not at all', function () {
    $head = User::factory()->create(['role_id' => Role::where('code', 'vice_principal')->value('id')]);

    Livewire::actingAs($head)->test(ClassTeachers::class)
        ->assertOk()
        ->assertDontSee('Copy to the other sections')
        ->assertDontSeeHtml('dusk="save-teachers"')
        ->set('classTeacher', (string) $this->anita->id)
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(ClassTeacher::count())->toBe(0);

    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->actingAs($teacher)->get(route('academics.teachers'))->assertForbidden();
});

it('asks before leaving a section with picks not saved', function () {
    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(ClassTeachers::class)
        ->set('teacherOf.'.$this->maths->id, (string) $this->anita->id)
        ->call('open', $this->six->id, $this->b->id)
        ->assertSet('section', $this->a->id)
        ->assertSee('Leave without saving?');

    // Stay: the pick is still there.
    $screen->call('stay')
        ->assertSet('leaveTo', null)
        ->assertSet('teacherOf.'.$this->maths->id, (string) $this->anita->id);

    // The section dropdown asks too, and goes back meanwhile.
    $screen->set('section', $this->b->id)
        ->assertSet('section', $this->a->id)
        ->assertSee('Leave without saving?')
        ->call('discardAndLeave')
        ->assertSet('section', $this->b->id)
        ->assertSet('teacherOf.'.$this->maths->id, '');

    expect(SubjectTeacher::count())->toBe(0);
});

it('copies only what is saved', function () {
    app(TeacherAssignmentService::class)->setSubjectTeacher($this->six, $this->a, $this->maths, $this->anita);

    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(ClassTeachers::class)
        ->set('teacherOf.'.$this->art->id, (string) $this->bala->id)
        ->call('spread', null)
        ->assertDispatched('toast', variant: 'error');

    expect(SubjectTeacher::where('section_id', $this->b->id)->count())->toBe(0);
});

it('opens a class without sections at once', function () {
    $nursery = SchoolClass::create(['code' => 'NUR', 'name' => 'Nursery', 'sequence' => 10]);
    $this->structure->assignSubject($nursery, $this->art);

    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(ClassTeachers::class)
        ->set('class', $nursery->id)
        ->assertSet('section', 0)
        ->set('classTeacher', (string) $this->bala->id)
        ->call('save')
        ->assertDispatched('toast', variant: 'success');

    expect(ClassTeacher::sole()->only(['school_class_id', 'section_id']))->toBe(['school_class_id' => $nursery->id, 'section_id' => null]);
});

// ------------------------------------- one teacher, more than one section

function ctLimit(int $limit): void
{
    app(SchoolContext::class)->school()->update(['class_teacher_limit' => $limit]);
    app(SchoolContext::class)->forget();
}

it('asks before making a class teacher of one more section, when the school allows it', function () {
    ctLimit(2);
    app(TeacherAssignmentService::class)->setClassTeacher($this->six, $this->a, $this->anita);

    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->b->id])
        ->test(ClassTeachers::class)
        ->assertSee('One teacher can look after up to 2 sections.')
        ->set('classTeacher', (string) $this->anita->id)
        ->call('save')
        ->assertSet('askClassTeacher', $this->anita->id)
        ->assertSee('Anita Rao is already class teacher of VI / A. Make them class teacher of Class VI B too?');

    // Nothing given until the yes.
    expect(ClassTeacher::count())->toBe(1);

    $screen->call('confirmClassTeacher')
        ->assertSet('askClassTeacher', null)
        ->assertDispatched('toast', variant: 'success');

    expect(ClassTeacher::where('staff_id', $this->anita->id)->pluck('section_id')->sort()->values()->all())
        ->toBe(collect([$this->a->id, $this->b->id])->sort()->values()->all())
        ->and(app(TeacherAssignmentService::class)->classTeacherOf()[$this->anita->id])->toBe('VI / A, VI / B');
});

it('gives nothing on Cancel', function () {
    ctLimit(2);
    app(TeacherAssignmentService::class)->setClassTeacher($this->six, $this->a, $this->anita);

    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->b->id])
        ->test(ClassTeachers::class)
        ->set('classTeacher', (string) $this->anita->id)
        ->call('save')
        ->call('cancelClassTeacher')
        ->assertSet('askClassTeacher', null)
        ->assertSet('classTeacher', '');

    expect(ClassTeacher::count())->toBe(1);
});

it('refuses past the school\'s limit, naming the sections', function () {
    ctLimit(2);
    $c = Section::create(['name' => 'C']);
    $this->structure->assignSection($this->six, $c);

    $assign = app(TeacherAssignmentService::class);
    $assign->setClassTeacher($this->six, $this->a, $this->anita);
    $assign->setClassTeacher($this->six, $this->b, $this->anita);

    expect(fn () => $assign->setClassTeacher($this->six, $c, $this->anita))
        ->toThrow(RuntimeException::class, 'already class teacher of 2 sections (VI / A, VI / B), the most the school allows');

    // The screen does not ask when the answer can only be no.
    Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $c->id])
        ->test(ClassTeachers::class)
        ->set('classTeacher', (string) $this->anita->id)
        ->call('save')
        ->assertSet('askClassTeacher', null)
        ->assertDispatched('toast', variant: 'error');

    expect(ClassTeacher::count())->toBe(2);
});

it('lets one teacher see the students of both sections', function () {
    ctLimit(2);
    $user = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->anita->update(['user_id' => $user->id]);

    $assign = app(TeacherAssignmentService::class);
    $assign->setClassTeacher($this->six, $this->a, $this->anita);
    $assign->setClassTeacher($this->six, $this->b, $this->anita);
    app(TeachingScope::class)->forget();

    expect(app(TeachingScope::class)->classTeacherSections($user->fresh())->pluck('section')->sort()->values()->all())
        ->toBe(collect([$this->a->id, $this->b->id])->sort()->values()->all())
        ->and(app(TimetableSetupService::class)->teacherLoads()->first(fn ($r) => $r['staff']->id === $this->anita->id)['class_teacher_of'])
        ->toBe('VI / A, VI / B');
});

it('lets whoever may edit the page set the limit, and nobody else', function () {
    Livewire::actingAs($this->admin)->test(ClassTeachers::class)
        ->call('openLimit')
        ->assertSet('limitOpen', true)
        ->assertSet('limit', '1')
        ->set('limit', '25')
        ->call('saveLimit')
        ->assertHasErrors(['limit' => 'max'])
        ->set('limit', '2')
        ->call('saveLimit')
        ->assertHasNoErrors()
        ->assertSet('limitOpen', false);

    app(SchoolContext::class)->forget();
    expect(app(SchoolContext::class)->school()->classTeacherLimit())->toBe(2);

    // Can open the page, cannot edit it.
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(['role_id' => $role->id, 'ability' => 'academics.teachers', 'created_at' => now(), 'updated_at' => now()]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)->test(ClassTeachers::class)
        ->assertOk()
        ->assertDontSeeHtml('dusk="class-teacher-settings"')
        ->call('openLimit')
        ->assertSet('limitOpen', false)
        ->set('limit', '5')
        ->call('saveLimit')
        ->assertDispatched('toast', variant: 'error');

    app(SchoolContext::class)->forget();
    expect(app(SchoolContext::class)->school()->classTeacherLimit())->toBe(2);
});

it('keeps the subject order dragged on this page, for every section of the class and nowhere else', function () {
    $science = $this->structure->saveSubject(['code' => 'SCI', 'name' => 'Science', 'type' => 'THEORY']);
    $this->structure->assignSubject($this->six, $science);
    $assign = app(TeacherAssignmentService::class);
    $order = fn ($section) => $assign->sheet($this->six, $section)['subjects']->map(fn ($r) => $r['subject']->id)->all();
    $usual = $this->six->subjects()->pluck('subjects.id')->all();
    $wanted = array_reverse($usual);

    $screen = Livewire::actingAs($this->admin)
        ->withQueryParams(['class' => $this->six->id, 'section' => $this->a->id])
        ->test(ClassTeachers::class)
        ->set('teacherOf.'.$this->maths->id, (string) $this->anita->id)
        ->call('arrangeSubjects', array_map('strval', $wanted))
        ->assertDispatched('toast', variant: 'success')
        // A teacher picked but not saved stays picked.
        ->assertSet('teacherOf.'.$this->maths->id, (string) $this->anita->id);

    expect($order($this->a))->toBe($wanted)
        ->and($order($this->b))->toBe($wanted)
        ->and($this->six->subjects()->pluck('subjects.id')->all())->toBe($usual)
        ->and(SubjectTeacher::count())->toBe(0);

    $screen->call('moveSubject', $wanted[0], 1);
    expect($order($this->a))->toBe([$wanted[1], $wanted[0], $wanted[2]]);

    // Only some of the class's subjects given: the others keep their places.
    $assign->arrange($this->six, [$wanted[2], $wanted[1]]);
    expect($order($this->a))->toBe([$wanted[2], $wanted[0], $wanted[1]]);
});

it('does not let someone without Edit change the subject order', function () {
    $viewer = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'order_viewer'], ['name' => 'Viewer', 'scope' => 'staff'])->id]);
    app(PermissionService::class)->setMany($viewer->role, ['academics.teachers'], true);

    Livewire::actingAs($viewer)->test(ClassTeachers::class)
        ->assertDontSee('sortGrid', false)
        ->call('arrangeSubjects', [$this->art->id, $this->maths->id]);

    expect(DB::table('class_subject')->whereNotNull('teacher_page_order')->count())->toBe(0);
});
