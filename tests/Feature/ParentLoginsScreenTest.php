<?php

use App\Livewire\ParentList;
use App\Livewire\Parents\ParentLogins;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\StudentService;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
| Parents -> Parent logins, the screen: every parent's login on one page, the
| filters in the address bar, ticking, the confirm dialog, the result panel and
| the export. The rules themselves are ParentLoginBulkService's
| (ParentLoginsBulkTest); this checks the page drives them.
*/

function parentLoginsRoleId(string $code): int
{
    return (int) Role::query()->where('code', $code)->value('id');
}

function parentLoginsPage(User $as)
{
    return Livewire::actingAs($as)->test(ParentLogins::class);
}

/** The guardian of a child's family with this relationship code. */
function parentLoginsGuardian(Student $child, string $relationship): Guardian
{
    return Guardian::query()
        ->where('family_id', $child->family_id)
        ->where('relationship_id', app(LookupCatalogue::class)->id('relationship', $relationship))
        ->firstOrFail();
}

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
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->seven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => parentLoginsRoleId('admin')]);

    $admit = fn (array $overrides) => app(StudentService::class)->admit(array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_email' => 'subodh.das@family.test',
        'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    // VI A: the Das family - the father has an email, the mother none.
    $this->tushar = $admit([]);
    // VI B: the Roy family, both with an email.
    $this->kabir = $admit([
        'first_name' => 'Kabir', 'last_name' => 'Roy', 'section_id' => $this->b->id,
        'father_name' => 'Anil Roy', 'father_mobile' => '9830011111', 'father_email' => 'anil.roy@family.test',
        'mother_name' => 'Mitali Roy', 'mother_email' => 'mitali.roy@family.test',
        'emergency_name' => 'Anil Roy', 'emergency_mobile' => '9830011111',
    ]);
    // VII A: the Sen family.
    $this->ravi = $admit([
        'first_name' => 'Ravi', 'last_name' => 'Sen', 'school_class_id' => $this->seven->id,
        'father_name' => 'Amit Sen', 'father_mobile' => '9830000000', 'father_email' => 'amit.sen@family.test',
        'mother_name' => 'Rita Sen',
        'emergency_name' => 'Amit Sen', 'emergency_mobile' => '9830000000',
    ]);

    $this->subodh = parentLoginsGuardian($this->tushar, 'FATHER');
    $this->ranu = parentLoginsGuardian($this->tushar, 'MOTHER');
    $this->anil = parentLoginsGuardian($this->kabir, 'FATHER');
    $this->amit = parentLoginsGuardian($this->ravi, 'FATHER');
});

it('opens for the admin, and is refused - page and route - to a role without Manage parent logins', function () {
    $clerk = User::factory()->create(['role_id' => parentLoginsRoleId('clerk')]);

    // The clerk may open Parents, but not the logins.
    $this->actingAs($clerk)->get(route('parents.index'))->assertOk();
    $this->actingAs($clerk)->get(route('parents.logins'))->assertForbidden();
    Livewire::actingAs($clerk)->test(ParentLogins::class)->assertForbidden();

    $this->actingAs($this->admin)->get(route('parents.logins'))
        ->assertOk()
        ->assertSee('Parent logins')
        ->assertSee('Subodh Das')
        ->assertSee('SPH-PAR-00001');
});

it('is on the menu for those who may open it, and only for them', function () {
    $link = 'href="'.route('parents.logins').'"';

    $this->actingAs($this->admin)->get(route('parents.index'))->assertOk()->assertSee($link, false);

    $clerk = User::factory()->create(['role_id' => parentLoginsRoleId('clerk')]);
    $this->actingAs($clerk)->get(route('parents.index'))->assertOk()->assertDontSee($link, false);
});

it('lists one row a parent with the children and their class, the login in words, and why there is none', function () {
    parentLoginsPage($this->admin)
        ->assertSee('Subodh Das')
        ->assertSee('Ranu Das')
        ->assertSee('Tushar Das')
        ->assertSee('subodh.das@family.test')
        ->assertSee('No login')
        ->assertSee('No email')
        ->assertSee("Needs an email on the parent's record.")
        ->assertSee(route('parents.login', [$this->tushar->family_id, 'parent' => $this->ranu->id]), false)
        ->assertViewHas('parents', fn ($parents) => $parents->total() === 6);
});

it('narrows the list by search, class and section, relationship and login status', function () {
    $total = fn (array $set) => tap(parentLoginsPage($this->admin), function ($page) use ($set) {
        foreach ($set as $key => $value) {
            $page->set($key, $value);
        }
    })->viewData('parents')->total();

    expect($total(['search' => 'Anil']))->toBe(1)
        ->and($total(['search' => '98300 00000']))->toBe(1)
        ->and($total(['search' => 'SPH-PAR-00001']))->toBe(2)
        ->and($total(['search' => 'Kabir']))->toBe(2)
        ->and($total(['class' => $this->six->id]))->toBe(4)
        ->and($total(['class' => $this->six->id, 'section' => $this->b->id]))->toBe(2)
        ->and($total(['relationship' => 'MOTHER']))->toBe(3)
        ->and($total(['class' => $this->seven->id, 'relationship' => 'FATHER']))->toBe(1)
        ->and($total(['status' => 'none']))->toBe(6)
        ->and($total(['status' => 'on']))->toBe(0);
});

it('keeps class and section as two choices: the section waits for a class and is cleared when it changes', function () {
    parentLoginsPage($this->admin)
        ->assertViewHas('sections', [])
        ->assertSee('Pick a class first')
        ->assertViewHas('relationships', fn (array $r) => isset($r['FATHER'], $r['MOTHER']))
        ->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A', $this->b->id => 'B'])
        ->set('section', $this->b->id)
        ->set('class', $this->seven->id)
        ->assertSet('section', null)
        ->assertViewHas('sections', [$this->a->id => 'A']);
});

it('asks before acting, makes logins, and names the parent it skipped and why', function () {
    $page = parentLoginsPage($this->admin)
        ->call('ask', 'make')
        ->assertSet('confirming', null);

    $page->set('selected', [$this->subodh->id, $this->ranu->id])
        ->call('ask', 'make')
        ->assertSet('confirming', 'make')
        ->assertSee('Make logins for 2 parents?')
        ->assertSee('Each parent with no login gets one.')
        ->call('run')
        ->assertSet('confirming', null)
        ->assertSet('result.done', 1)
        ->assertSet('result.skipped', 1)
        ->assertSet('selected', [])
        ->assertSee('1 login was made.')
        ->assertSee('Ranu Das')
        ->assertSee("Needs an email on the parent's record.");

    $login = $this->subodh->fresh()->user;

    expect($login)->not->toBeNull()
        ->and($login->email)->toBe('subodh.das@family.test')
        ->and($login->mustChangePassword())->toBeTrue()
        ->and(Hash::check(DefaultPassword::value(), $login->password))->toBeTrue()
        ->and($this->ranu->fresh()->user_id)->toBeNull();

    $page->call('closeResult')->assertSet('result', null);
});

it('turns logins off and on, and resets passwords, for everybody the filters leave', function () {
    parentLoginsPage($this->admin)
        ->set('class', $this->six->id)
        ->set('relationship', 'FATHER')
        ->call('selectAllMatching')
        ->assertSee('All 2 parents are selected')
        ->call('ask', 'make')->call('run')
        ->assertSet('result.done', 2);

    expect($this->amit->fresh()->user_id)->toBeNull();

    parentLoginsPage($this->admin)
        ->set('selected', [$this->subodh->id, $this->anil->id])
        ->call('ask', 'off')
        ->assertSee('Turn off 2 logins?')
        ->call('run')
        ->assertSet('result.done', 2)
        ->assertSee('Off');

    expect($this->subodh->fresh()->user->isBlocked())->toBeTrue()
        ->and($this->anil->fresh()->user->isBlocked())->toBeTrue();

    parentLoginsPage($this->admin)
        ->set('status', 'off')
        ->assertViewHas('parents', fn ($p) => $p->total() === 2)
        ->set('selected', [$this->subodh->id])
        ->call('ask', 'on')->call('run')
        ->assertSet('result.done', 1);

    expect($this->subodh->fresh()->user->isBlocked())->toBeFalse();

    // A parent who chose their own password is put back on the first one.
    $this->anil->fresh()->user->forceFill(['password' => Hash::make('Chosen#2026'), 'must_change_password' => false])->save();

    parentLoginsPage($this->admin)
        ->set('selected', [$this->anil->id])
        ->call('ask', 'reset')
        ->assertSee('Reset 1 password?')
        ->call('run')
        ->assertSet('result.done', 1)
        ->assertSee('1 password was reset.');

    $anil = $this->anil->fresh()->user;
    expect(Hash::check(DefaultPassword::value(), $anil->password))->toBeTrue()
        ->and($anil->mustChangePassword())->toBeTrue();
});

it('clears the ticks when a filter changes, so nobody is changed out of sight', function () {
    parentLoginsPage($this->admin)
        ->set('selected', [$this->subodh->id])
        ->call('selectAllMatching')
        ->set('search', 'Amit')
        ->assertSet('selected', [])
        ->assertSet('allMatching', false);
});

it('exports the parents the filters leave as a workbook', function () {
    parentLoginsPage($this->admin)
        ->assertSee('Export to Excel')
        ->set('class', $this->seven->id)
        ->call('export')
        ->assertFileDownloaded('parent-logins-'.now()->format('Y-m-d').'.xlsx');
});

it('shows a teacher only the parents of the classes they teach', function () {
    $teacher = User::factory()->create(['role_id' => parentLoginsRoleId('class_teacher')]);
    UserAbility::create(['user_id' => $teacher->id, 'ability' => 'parents.logins', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id]);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    parentLoginsPage($teacher)
        ->assertSee('Subodh Das')
        ->assertDontSee('Anil Roy')
        ->assertDontSee('Amit Sen')
        ->assertViewHas('parents', fn ($p) => $p->total() === 2)
        ->assertViewHas('classes', [$this->six->id => 'Class VI'])
        ->set('class', $this->six->id)
        ->assertViewHas('sections', [$this->a->id => 'A']);

    // Class VII in the address bar is not theirs: dropped, not obeyed.
    Livewire::actingAs($teacher)
        ->withQueryParams(['class' => $this->seven->id])
        ->test(ParentLogins::class)
        ->assertSet('class', null);

    // A parent of another class, ticked by id from the browser, is not reached.
    parentLoginsPage($teacher)
        ->set('selected', [$this->anil->id])
        ->call('ask', 'make')
        ->assertSet('confirming', null);

    expect($this->anil->fresh()->user_id)->toBeNull();
});

it('no longer exports logins from the Parents list, and links to Parent logins instead', function () {
    Livewire::actingAs($this->admin)
        ->test(ParentList::class)
        ->assertDontSee('Export logins to Excel')
        ->assertSee(route('parents.logins'), false);

    expect(method_exists(ParentList::class, 'exportLogins'))->toBeFalse();
});
