<?php

use App\Livewire\Parents\LoginAccess;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Livewire;

/*
| Students list -> Quick edit: the row's own details (number, name, birth
| date, RTE, class, section, board, roll, father) changed in a side panel,
| without the full form. Only for whoever is given Quick edit, never a parent,
| and only for a student this person can see (owner, 2026-10-10).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);
    $this->six->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    $this->seven->sections()->attach($this->c->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    // A second board on offer, so moving a student between boards is real.
    $this->school->boards()->attach(app(LookupCatalogue::class)->find('board', 'ICSE'));
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $admit = fn (array $o) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'roll_no' => '4',
        'board_code' => 'CBSE',
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@example.com',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_address' => 'Ramdashati', 'permanent_city' => 'Kolkata', 'permanent_district' => 'South 24 PGNS.',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700024',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $o), $this->admin->id);

    $this->tushar = $admit([]);
    $this->kabir = $admit([
        'first_name' => 'Kabir', 'last_name' => 'Rao', 'section_id' => $this->b->id, 'roll_no' => '7',
        'father_name' => 'Ajay Rao', 'father_mobile' => '9804349070', 'father_email' => 'ajay@example.com', 'mother_name' => 'Rina Rao', 'mother_mobile' => '9804349071',
        'emergency_name' => 'Ajay Rao', 'emergency_mobile' => '9804349070',
    ]);
});

it('offers Quick edit on each row to whoever may edit students', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertViewHas('canQuickEdit', true)
        ->assertSee('Quick edit')
        ->assertSee('openQuickEdit('.$this->tushar->id.')', false);
});

it('does not offer Quick edit to a role without Edit on Students', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    Livewire::actingAs($teacher)->test(StudentList::class)
        ->assertSee('Tushar')
        ->assertViewHas('canQuickEdit', false)
        ->assertDontSee('Quick edit')
        // Pressed from the browser console anyway: refused, nothing opens.
        ->call('openQuickEdit', $this->tushar->id)
        ->assertDispatched('toast', variant: 'error')
        ->assertSet('quickEditingId', null);
});

it('never offers Quick edit to a parent, even one given Edit', function () {
    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->tushar->fresh()->family])
        ->call('pickParent', $this->tushar->fresh()->family->father->id)
        ->set('form.password', 'school-gate-26')
        ->call('create')
        ->assertHasNoErrors();
    $login = $this->tushar->fresh()->family->father->user;

    UserAbility::create(['user_id' => $login->id, 'ability' => 'students.view:quick-edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($login->fresh())->test(StudentList::class)
        ->assertSee('Tushar')
        ->assertViewHas('canQuickEdit', false)
        ->assertDontSee('Quick edit')
        ->call('openQuickEdit', $this->tushar->id)
        ->assertForbidden();
});

it('fills the panel with the student’s own details', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->assertSet('quickEditingId', $this->tushar->id)
        ->assertSet('quick.admission_no', $this->tushar->admission_no)
        ->assertSet('quick.first_name', 'Tushar')
        ->assertSet('quick.last_name', 'Das')
        ->assertSet('quick.dob', '2016-06-11')
        ->assertSet('quick.is_rte', false)
        ->assertSet('quick.board_code', 'CBSE')
        ->assertSet('quick.school_class_id', $this->six->id)
        ->assertSet('quick.section_id', $this->a->id)
        ->assertSet('quick.roll_no', '4')
        ->assertSet('quick.father_name', 'Subodh Das')
        ->assertSet('quick.father_mobile', '9804349062')
        ->assertSet('quick.mother_name', 'Ranu Das')
        ->assertSet('quick.mother_mobile', '9804349063')
        ->assertViewHas('quickSections', [$this->a->id => 'A', $this->b->id => 'B'])
        ->assertViewHas('quickBoards', fn (array $boards) => array_keys($boards) === ['CBSE', 'ICSE'])
        ->assertSee('Quick edit - Tushar Das')
        ->assertSee('Changing a parent here changes them for every brother and sister.')
        ->assertSee(route('students.edit', $this->tushar), false);
});

it('saves the quick details and the list shows them', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.admission_no', 'SPH-0999')
        ->set('quick.first_name', 'Tusharkanti')
        ->set('quick.middle_name', 'Kumar')
        ->set('quick.dob', '2016-07-01')
        ->set('quick.is_rte', true)
        ->set('quick.board_code', 'ICSE')
        ->set('quick.school_class_id', $this->seven->id)
        ->set('quick.section_id', $this->c->id)
        ->set('quick.roll_no', '12')
        ->set('quick.father_name', 'Subodh Kumar Das')
        ->set('quick.father_mobile', '9830012345')
        ->set('quick.mother_name', 'Ranu Rani Das')
        ->set('quick.mother_mobile', '9830054321')
        ->call('saveQuickEdit')
        ->assertHasNoErrors()
        ->assertDispatched('toast', message: 'Saved Tusharkanti Kumar Das.')
        ->assertSet('quickEditingId', null)
        ->assertSee('SPH-0999')
        ->assertSee('Tusharkanti Kumar Das')
        ->assertSee('Subodh Kumar Das')
        ->assertSee('9830012345');

    $student = $this->tushar->fresh(['currentEnrollment', 'father', 'mother']);
    expect($student->admission_no)->toBe('SPH-0999')
        ->and($student->first_name)->toBe('Tusharkanti')
        ->and($student->middle_name)->toBe('Kumar')
        ->and($student->dob->toDateString())->toBe('2016-07-01')
        ->and((bool) $student->is_rte)->toBeTrue()
        ->and($student->board_code)->toBe('ICSE')
        ->and($student->currentEnrollment->school_class_id)->toBe($this->seven->id)
        ->and($student->currentEnrollment->section_id)->toBe($this->c->id)
        ->and((string) $student->currentEnrollment->roll_no)->toBe('12')
        ->and($student->father->name)->toBe('Subodh Kumar Das')
        ->and($student->father->mobile)->toBe('9830012345')
        ->and($student->mother->name)->toBe('Ranu Rani Das')
        ->and($student->mother->mobile)->toBe('9830054321');
});

it('shows a bad mother mobile under its field and saves nothing', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.mother_mobile', '12345')
        ->call('saveQuickEdit')
        ->assertHasErrors(['quick.mother_mobile']);

    expect($this->tushar->fresh()->mother->mobile)->toBe('9804349063');
});

it('clears the section when the class changes', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.school_class_id', $this->seven->id)
        ->assertSet('quick.section_id', null)
        ->assertViewHas('quickSections', [$this->c->id => 'C']);
});

it('shows a bad mobile number under the field and saves nothing', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.father_mobile', '1234567890')
        ->call('saveQuickEdit')
        ->assertHasErrors(['quick.father_mobile'])
        ->assertSet('quickEditingId', $this->tushar->id)
        ->assertSee('An Indian mobile number starts with 6, 7, 8 or 9.');

    expect($this->tushar->fresh()->father->mobile)->toBe('9804349062');
});

it('shows a number another student holds under Admission no', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.admission_no', $this->kabir->admission_no)
        ->call('saveQuickEdit')
        ->assertHasErrors(['quick.admission_no'])
        ->assertSee('Another student already has admission number '.$this->kabir->admission_no.'.');

    expect($this->tushar->fresh()->admission_no)->not->toBe($this->kabir->admission_no);
});

it('needs the name and the date of birth', function () {
    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.first_name', '')
        ->set('quick.dob', '')
        ->call('saveQuickEdit')
        ->assertHasErrors(['quick.first_name', 'quick.dob']);
});

it('is its own tick: Quick edit without Edit, and Edit without Quick edit', function () {
    $quickOnly = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    UserAbility::create(['user_id' => $quickOnly->id, 'ability' => 'students.view:quick-edit', 'granted' => true]);
    $editOnly = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    UserAbility::create(['user_id' => $editOnly->id, 'ability' => 'students.view:edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($quickOnly)->test(StudentList::class)
        ->assertViewHas('canQuickEdit', true)
        ->call('openQuickEdit', $this->tushar->id)
        ->assertSet('quickEditingId', $this->tushar->id)
        ->assertDontSee('Open full form');
    $this->actingAs($quickOnly)->get(route('students.edit', $this->tushar))->assertForbidden();

    Livewire::actingAs($editOnly)->test(StudentList::class)
        ->assertViewHas('canQuickEdit', false)
        ->call('openQuickEdit', $this->tushar->id)
        ->assertSet('quickEditingId', null)
        ->assertDispatched('toast');
    $this->actingAs($editOnly)->get(route('students.edit', $this->tushar))->assertOk();
});

it('is offered on both permission screens, from the one list', function () {
    $students = collect(Abilities::catalogue())->flatten(1)->firstWhere('ability', 'students.view');

    expect(array_column($students['actions'], 'label'))->toContain('Quick edit')
        ->and(array_column($students['actions'], 'ability'))->toContain('students.view:quick-edit');
});

it('keeps a teacher to the students of her own classes', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    UserAbility::create(['user_id' => $teacher->id, 'ability' => 'students.view:quick-edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    // Kabir is in VI B: not hers - not found, and the panel never opens.
    $list = Livewire::actingAs($teacher)->test(StudentList::class)->assertDontSee('Kabir');
    expect(fn () => $list->call('openQuickEdit', $this->kabir->id))->toThrow(ModelNotFoundException::class);

    // Her own student she may edit - but not move to a class she does not teach.
    Livewire::actingAs($teacher)->test(StudentList::class)
        ->assertSee('Quick edit')
        ->call('openQuickEdit', $this->tushar->id)
        ->set('quick.school_class_id', $this->seven->id)
        ->call('saveQuickEdit')
        ->assertHasErrors(['quick.school_class_id']);

    expect($this->tushar->fresh()->currentEnrollment->school_class_id)->toBe($this->six->id);
    expect(Student::query()->find($this->kabir->id)->first_name)->toBe('Kabir');
});
