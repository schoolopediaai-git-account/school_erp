<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Parents\LoginAccess;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\GuardianLoginService;
use App\Services\ParentLoginBulkService;
use App\Services\StaffLoginService;
use App\Support\Access\Abilities;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Access\ViewAs;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
| Staff / Parent view on the phone app (X-View: parent).
|
| Asha teaches VI A (class teacher) and is also the mother of Riya (VI A) and
| Arjun (VII A). Kabir sits beside Riya in VI A and is another family's
| child: Asha the teacher sees him, Asha the parent must not. Bikram is a
| teacher with no child here; Subodh is a plain parent of another family.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-16 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $this->family = Family::create(['school_id' => $this->school->id]);
    $otherFamily = Family::create(['school_id' => $this->school->id]);
    $enrol = function (string $name, SchoolClass $class, int $roll, int $familyId) use ($a) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Das', 'family_id' => $familyId]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $a->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        return $student;
    };
    $this->riya = $enrol('Riya', $six, 7, $this->family->id);
    $this->arjun = $enrol('Arjun', $seven, 3, $this->family->id);
    $this->kabir = $enrol('Kabir', $six, 8, $otherFamily->id);

    $this->parentRole = Role::where('code', 'parent')->firstOrFail();
    $teacherRole = Role::where('code', 'teacher')->firstOrFail();

    $this->mother = Guardian::create(['school_id' => $this->school->id, 'family_id' => $this->family->id, 'name' => 'Asha Das', 'relationship' => 'MOTHER']);

    $this->subodh = User::factory()->create(['role_id' => $this->parentRole->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $otherFamily->id, 'name' => 'Subodh', 'user_id' => $this->subodh->id]);

    $makeStaff = function (string $first) use ($teacherRole) {
        $user = User::factory()->create(['role_id' => $teacherRole->id, 'email' => strtolower($first).'@school.test', 'name' => "{$first} Rao"]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Rao',
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $user->id,
        ]);

        return [$user, $staff];
    };
    [$this->asha, $this->ashaStaff] = $makeStaff('Asha');
    [$this->bikram] = $makeStaff('Bikram');

    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $six->id, 'section_id' => $a->id, 'staff_id' => $this->ashaStaff->id,
    ]);

    // A personal tick on Asha's staff login: the staff directory.
    UserAbility::create(['user_id' => $this->asha->id, 'ability' => 'staff.view', 'granted' => true]);

    forgetAccess();
});

function forgetAccess(): void
{
    app(TeachingScope::class)->forget();
    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();
    app('auth')->forgetGuards();
}

/** A real phone token, minted the way sign-in mints it. */
function phoneToken(User $user): string
{
    return $user->createToken('phone', Abilities::granted($user))->plainTextToken;
}

/** @return array<string, string> */
function appHeaders(string $token, ?string $view = null): array
{
    app('auth')->forgetGuards();

    return array_filter(['Authorization' => "Bearer {$token}", ViewAs::HEADER => $view]);
}

function linkAsha(): void
{
    app(GuardianLoginService::class)->linkStaff(test()->mother, test()->asha);
    forgetAccess();
}

// ------------------------------------------------------------------ linking

it('links a staff login to a parent without touching the login', function () {
    $password = $this->asha->password;

    linkAsha();

    expect($this->mother->fresh()->user_id)->toBe($this->asha->id)
        ->and(User::count())->toBe(3)
        ->and($this->asha->fresh()->password)->toBe($password)
        ->and($this->asha->fresh()->role_id)->toBe($this->ashaStaff->role_id)
        ->and(ViewAs::canSwitch($this->asha->fresh()))->toBeTrue()
        ->and(ViewAs::canSwitch($this->bikram))->toBeFalse()
        ->and(ViewAs::canSwitch($this->subodh))->toBeFalse();
});

it('refuses to link a login that is not staff, is blocked, or is already linked', function () {
    $logins = app(GuardianLoginService::class);
    $father = Guardian::create(['school_id' => $this->school->id, 'family_id' => $this->family->id, 'name' => 'Ravi Das', 'relationship' => 'FATHER']);

    expect(fn () => $logins->linkStaff($father, $this->subodh))->toThrow(DomainRefusal::class, 'Only a staff login can be linked to a parent.');

    $this->bikram->forceFill(['blocked_at' => now()])->save();
    expect(fn () => $logins->linkStaff($father, $this->bikram))->toThrow(DomainRefusal::class, 'This staff login is blocked.');

    $logins->linkStaff($this->mother, $this->asha);
    expect(fn () => $logins->linkStaff($father, $this->asha))->toThrow(DomainRefusal::class, 'already linked to Asha Das');

    // A parent who already has a login is not linked over it.
    $this->bikram->forceFill(['blocked_at' => null])->save();
    expect(fn () => $logins->linkStaff($this->mother, $this->bikram))->toThrow(DomainRefusal::class, 'already has a login');

    expect($father->fresh()->user_id)->toBeNull();
});

it('only unlinks a staff login when the parent’s login is removed, wherever it is removed from', function () {
    linkAsha();
    $token = phoneToken($this->asha);
    $password = $this->asha->fresh()->password;

    app(GuardianLoginService::class)->revoke($this->mother->fresh());

    $asha = $this->asha->fresh();
    expect($this->mother->fresh()->user_id)->toBeNull()
        ->and($asha)->not->toBeNull()
        ->and($asha->isBlocked())->toBeFalse()
        ->and($asha->password)->toBe($password)
        ->and($asha->tokens()->count())->toBe(1);

    // The staff phone still works, as staff only now.
    forgetAccess();
    $this->getJson('/api/v1/auth/me', appHeaders($token, 'parent'))
        ->assertOk()->assertJsonPath('data.view', 'staff')->assertJsonPath('data.can_switch', false);
});

it('never changes a linked staff login from the parent pages or lists', function () {
    linkAsha();
    $logins = app(GuardianLoginService::class);

    expect(fn () => $logins->update($this->mother->fresh(), 'new@example.com'))->toThrow(DomainRefusal::class, 'This is a staff login.');

    $bulk = app(ParentLoginBulkService::class);
    $result = $bulk->apply(ParentLoginBulkService::TURN_OFF, Guardian::query()->whereKey($this->mother->id), $this->subodh);

    expect($result['done'])->toBe(0)
        ->and($result['skips'][0]['reason'])->toContain('This is a staff login.')
        ->and($this->asha->fresh()->isBlocked())->toBeFalse()
        ->and($this->asha->fresh()->email)->toBe('asha@school.test');
});

// ------------------------------------------------------------------ /auth/me

it('answers /auth/me as staff, and as the parent with X-View: parent', function () {
    linkAsha();
    $token = phoneToken($this->asha);

    $this->getJson('/api/v1/auth/me', appHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.can_switch', true)
        ->assertJsonPath('data.view', 'staff')
        ->assertJsonPath('data.role', 'teacher')
        ->assertJsonPath('data.is_parent', false)
        ->assertJsonPath('data.children', [])
        ->assertJsonPath('data.staff.id', $this->ashaStaff->id);

    $me = $this->getJson('/api/v1/auth/me', appHeaders($token, 'parent'))
        ->assertOk()
        ->assertJsonPath('data.can_switch', true)
        ->assertJsonPath('data.view', 'parent')
        ->assertJsonPath('data.role', 'parent')
        ->assertJsonPath('data.is_parent', true)
        ->json('data');

    expect(collect($me['children'])->pluck('id')->sort()->values()->all())->toBe(collect([$this->riya->id, $this->arjun->id])->sort()->values()->all());

    // Exactly what a parent's own login holds: no staff role, no personal tick, no chat.
    forgetAccess();
    expect($me['abilities'])->toEqualCanonicalizing(Abilities::for($this->subodh))
        ->not->toContain('staff.view')
        ->not->toContain('chat.use');

    // Back to staff on the next request without the header.
    $this->getJson('/api/v1/auth/me', appHeaders($token))->assertJsonPath('data.view', 'staff')->assertJsonPath('data.is_parent', false);
});

it('gives can_switch and view on the sign-in answer too', function () {
    linkAsha();
    $this->asha->forceFill(['password' => Hash::make('secret-pass-1')])->save();

    $this->postJson('/api/v1/auth/login', ['email' => 'asha@school.test', 'password' => 'secret-pass-1', 'device_name' => 'phone'])
        ->assertCreated()
        ->assertJsonPath('data.user.can_switch', true)
        ->assertJsonPath('data.user.view', 'staff');

    // The token is a staff token whatever the header said.
    forgetAccess();
    $this->postJson('/api/v1/auth/login', ['email' => 'asha@school.test', 'password' => 'secret-pass-1', 'device_name' => 'phone'], [ViewAs::HEADER => 'parent'])
        ->assertCreated()
        ->assertJsonPath('data.user.view', 'parent')
        ->assertJsonPath('data.user.role', 'parent');

    expect($this->asha->tokens()->latest('id')->first()->abilities)->toContain('staff.view');
});

it('ignores the header for staff who are not linked, and for plain parents', function () {
    $this->getJson('/api/v1/auth/me', appHeaders(phoneToken($this->bikram), 'parent'))
        ->assertOk()
        ->assertJsonPath('data.can_switch', false)
        ->assertJsonPath('data.view', 'staff')
        ->assertJsonPath('data.role', 'teacher')
        ->assertJsonPath('data.is_parent', false);

    forgetAccess();
    $this->getJson('/api/v1/auth/me', appHeaders(phoneToken($this->subodh), 'parent'))
        ->assertOk()
        ->assertJsonPath('data.can_switch', false)
        ->assertJsonPath('data.view', 'parent')
        ->assertJsonPath('data.is_parent', true)
        ->assertJsonCount(1, 'data.children');

    // Asha before she is linked: the header changes nothing.
    forgetAccess();
    $this->getJson("/api/v1/students/{$this->kabir->id}/attendance", appHeaders(phoneToken($this->asha), 'parent'))->assertOk();
});

// --------------------------------------------------------------- scope

it('sees only her own children in the Parent view, and her class as staff', function () {
    linkAsha();
    $token = phoneToken($this->asha);

    // Staff: her class, Kabir included.
    $this->getJson("/api/v1/students/{$this->kabir->id}/attendance", appHeaders($token))->assertOk();

    // Parent: her own children only, Arjun's class too, never Kabir.
    $this->getJson("/api/v1/students/{$this->riya->id}/attendance", appHeaders($token, 'parent'))->assertOk();
    $this->getJson("/api/v1/students/{$this->arjun->id}/attendance", appHeaders($token, 'parent'))->assertOk();
    $this->getJson("/api/v1/students/{$this->kabir->id}/attendance", appHeaders($token, 'parent'))
        ->assertForbidden()->assertJsonPath('message', 'This is not one of your children.');

    expect($this->getJson("/api/v1/students/{$this->riya->id}/timetable", appHeaders($token, 'parent'))->status())->not->toBe(403);
    $this->getJson("/api/v1/students/{$this->kabir->id}/timetable", appHeaders($token, 'parent'))->assertForbidden();

    $ids = collect($this->getJson('/api/v1/students', appHeaders($token, 'parent'))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    expect($ids)->toBe(collect([$this->riya->id, $this->arjun->id])->sort()->values()->all());
});

it('refuses staff-only endpoints in the Parent view', function () {
    linkAsha();
    $token = phoneToken($this->asha);

    $this->getJson('/api/v1/assigned', appHeaders($token))->assertOk();
    $this->getJson('/api/v1/staff', appHeaders($token))->assertOk();

    $this->getJson('/api/v1/assigned', appHeaders($token, 'parent'))->assertForbidden();
    $this->getJson('/api/v1/staff', appHeaders($token, 'parent'))->assertForbidden()->assertJsonPath('code', 'missing_ability');
    $this->getJson('/api/v1/chat/conversations', appHeaders($token, 'parent'))->assertForbidden();
});

it('reads the token against the parent abilities in the Parent view', function () {
    linkAsha();
    $this->asha->withAccessToken($this->asha->tokens()->create([
        'name' => 'phone', 'token' => hash('sha256', 'x'), 'abilities' => Abilities::granted($this->asha),
    ]));

    expect($this->asha->tokenCan('staff.view'))->toBeTrue()
        ->and($this->asha->tokenCan(Abilities::CHILD_ATTENDANCE))->toBeFalse();

    app(ViewAs::class)->apply($this->asha, 'parent');
    forgetAccess();

    expect($this->asha->tokenCan('staff.view'))->toBeFalse()
        ->and($this->asha->tokenCan('chat.use'))->toBeFalse()
        ->and($this->asha->tokenCan(Abilities::CHILD_ATTENDANCE))->toBeTrue()
        ->and(app(TeachingScope::class)->seesEverything($this->asha))->toBeFalse()
        ->and(app(ParentScope::class)->childIds($this->asha))->toHaveCount(2);

    app(ViewAs::class)->clear();
    expect(app(ParentScope::class)->childIds($this->asha))->toBeNull();
});

// ------------------------------------------------------------- web: Login access

it('offers to link a staff login on Parents -> Login access, and unlinks it', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($admin);

    $page = Livewire::test(LoginAccess::class, ['family' => $this->family])
        ->call('pickParent', $this->mother->id)
        ->set('form.email', 'ASHA@school.test')
        ->assertSee('This email is the login of staff member Asha Rao.')
        ->assertSee('Link to staff login')
        ->assertDontSee('Another login already uses this email.')
        // Pressing Give login makes no second login.
        ->call('create')
        ->assertHasNoErrors();

    expect(User::where('email', 'asha@school.test')->count())->toBe(1)
        ->and($this->mother->fresh()->user_id)->toBeNull();

    $page->set('confirmingLink', true)
        ->assertSee('Link Asha Rao to Asha Das?')
        ->call('linkStaff')
        ->assertSet('confirmingLink', false)
        ->assertSee('Staff login: Asha Rao');

    expect($this->mother->fresh()->user_id)->toBe($this->asha->id);

    // The shared panel's actions never reach the staff login from here.
    $page->set('blockReason', 'Left the family')->call('block');
    expect($this->asha->fresh()->isBlocked())->toBeFalse();

    Livewire::withQueryParams(['parent' => $this->mother->id])->test(LoginAccess::class, ['family' => $this->family])
        ->set('confirmingUnlink', true)
        ->assertSee('Unlink Asha Rao?')
        ->call('unlinkStaff')
        ->assertSee('Give a login');

    expect($this->mother->fresh()->user_id)->toBeNull()
        ->and($this->asha->fresh())->not->toBeNull()
        ->and($this->asha->fresh()->isBlocked())->toBeFalse();
});

it('keeps linking behind Parents -> Login access', function () {
    $clerk = User::factory()->create(['role_id' => $this->parentRole->id]);
    $this->actingAs($clerk);

    $this->get(route('parents.login', $this->family))->assertForbidden();
});

it('shows on Staff -> Login access which parent a staff login is linked to, and its children', function () {
    $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($admin);

    Livewire::test(App\Livewire\Staff\LoginAccess::class, ['staff' => $this->ashaStaff])
        ->assertDontSee('Also a parent');

    linkAsha();

    Livewire::test(App\Livewire\Staff\LoginAccess::class, ['staff' => $this->ashaStaff->fresh()])
        ->assertSee('Also a parent')
        ->assertSee('linked to the parent record of Asha Das')
        ->assertSee('Riya Das')
        ->assertSee('Arjun Das')
        ->assertDontSee('Kabir Das');

    // Removing the staff login leaves the parent record, unlinked.
    app(StaffLoginService::class)->revoke($this->ashaStaff->fresh());
    expect($this->mother->fresh())->not->toBeNull()
        ->and($this->mother->fresh()->user_id)->toBeNull();
});
