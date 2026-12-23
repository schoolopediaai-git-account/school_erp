<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\SmartClass\Elibrary\Manage;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\SmartClass\SmartClassSubjects;
use App\Support\Access\ElibraryScope;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Manage E-library: the E-library classes and the subjects in them, and the
| general subjects (docs/design/smart-class-elibrary-plan.md 3.3; E13.4-E13.6
| - Smart class -> Subjects folded in). `smartclass.subjects` adds, edits,
| re-orders, switches off and removes them; without it the lists are only
| picked from.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->roles = [];
    $role = fn (string $code) => $this->roles[$code] ??= Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->user = fn (string $code) => User::factory()->create(['role_id' => $role($code)->id]);

    $this->admin = ($this->user)('admin');
    $this->teacher = ($this->user)('teacher');
    $this->librarian = ($this->user)('librarian');

    app(ParentScope::class)->forget();
    app(ElibraryScope::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->lists = app(SmartClassSubjects::class);
});

// ------------------------------------------------------------- classes

it('adds, edits, re-orders, switches off and removes E-library classes', function () {
    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->assertSee('No class yet. Add the first one, like Class V.')
        ->call('addClass')->set('classForm.name', '  Class   V ')->call('saveClass')
        ->assertHasNoErrors()->assertSet('drawer', null)
        ->call('addClass')->set('classForm.name', 'Class VI')->call('saveClass');

    $five = ElibraryClass::query()->where('name', 'Class V')->firstOrFail();
    $six = ElibraryClass::query()->where('name', 'Class VI')->firstOrFail();
    expect($five->created_by)->toBe($this->admin->id)
        ->and($six->sort_order)->toBeGreaterThan($five->sort_order);

    // Nothing is picked for the person after adding.
    $page->assertSet('class', null);

    $page->call('moveClass', $six->id, -1);
    expect(ElibraryClass::query()->ordered()->pluck('name')->all())->toBe(['Class VI', 'Class V']);

    $page->call('editClass', $five->id)->assertSet('classForm.name', 'Class V')
        ->set('classForm.name', 'Class 5')->set('classForm.is_active', false)->call('saveClass')->assertHasNoErrors();
    expect($five->fresh()->name)->toBe('Class 5')->and($five->fresh()->is_active)->toBeFalse();
    $page->assertSee('Class 5');

    $page->call('editClass', $six->id)->assertSee('Remove')->call('removeClass', $six->id);
    expect(ElibraryClass::query()->find($six->id))->toBeNull()
        ->and(ElibraryClass::withTrashed()->find($six->id))->not->toBeNull();

    // The removed name can be used again.
    $page->call('addClass')->set('classForm.name', 'Class VI')->call('saveClass')->assertHasNoErrors();
});

it('needs a class name, and refuses a name already in the list', function () {
    ElibraryClass::factory()->create(['name' => 'Class V']);

    Livewire::actingAs($this->admin)->test(Manage::class)
        ->call('addClass')->set('classForm.name', '')->call('saveClass')
        ->assertHasErrors(['classForm.name' => 'required'])
        ->set('classForm.name', str_repeat('x', 101))->call('saveClass')
        ->assertHasErrors(['classForm.name' => 'max'])
        ->set('classForm.name', 'class v')->call('saveClass')
        ->assertHasErrors('classForm.name');

    expect(ElibraryClass::query()->count())->toBe(1);
});

it('does not remove a class while subjects are under it, and says how many', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    Subject::factory()->inClass($five)->count(2)->create();

    Livewire::actingAs($this->admin)->test(Manage::class)
        ->call('editClass', $five->id)
        ->assertSee('It has 2 books. Remove them first, then the class.')
        ->call('removeClass', $five->id)
        ->assertDispatched('toast');

    expect($five->fresh())->not->toBeNull();
    expect(fn () => $this->lists->removeClass($this->admin, $five))
        ->toThrow(DomainRefusal::class, 'Class V cannot be removed: it has 2 books. Remove the books first.');
});

// ------------------------------------------------------------ subjects

it('adds a subject inside the picked class; the same name may be in another class but not twice in one', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $six = ElibraryClass::factory()->create(['name' => 'Class VI']);

    $page = Livewire::actingAs($this->admin)->test(Manage::class)
        ->call('open', 'class', $five->id)
        ->assertSee('No book in this class yet. Add one, like Mathematics.')
        ->call('addSubject')
        ->set('subjectForm.name', 'Mathematics')->set('subjectForm.short_name', 'Maths')->set('subjectForm.colour', '#1f6feb')
        ->call('saveSubject')->assertHasNoErrors();

    $maths = Subject::query()->forClass($five->id)->firstOrFail();
    expect($maths->name)->toBe('Mathematics')
        ->and($maths->short_name)->toBe('Maths')
        ->and($maths->colour)->toBe('#1f6feb')
        ->and($maths->is_class_subject)->toBeTrue()
        ->and($maths->fresh()->is_class_subject)->toBeTrue();

    // Twice in class V: no.
    $page->call('addSubject')->set('subjectForm.name', 'mathematics')->call('saveSubject')
        ->assertHasErrors('subjectForm.name');

    // Class VI: its own Mathematics.
    $page->call('open', 'class', $six->id)->call('addSubject')->set('subjectForm.name', 'Mathematics')->call('saveSubject')->assertHasNoErrors();
    expect(Subject::query()->where('name', 'Mathematics')->pluck('sc_class_id')->sort()->values()->all())->toBe([$five->id, $six->id]);

    // A bad colour.
    $page->call('addSubject')->set('subjectForm.name', 'Science')->set('subjectForm.colour', 'red')->call('saveSubject')
        ->assertHasErrors('subjectForm.colour');
});

it('needs a class for a class subject - a class removed in the meantime is refused', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $five->delete();

    expect(fn () => $this->lists->saveSubject($this->admin, $five->id, ['name' => 'Mathematics']))
        ->toThrow(DomainRefusal::class, 'This class is not there any more');
});

it('edits, re-orders, switches off and removes subjects within their class; the class stays', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $six = ElibraryClass::factory()->create(['name' => 'Class VI']);
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics', 'sort_order' => 1]);
    $english = Subject::factory()->inClass($five)->create(['name' => 'English', 'sort_order' => 2]);
    $other = Subject::factory()->inClass($six)->create(['name' => 'Hindi', 'sort_order' => 1]);

    $page = Livewire::actingAs($this->admin)->test(Manage::class)->call('open', 'class', $five->id);

    $page->call('moveSubject', $english->id, -1);
    expect(Subject::query()->forClass($five->id)->ordered()->pluck('name')->all())->toBe(['English', 'Mathematics'])
        ->and($other->fresh()->sort_order)->toBe(1);

    $page->call('editSubject', $maths->id)->set('subjectForm.name', 'Maths')->set('subjectForm.is_active', false)->call('saveSubject')->assertHasNoErrors();
    expect($maths->fresh()->only(['name', 'is_active', 'sc_class_id']))->toBe(['name' => 'Maths', 'is_active' => false, 'sc_class_id' => $five->id]);

    // Something under it: the drawer says what, and the service refuses.
    Chapter::factory()->create(['subject_id' => $maths->id]);
    Document::factory()->create(['subject_id' => $maths->id]);
    $page->call('editSubject', $maths->id)->assertSee('Under it: 1 chapter and 1 PDF. Remove them first, then the book.')
        ->call('removeSubject', $maths->id)->assertDispatched('toast');
    expect($maths->fresh())->not->toBeNull();

    $page->call('removeSubject', $english->id);
    expect(Subject::query()->find($english->id))->toBeNull()->and(Subject::withTrashed()->find($english->id))->not->toBeNull();
});

it('adds general subjects on the General subjects tab - no class anywhere', function () {
    Subject::factory()->inClass(ElibraryClass::factory()->create())->create(['name' => 'Novel']);

    Livewire::actingAs($this->admin)->test(Manage::class)
        ->set('tab', 'general')
        ->assertDontSee('New class')
        ->assertSee('No general book yet. Add one, like Novel or Story book.')
        ->call('addSubject')->set('subjectForm.name', 'Novel')->call('saveSubject')->assertHasNoErrors()
        ->call('addSubject')->set('subjectForm.name', 'Novel')->call('saveSubject')->assertHasErrors('subjectForm.name');

    $novel = Subject::query()->general()->where('name', 'Novel')->firstOrFail();
    expect($novel->sc_class_id)->toBeNull()->and($novel->fresh()->is_class_subject)->toBeFalse();
});

it('keeps a subject on its own tab: a general subject cannot be edited from Class subjects', function () {
    $novel = Subject::factory()->general()->create(['name' => 'Novel']);

    Livewire::actingAs($this->admin)->test(Manage::class)->call('editSubject', $novel->id)->assertNotFound();
});

// ---------------------------------------------------------------- who

it('lets only smartclass.subjects change classes and subjects - on the page and in the service', function () {
    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);

    // The teacher opens the folders but has no New class, New subject, Edit or arrows.
    Livewire::actingAs($this->teacher)->test(Manage::class)
        ->assertSee('Class V')->assertDontSee('New class')->assertDontSeeHtml('editClass(')
        ->call('open', 'class', $five->id)->assertSee('Mathematics')->assertDontSee('New book')->assertDontSeeHtml('moveSubject(')
        ->call('open', 'subject', $maths->id)->assertSee('New chapter');

    Livewire::actingAs($this->teacher)->test(Manage::class)->call('addClass')->assertForbidden();
    Livewire::actingAs($this->teacher)->test(Manage::class)->call('removeClass', $five->id)->assertForbidden();
    Livewire::actingAs($this->teacher)->test(Manage::class)->call('open', 'class', $five->id)->call('editSubject', $maths->id)->assertForbidden();
    expect(fn () => $this->lists->saveClass($this->teacher, ['name' => 'Class IX']))->toThrow(HttpException::class);
    expect(fn () => $this->lists->removeSubject($this->teacher, $maths))->toThrow(HttpException::class);
    expect(ElibraryClass::query()->count())->toBe(1)->and($maths->fresh())->not->toBeNull();
});

it('opens Manage E-library with smartclass.subjects alone - classes and subjects only, no chapters', function () {
    $clerkRole = Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Clerk', 'scope' => 'staff']);
    app(PermissionService::class)->set($clerkRole, 'smartclass.subjects', true, $this->admin);
    app(RoleAbilities::class)->forget();
    $clerk = User::factory()->create(['role_id' => $clerkRole->id]);

    $five = ElibraryClass::factory()->create(['name' => 'Class V']);
    $maths = Subject::factory()->inClass($five)->create(['name' => 'Mathematics']);
    Chapter::factory()->create(['subject_id' => $maths->id, 'name' => 'Fractions']);

    $this->actingAs($clerk)->get(route('smartclass.elibrary.manage'))->assertOk();

    // Both tabs (classes and general subjects are both theirs), but no chapter step.
    Livewire::actingAs($clerk)->test(Manage::class)
        ->assertSee('Class books')->assertSee('General books')->assertSee('New class')
        ->call('open', 'class', $five->id)->call('open', 'subject', $maths->id)
        ->assertSet('subject', $maths->id)
        ->assertDontSee('Fractions')
        ->assertSee('Chapters, topics and PDFs need the tick for managing this kind of book.');
});
