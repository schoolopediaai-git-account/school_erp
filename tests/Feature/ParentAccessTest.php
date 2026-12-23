<?php

use App\Livewire\Attendance\StudentAttendance;
use App\Livewire\Dashboard;
use App\Livewire\ParentList;
use App\Livewire\Parents\LoginAccess;
use App\Livewire\Settings\Permissions;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| A parent's login (Parents -> Login access): one per parent, and whatever
| pages the parent role is given, only their own children on them.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->eight->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);

    $child = fn (SchoolClass $class, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $class->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh@example.com',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    // Two brothers in different classes, and a child of another family in
    // the elder brother's class.
    $this->tushar = $child($this->six);
    $this->tamal = $child($this->eight, ['first_name' => 'Tamal', 'sibling_ids' => [$this->tushar->id]]);
    $this->ravi = $child($this->six, ['first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Amit Sen', 'father_mobile' => '9830000000',
        'father_email' => 'amit@example.com', 'mother_name' => 'Rita Sen', 'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000']);

    $this->family = $this->tushar->fresh()->family;
    $this->father = $this->family->father;
    $this->mother = $this->family->mother;
});

/** Give the Das father a login through the page, and return it. */
function giveFatherLogin(): User
{
    Livewire::actingAs(test()->admin)
        ->test(LoginAccess::class, ['family' => test()->family])
        ->call('pickParent', test()->father->id)
        ->set('form.password', 'school-gate-26')
        ->call('create')
        ->assertHasNoErrors();

    return test()->father->fresh()->user;
}

// ------------------------------------------------------------ the page

it('offers "Login access" on the parents list to whoever may manage parent logins', function () {
    Livewire::actingAs($this->admin)->test(ParentList::class)
        ->assertSee('Login access')
        ->assertSee(route('parents.login', $this->family), false);

    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);
    $this->actingAs($clerk)->get(route('parents.login', $this->family))->assertForbidden();
    $this->actingAs($this->admin)->get(route('parents.login', $this->family))->assertOk()->assertSee('Subodh Das')->assertSee('Ranu Das');
});

it('gives the father a login with the parent role, his email filled in', function () {
    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->father->id)
        ->assertSet('form.email', 'subodh@example.com')
        ->set('form.password', 'school-gate-26')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSee('school-gate-26');

    $user = $this->father->fresh()->user;

    expect($user->role->code)->toBe('parent')
        ->and($user->name)->toBe('Subodh Das')
        ->and(Hash::check('school-gate-26', $user->password))->toBeTrue()
        ->and($this->mother->fresh()->user_id)->toBeNull();
});

it('starts a parent on the staff’s shared first password, to be changed at the first sign-in', function () {
    $default = DefaultPassword::value();

    $page = Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->father->id)
        ->assertSet('form.password', $default)
        ->call('create')
        ->assertHasNoErrors();

    $user = $this->father->fresh()->user;

    expect(Hash::check($default, $user->password))->toBeTrue()
        ->and($user->mustChangePassword())->toBeTrue();

    // A reset starts from it too.
    $page->call('openReset')->assertSet('newPassword', $default);

    // A password the office types instead is theirs to keep.
    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->mother->id)
        ->set('form.email', 'ranu@example.com')
        ->set('form.password', 'school-gate-27')
        ->call('create');

    expect($this->mother->fresh()->user->mustChangePassword())->toBeFalse();
});

it('keeps the mother’s login separate from the father’s, and removes one without the other', function () {
    giveFatherLogin();

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->mother->id)
        ->assertSee('Give a login')
        ->set('form.email', 'ranu@example.com')
        ->set('form.password', 'school-gate-27')
        ->call('create')
        ->assertHasNoErrors();

    $fatherLogin = $this->father->fresh()->user_id;

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->mother->id)
        ->set('confirmingRevoke', true)
        ->call('revoke');

    expect($this->mother->fresh()->user_id)->toBeNull()
        ->and(Guardian::find($this->mother->id))->not->toBeNull()
        ->and($this->father->fresh()->user_id)->toBe($fatherLogin);
});

it('blocks a parent’s login from the same page as staff', function () {
    $login = giveFatherLogin();

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->father->id)
        ->set('blocking', true)
        ->call('block')
        ->assertSee('Blocked');

    expect($login->fresh()->isBlocked())->toBeTrue();
});

it('will not open a parent of another family on this family’s page', function () {
    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->ravi->fresh()->family->father->id)
        ->assertStatus(404);
});

// ------------------------------------------------------ what a parent sees

it('shows a parent only their own children, in every class they are in', function () {
    $login = giveFatherLogin();

    Livewire::actingAs($login)->test(StudentList::class)
        ->assertSee('Tushar')->assertSee('Tamal')->assertDontSee('Ravi')
        ->assertSee('Your children.')
        ->assertDontSee('New admission');

    $this->actingAs($login)->get(route('students.edit', $this->ravi))->assertForbidden();
});

it('shows a parent no Edit or Delete for their children unless the school gives it', function () {
    $login = giveFatherLogin();

    Livewire::actingAs($login)->test(StudentList::class)
        ->assertSee('Tushar')
        ->assertDontSee(route('students.edit', $this->tushar), false)
        ->assertDontSee('Edit record');

    $this->actingAs($login)->get(route('students.edit', $this->tushar))->assertForbidden();

    // Given Edit, the menu offers it and the form opens - for their own child.
    UserAbility::create(['user_id' => $login->id, 'ability' => 'students.view:edit', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($login->fresh())->test(StudentList::class)
        ->assertSee(route('students.edit', $this->tushar), false);
    $this->actingAs($login->fresh())->get(route('students.edit', $this->tushar))->assertOk();
});

it('never lets a parent remove their child from the register', function () {
    $login = giveFatherLogin();

    // The parent role has View only, so Delete is refused before anything runs.
    Livewire::actingAs($login)->test(StudentList::class)
        ->set('confirmingId', $this->tushar->id)
        ->call('delete')
        ->assertDispatched('toast', variant: 'error');

    expect($this->tushar->fresh())->not->toBeNull();

    // And even given Delete, a parent never removes their own child.
    UserAbility::create(['user_id' => $login->id, 'ability' => 'students.view:delete', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    Livewire::actingAs($login->fresh())->test(StudentList::class)
        ->set('confirmingId', $this->tushar->id)
        ->call('delete')
        ->assertForbidden();
});

it('never gives a parent a whole class, even on a page the school opens to them', function () {
    $login = giveFatherLogin();
    $role = Role::where('code', 'parent')->first();
    app(PermissionService::class)->set($role, 'attendance.mark', true, $this->admin);

    Livewire::actingAs($login)->test(StudentAttendance::class)
        ->assertViewHas('classOptions', [])
        ->set('classId', $this->six->id)
        ->set('sectionId', $this->a->id)
        ->assertViewHas('class', null)
        ->assertDontSee('Ravi');
});

it('gives a parent their own dashboard: their children, not the school’s figures', function () {
    $login = giveFatherLogin();

    Livewire::actingAs($login)->test(Dashboard::class)
        ->assertViewIs('livewire.dashboard-family')
        ->assertSee('Tushar Das')->assertSee('Tamal Das')->assertDontSee('Ravi')
        ->assertDontSee('Staff attendance');
});

it('holds the same rule over the API', function () {
    $login = giveFatherLogin();
    Sanctum::actingAs($login, ['students.view']);

    $names = collect($this->getJson('/api/v1/students')->assertOk()->json('data'))->pluck('name.full')->join(' ');
    expect($names)->toContain('Tushar')->toContain('Tamal')->not->toContain('Ravi');

    $this->getJson('/api/v1/students/'.$this->ravi->id)->assertForbidden();
    $this->getJson('/api/v1/students/'.$this->tamal->id)->assertOk();
});

it('reads a member of staff who is also a parent here as staff', function () {
    $login = giveFatherLogin();
    Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $login->id]);
    app(TeachingScope::class)->forget();

    // Staff, teaching nothing: nobody - not the parent's view of their sons.
    Livewire::actingAs($login->fresh())->test(StudentList::class)->assertDontSee('Tushar');
});

it('lets the school choose the parent role’s pages on Settings → Permissions', function () {
    $parent = Role::where('code', 'parent')->first();

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $parent->id)
        ->assertSet('roleId', $parent->id)
        ->assertSee('Parent / guardian');
});
