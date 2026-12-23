<?php

use App\Livewire\Staff\StaffLogins;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\LoginExportService;
use App\Services\StaffLoginBulkService;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/*
| Staff -> Staff logins: every staff login on one page, and the same change
| made to many at once - on, off, make, reset - each through the services the
| one-person Login access page uses.
*/

function staffLoginsRoleId(string $code): int
{
    return (int) Role::query()->where('code', $code)->value('id');
}

/** A member of staff, with a login of their role unless told otherwise. */
function staffLoginsPerson(string $first, string $last, array $attributes = [], bool $withLogin = true): Staff
{
    $staff = Staff::factory()->create($attributes + ['first_name' => $first, 'last_name' => $last, 'user_id' => null]);

    if ($withLogin) {
        $user = User::factory()->create(['role_id' => $staff->role_id, 'name' => $staff->fullName()]);
        $staff->update(['user_id' => $user->id]);
    }

    return $staff->fresh();
}

function staffLoginsPage(User $as)
{
    return Livewire::actingAs($as)->test(StaffLogins::class);
}

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => staffLoginsRoleId('admin')]);
    // The admin is on the staff list too - their own row must be safe.
    $this->self = Staff::factory()->create([
        'first_name' => 'Sunita', 'last_name' => 'Admin', 'role_id' => staffLoginsRoleId('admin'),
        'department_code' => 'ENGLISH', 'user_id' => $this->admin->id,
    ]);

    $this->ravi = staffLoginsPerson('Ravi', 'Kumar', ['department_code' => 'MATHS']);
    $this->asha = staffLoginsPerson('Asha', 'Rao', ['department_code' => 'MATHS']);
    $this->meena = staffLoginsPerson('Meena', 'Das', ['department_code' => 'SCIENCE', 'email' => 'meena.das@school.test'], withLogin: false);
    $this->gopal = staffLoginsPerson('Gopal', 'Nair', ['department_code' => 'SCIENCE'], withLogin: false);
});

it('opens for the admin and turns away somebody without the ability, on the page and the route', function () {
    $clerk = User::factory()->create(['role_id' => staffLoginsRoleId('clerk')]);

    $this->actingAs($clerk)->get(route('staff.logins'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('staff.logins'))->assertOk()->assertSee('Staff logins');
});

it('lists every staff member with the login in words, and never a super admin', function () {
    $boss = staffLoginsPerson('Root', 'Owner', ['role_id' => staffLoginsRoleId('super_admin')]);
    $this->asha->user->forceFill(['blocked_at' => now()])->save();

    staffLoginsPage($this->admin)
        ->assertSee('Ravi Kumar')
        ->assertSee('Asha Rao')
        ->assertSee('Meena Das')
        // Gopal has no email, so no login can be made for him yet.
        ->assertSee('Needs an email. Add one on their staff record.')
        ->assertSeeHtml('text-error">Off</span>')
        ->assertSee(route('staff.login', $this->ravi), false)
        ->assertDontSee('Root Owner');

    expect($boss->user_id)->not->toBeNull();
});

it('filters by department, role and login status', function () {
    staffLoginsPage($this->admin)
        ->set('department', 'MATHS')
        ->assertSee('Ravi Kumar')->assertSee('Asha Rao')->assertDontSee('Meena Das')
        ->set('department', '')
        ->set('status', 'none')
        ->assertSee('Meena Das')->assertSee('Gopal Nair')->assertDontSee('Ravi Kumar')
        ->set('status', '')
        ->set('role', (string) staffLoginsRoleId('admin'))
        ->assertSee('Sunita Admin')->assertDontSee('Ravi Kumar');

    $this->asha->user->forceFill(['blocked_at' => now()])->save();

    staffLoginsPage($this->admin)
        ->set('status', 'off')
        ->assertSee('Asha Rao')->assertDontSee('Ravi Kumar')
        ->set('status', 'on')
        ->assertSee('Ravi Kumar')->assertDontSee('Asha Rao');
});

it('finds a person by the email they log in with, as well as by name', function () {
    $this->ravi->user->forceFill(['email' => 'rk.maths@login.test'])->save();

    staffLoginsPage($this->admin)
        ->set('search', 'rk.maths@login')
        ->assertSee('Ravi Kumar')->assertDontSee('Asha Rao')
        ->set('search', 'Asha')
        ->assertSee('Asha Rao')->assertDontSee('Ravi Kumar');
});

it('asks before acting, naming how many people, and does nothing with nobody ticked', function () {
    staffLoginsPage($this->admin)
        ->call('ask', 'off')
        ->assertSet('confirming', null)
        ->set('selected', [$this->ravi->id, $this->asha->id])
        ->call('ask', 'off')
        ->assertSet('confirming', 'off')
        ->assertSee('Turn off 2 logins?')
        ->call('cancel')
        ->assertSet('confirming', null);

    expect($this->ravi->user->fresh()->isBlocked())->toBeFalse();
});

it('turns logins off - ending their website sessions and phone tokens - but never your own', function () {
    config(['session.driver' => 'database']);
    $ravi = $this->ravi->user;
    $ravi->createToken('Pixel 8');
    DB::table('sessions')->insert([
        'id' => 'ravi-browser', 'user_id' => $ravi->id, 'ip_address' => '10.0.0.5',
        'user_agent' => 'Mozilla/5.0 Chrome/120', 'payload' => '', 'last_activity' => now()->timestamp,
    ]);

    staffLoginsPage($this->admin)
        ->set('selected', [$this->ravi->id, $this->asha->id, $this->self->id])
        ->call('ask', 'off')
        ->call('run')
        ->assertSet('result.done', 2)
        ->assertSet('result.skipped', 1)
        ->assertSee('This is your own login')
        ->assertSet('selected', []);

    expect($ravi->fresh()->isBlocked())->toBeTrue()
        ->and($this->asha->user->fresh()->isBlocked())->toBeTrue()
        ->and($this->admin->fresh()->isBlocked())->toBeFalse()
        ->and($ravi->tokens()->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', 'ravi-browser')->exists())->toBeFalse();

    // Off means off at the door too.
    $this->post('/logout');
    $this->post(route('login.store'), ['email' => $ravi->email, 'password' => 'password'])->assertSessionHasErrors('email');
});

it('turns logins back on, and skips people who have none', function () {
    $this->ravi->user->forceFill(['blocked_at' => now(), 'blocked_by' => $this->admin->id])->save();

    staffLoginsPage($this->admin)
        ->set('selected', [$this->ravi->id, $this->meena->id])
        ->call('ask', 'on')
        ->call('run')
        ->assertSet('result.done', 1)
        ->assertSet('result.skipped', 1);

    expect($this->ravi->user->fresh()->isBlocked())->toBeFalse();
});

it('acts on everybody the filters leave with "tick all", and nobody else', function () {
    staffLoginsPage($this->admin)
        ->set('department', 'MATHS')
        ->set('selected', [$this->ravi->id])
        ->call('selectAllMatching')
        ->assertSet('allMatching', true)
        ->call('ask', 'off')
        ->assertSee('Turn off 2 logins?')
        ->call('run')
        ->assertSet('result.done', 2)
        ->assertSet('allMatching', false);

    expect($this->ravi->user->fresh()->isBlocked())->toBeTrue()
        ->and($this->asha->user->fresh()->isBlocked())->toBeTrue()
        ->and($this->admin->fresh()->isBlocked())->toBeFalse();
});

it('makes logins with the first password for people who have an email, and skips the rest with the reason', function () {
    staffLoginsPage($this->admin)
        ->set('selected', [$this->meena->id, $this->gopal->id, $this->ravi->id])
        ->call('ask', 'make')
        ->assertSee('Password@123')
        ->call('run')
        ->assertSet('result.done', 1)
        ->assertSet('result.skipped', 2)
        ->assertSee('Needs an email')
        ->assertSee('Already has a login');

    $meena = $this->meena->fresh();
    $user = $meena->user;

    expect($user)->not->toBeNull()
        ->and($user->email)->toBe('meena.das@school.test')
        ->and($user->role_id)->toBe($meena->role_id)
        ->and(Hash::check('Password@123', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeTrue()
        ->and($this->gopal->fresh()->user_id)->toBeNull();
});

it('resets passwords to the first password, marks them to be changed, and never resets your own', function () {
    $ravi = $this->ravi->user;
    $ravi->createToken('Pixel 8');
    $before = $this->admin->password;

    staffLoginsPage($this->admin)
        ->set('selected', [$this->ravi->id, $this->self->id])
        ->call('ask', 'reset')
        ->call('run')
        ->assertSet('result.done', 1)
        ->assertSet('result.skipped', 1);

    $ravi->refresh();

    expect(Hash::check('Password@123', $ravi->password))->toBeTrue()
        ->and($ravi->must_change_password)->toBeTrue()
        ->and($ravi->tokens()->count())->toBe(0)
        ->and($this->admin->fresh()->password)->toBe($before)
        ->and($this->admin->fresh()->must_change_password)->toBeFalse();
});

it('never changes a super admin login, even when its id is sent from the browser', function () {
    $boss = staffLoginsPerson('Root', 'Owner', ['role_id' => staffLoginsRoleId('super_admin')]);
    $bulk = app(StaffLoginBulkService::class);

    $result = $bulk->apply('off', $bulk->targets([], [$boss->id]), $this->admin);

    expect($result['done'])->toBe(0)
        ->and($boss->user->fresh()->isBlocked())->toBeFalse();
});

it('clears the ticks when a filter changes, so nobody changes a person they cannot see', function () {
    staffLoginsPage($this->admin)
        ->set('selected', [$this->ravi->id])
        ->call('selectAllMatching')
        ->set('department', 'SCIENCE')
        ->assertSet('selected', [])
        ->assertSet('allMatching', false);
});

it('exports everybody the filters leave, with whether each still has the first password', function () {
    app(StaffLoginBulkService::class)->apply(StaffLoginBulkService::RESET, Staff::query()->whereKey($this->ravi->id), $this->admin);

    $export = app(LoginExportService::class);
    $rows = collect(iterator_to_array($export->staffRows(app(StaffLoginBulkService::class)->query(['department' => 'MATHS'])), false))
        ->map(fn (array $r) => array_combine($export->staffHeadings(), $r))
        ->keyBy('Name');

    expect($rows->keys()->all())->toBe(['Ravi Kumar', 'Asha Rao'])
        ->and($rows['Ravi Kumar']['Password'])->toBe(DefaultPassword::value().' (not changed yet)')
        ->and($rows['Asha Rao']['Password'])->toBe('Changed')
        ->and($rows['Asha Rao']['Login'])->toBe('On')
        ->and($rows['Asha Rao']['School ERP'])->toBe('Yes');

    $gopal = collect(iterator_to_array($export->staffRows(app(StaffLoginBulkService::class)->query(['search' => 'Gopal'])), false))->first();
    $gopal = array_combine($export->staffHeadings(), $gopal);

    expect($gopal['Login'])->toBe('No login')
        ->and($gopal['Why no login'])->not->toBeNull();

    staffLoginsPage($this->admin)
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded('staff-logins-'.now()->format('Y-m-d').'.xlsx');
});
