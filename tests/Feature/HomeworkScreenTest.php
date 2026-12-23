<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Homework\HomeworkList;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Homework;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\HomeworkService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The Homework screen (M06-01): a teacher sets homework to a section she
| teaches; a parent reads their own children's, and changes nothing. Every
| rule is HomeworkService's - these tests hold the screen to it.
|
| Saturday 26 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-26 10:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    foreach ([$this->six, $this->eight] as $class) {
        foreach ([$this->a, $this->b] as $section) {
            $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
        }
    }

    $this->maths = Subject::create([
        'school_id' => $this->school->id, 'code' => 'MATH', 'name' => 'Mathematics',
        'category' => 'SCHOLASTIC', 'modules' => ['homework'],
    ]);
    $this->maths->schoolClasses()->attach($this->six->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    // Asha is VI A's class teacher, and teaches nothing else. The teacher
    // role keeps homework's Add, Edit and Delete by default (everyday work).
    $teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    // Two brothers, VI A and VIII B, and a child of another family in VI B.
    $child = fn (SchoolClass $class, Section $section, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $section->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    $this->tushar = $child($this->six, $this->a);
    $this->tamal = $child($this->eight, $this->b, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->ravi = $child($this->six, $this->b, ['first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Amit Sen',
        'father_mobile' => '9830000000', 'mother_name' => 'Rita Sen', 'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);

    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => Role::where('code', 'parent')->value('id')]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);

    app(TeachingScope::class)->forget();

    // Homework written straight through the service, by the office.
    $this->set = fn (SchoolClass $class, Section $section, string $title, array $more = []) => app(HomeworkService::class)->save(
        $this->admin,
        ['school_class_id' => $class->id, 'section_id' => $section->id, 'title' => $title] + $more,
    );
});

// ------------------------------------------------------------ the page

it('opens for a teacher with the Assign button, and for a parent without it', function () {
    ($this->set)($this->six, $this->a, 'Chapter 4, exercise 2');

    $this->actingAs($this->teacher)->get(route('homework.index'))
        ->assertOk()
        ->assertSee('Assign homework')
        ->assertSee('Chapter 4, exercise 2');

    $this->actingAs($this->parent)->get(route('homework.index'))
        ->assertOk()
        ->assertDontSee('Assign homework')
        ->assertSee('Chapter 4, exercise 2');
});

it('refuses the page to a login without Homework', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'transport_incharge')->value('id')]);

    $this->actingAs($clerk)->get(route('homework.index'))->assertForbidden();
});

// ------------------------------------------------------------ assigning

it('lets a teacher assign homework to her section with a PDF and a link', function () {
    $screen = Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->call('compose')
        // Asha teaches one section of one class - picking the class leaves
        // the section empty; she picks it herself.
        ->set('form.school_class_id', $this->six->id)
        ->assertSet('form.section_id', null)
        ->set('form.section_id', $this->a->id)
        ->set('form.subject_id', $this->maths->id)
        ->set('form.title', 'Fractions worksheet')
        ->set('form.description', 'Questions 1 to 10.')
        ->set('form.due_on', '2026-09-28')
        ->set('form.link_url', 'youtube.com/watch?v=abc')
        ->set('attachment', UploadedFile::fake()->create('fractions.pdf', 120, 'application/pdf'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editingId', null)
        ->assertDispatched('toast');

    $homework = Homework::sole();

    expect($homework->school_class_id)->toBe($this->six->id)
        ->and($homework->section_id)->toBe($this->a->id)
        ->and($homework->subject_id)->toBe($this->maths->id)
        ->and($homework->assigned_on->toDateString())->toBe('2026-09-26')
        ->and($homework->due_on->toDateString())->toBe('2026-09-28')
        ->and($homework->link_url)->toBe('https://youtube.com/watch?v=abc')
        ->and($homework->attachment_name)->toBe('fractions.pdf')
        ->and($homework->created_by)->toBe($this->teacher->id);

    Storage::disk($homework->attachment_disk)->assertExists($homework->attachment_path);

    // The list shows it, with the file behind a signed address - not a path.
    $screen->assertSee('Fractions worksheet')
        ->assertSee('PDF')
        ->assertSee('homework-files/'.$homework->id, false)
        ->assertSee('signature=', false)
        ->assertDontSee($homework->attachment_path, false);
});

it('refuses a section the teacher does not teach, beside the Section field', function () {
    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->call('compose')
        ->set('form.school_class_id', $this->six->id)
        ->set('form.section_id', $this->b->id)
        ->set('form.title', 'Not hers to set')
        ->call('save')
        ->assertHasErrors(['form.section_id'])
        ->assertSet('editingId', 0);

    expect(Homework::count())->toBe(0);
});

it('offers a teacher only the classes and sections she teaches', function () {
    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->assertViewHas('classes', [$this->six->id => 'Class VI'])
        ->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A'])
        ->assertViewHas('subjects', [$this->maths->id => $this->maths->fullLabel()]);
});

it('refuses a Word file that is not one, and a file over 10 MB', function () {
    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->call('compose')
        ->set('attachment', UploadedFile::fake()->create('photo.jpg', 50, 'image/jpeg'))
        ->assertHasErrors(['attachment'])
        ->set('attachment', UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf'))
        ->assertHasErrors(['attachment']);
});

it('hides Assign from a teacher without Add, and refuses the method too', function () {
    UserAbility::create(['user_id' => $this->teacher->id, 'ability' => 'homework.view:add', 'granted' => false]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->assertDontSee('Assign homework')
        ->call('compose')
        ->assertSet('editingId', null)
        ->assertDispatched('toast', variant: 'error');

    // Nor can the form be saved by setting it open from the browser.
    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->set('editingId', 0)
        ->set('form', ['school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Sneaked in'])
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect(Homework::count())->toBe(0);
});

it('changes homework and takes its file off', function () {
    $homework = app(HomeworkService::class)->save($this->teacher, [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'title' => 'Draft title',
    ], UploadedFile::fake()->create('old.pdf', 20, 'application/pdf'));

    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->call('edit', $homework->id)
        ->assertSet('form.title', 'Draft title')
        ->assertSee('old.pdf')
        ->set('form.title', 'Final title')
        ->call('toggleRemoveAttachment')
        ->call('save')
        ->assertHasNoErrors();

    $homework->refresh();

    expect($homework->title)->toBe('Final title')
        ->and($homework->hasAttachment())->toBeFalse();
});

// ------------------------------------------------------------ removing

it('removes homework as a soft delete, after naming it', function () {
    $homework = ($this->set)($this->six, $this->a, 'Chapter 4, exercise 2');

    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->call('confirmRemove', $homework->id)
        ->assertSee('Remove this homework?')
        ->assertSee('Chapter 4, exercise 2')
        ->call('remove')
        ->assertSet('confirmingId', null)
        ->assertDispatched('toast', variant: 'success')
        ->assertDontSee('Chapter 4, exercise 2');

    expect(Homework::find($homework->id))->toBeNull()
        ->and(Homework::withTrashed()->find($homework->id)?->trashed())->toBeTrue();
});

it('will not let a teacher remove homework of a section she does not teach', function () {
    $homework = ($this->set)($this->six, $this->b, 'Section B only');

    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->set('confirmingId', $homework->id)
        ->call('remove');

    expect(Homework::find($homework->id))->not->toBeNull();
});

// ------------------------------------------------------------ parents

it('shows a parent only their own children’s homework, and no actions', function () {
    ($this->set)($this->six, $this->a, 'For Tushar’s section');
    ($this->set)($this->eight, $this->b, 'For Tamal’s section');
    ($this->set)($this->six, $this->b, 'For Ravi’s section');

    $screen = Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->assertSee('For Tushar’s section')
        ->assertSee('For Tamal’s section')
        ->assertDontSee('For Ravi’s section')
        ->assertDontSee('Assign homework')
        ->assertDontSee('Remove')
        ->assertSee('All children')
        ->assertSee('Tamal Das');

    // The child switcher narrows to one child.
    $screen->set('student', $this->tamal->id)
        ->assertSee('For Tamal’s section')
        ->assertDontSee('For Tushar’s section');

    // Another family's child cannot be switched to.
    $screen->set('student', $this->ravi->id)->assertDontSee('For Ravi’s section');
});

it('refuses every write to a parent, whatever is sent', function () {
    $homework = ($this->set)($this->six, $this->a, 'For Tushar’s section');

    Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->call('compose')
        ->assertSet('editingId', null)
        ->call('edit', $homework->id)
        ->assertSet('editingId', null)
        ->set('confirmingId', $homework->id)
        ->call('remove');

    expect(Homework::find($homework->id))->not->toBeNull();
});

it('lets a parent open a homework to read it', function () {
    $homework = ($this->set)($this->six, $this->a, 'Read chapter 5', ['description' => 'Pages 40 to 44.']);
    $other = ($this->set)($this->six, $this->b, 'Not theirs', ['description' => 'Secret']);

    Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->call('view', $homework->id)
        ->assertSee('Pages 40 to 44.')
        ->assertDontSee('Edit')
        ->call('view', $other->id)
        ->assertDontSee('Secret');
});

// ------------------------------------------------------------ filters

it('filters by class and by section, as two separate filters', function () {
    ($this->set)($this->six, $this->a, 'Six A work');
    ($this->set)($this->six, $this->b, 'Six B work');
    ($this->set)($this->eight, $this->a, 'Eight A work');

    $screen = Livewire::actingAs($this->admin)->test(HomeworkList::class)
        ->assertViewHas('sections', [])
        ->assertSee('Six A work')->assertSee('Six B work')->assertSee('Eight A work');

    // A class alone: every section of it.
    $screen->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertSee('Six A work')->assertSee('Six B work')->assertDontSee('Eight A work');

    // Then one section of it.
    $screen->set('section', $this->b->id)
        ->assertDontSee('Six A work')->assertSee('Six B work');

    // Another class empties the section, even one that also runs it.
    $screen->set('class', $this->eight->id)->assertSet('section', null);
    $screen->set('section', $this->a->id)->assertSee('Eight A work');
});

it('narrows by subject and by title', function () {
    ($this->set)($this->six, $this->a, 'Fractions', ['subject_id' => $this->maths->id]);
    ($this->set)($this->six, $this->a, 'Poem recital');

    Livewire::actingAs($this->admin)->test(HomeworkList::class)
        ->set('subject', $this->maths->id)
        ->assertSee('Fractions')->assertDontSee('Poem recital')
        ->set('subject', null)
        ->set('search', 'poem')
        ->assertSee('Poem recital')->assertDontSee('Fractions');
});

it('says what to do when there is no homework yet', function () {
    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->assertSee('No homework set yet. Assign the first one to a class you teach.');

    Livewire::actingAs($this->parent)->test(HomeworkList::class)
        ->assertSee('No homework has been set for your children yet.');
});

// ------------------------------------------------------------ the session

it('keeps the homework days inside the session, and refuses a closed session', function () {
    // Session rule (owner, 2026-12-06).
    expect(fn () => ($this->set)($this->six, $this->a, 'Before the year', ['assigned_on' => '2026-03-20']))
        ->toThrow(DomainRefusal::class, 'Pick a day inside 2026-27');
    expect(fn () => ($this->set)($this->six, $this->a, 'Due after the year', ['assigned_on' => '2027-03-30', 'due_on' => '2027-04-05']))
        ->toThrow(DomainRefusal::class, 'Pick a day inside 2026-27');

    $this->session->update(['is_locked' => true]);

    expect(fn () => ($this->set)($this->six, $this->a, 'Closed year'))
        ->toThrow(DomainRefusal::class, 'closed');
    expect(Homework::count())->toBe(0);
});

it('starts a new homework on the session’s last day once the picked session is over', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31',
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(HomeworkList::class)
        ->call('compose')
        ->assertSet('form.assigned_on', '2026-03-31');

    app(SchoolContext::class)->forget();
    Livewire::actingAs($this->teacher)->test(HomeworkList::class)
        ->call('compose')
        ->assertSet('form.assigned_on', '2026-09-26');
});
