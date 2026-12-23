<?php

use App\Livewire\Staff\LoginAccess;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\Todo;
use App\Models\User;
use App\Services\TaskService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->teacherRole = Role::where('code', 'teacher')->value('id');
    $this->jyoti = Staff::factory()->create([
        'first_name' => 'Jyoti', 'last_name' => 'Verma', 'email' => 'Jyoti.Verma@school.test', 'user_id' => null,
    ]);
});

it('offers "Give login" in the staff list menu, and "Login access" once there is one', function () {
    Livewire::actingAs($this->admin)
        ->test(StaffList::class)
        ->assertSee('Give login')
        ->assertSee(route('staff.login', $this->jyoti), false);

    $this->jyoti->update(['user_id' => User::factory()->create()->id]);

    Livewire::actingAs($this->admin)->test(StaffList::class)->assertSee('Login access');
});

it('keeps the page and the menu item from someone without the ability', function () {
    $clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    $this->actingAs($clerk)->get(route('staff.login', $this->jyoti))->assertForbidden();
    Livewire::actingAs($clerk)->test(StaffList::class)->assertDontSee('Give login');

    $this->actingAs($this->admin)->get(route('staff.login', $this->jyoti))->assertOk()->assertSee('Jyoti Verma');
});

it('gives a teacher a login from the staff record, and the tasks already given to her follow', function () {
    $todo = app(TaskService::class)->assign($this->admin, $this->jyoti->id, ['title' => 'Set the Unit Test paper']);
    expect($todo->user_id)->toBeNull();

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->assertSet('form.email', 'Jyoti.Verma@school.test')
        ->assertSet('form.role_id', (string) $this->teacherRole)
        ->set('form.password', 'chalk-and-duster')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSee('chalk-and-duster')
        ->assertSee('Can sign in');

    $user = $this->jyoti->fresh()->user;

    expect($user->email)->toBe('jyoti.verma@school.test')
        ->and($user->name)->toBe('Jyoti Verma')
        ->and($user->role_id)->toBe($this->teacherRole)
        ->and(Hash::check('chalk-and-duster', $user->password))->toBeTrue()
        ->and($todo->fresh()->user_id)->toBe($user->id);

    $this->post('/logout');
    $this->post(route('login'), ['email' => 'jyoti.verma@school.test', 'password' => 'chalk-and-duster'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('refuses an email another login already uses', function () {
    User::factory()->create(['email' => 'taken@school.test']);

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->set('form.email', 'Taken@school.test')
        ->call('create')
        ->assertHasErrors('form.email');

    expect($this->jyoti->fresh()->user_id)->toBeNull();
});

it('changes the email and role, and the staff record takes the same role', function () {
    $user = User::factory()->create(['email' => 'old@school.test', 'role_id' => $this->teacherRole]);
    $this->jyoti->update(['user_id' => $user->id]);
    $clerkRole = Role::where('code', 'clerk')->value('id');

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->set('form.email', 'jyoti@school.test')
        ->set('form.role_id', (string) $clerkRole)
        ->call('save')
        ->assertHasNoErrors();

    expect($user->fresh()->email)->toBe('jyoti@school.test')
        ->and($user->fresh()->role_id)->toBe($clerkRole)
        ->and($this->jyoti->fresh()->role_id)->toBe($clerkRole);
});

it('resets the password and signs the phone app out', function () {
    $user = User::factory()->create(['role_id' => $this->teacherRole]);
    $user->createToken('phone');
    $this->jyoti->update(['user_id' => $user->id]);

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->call('openReset')
        ->set('newPassword', 'new-register-2026')
        ->call('resetPassword')
        ->assertHasNoErrors()
        ->assertSee('new-register-2026');

    expect(Hash::check('new-register-2026', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->count())->toBe(0);
});

it('removes a login but keeps the staff record and the tasks given to them', function () {
    $user = User::factory()->create(['role_id' => $this->teacherRole]);
    $this->jyoti->update(['user_id' => $user->id]);
    $given = app(TaskService::class)->assign($this->admin, $this->jyoti->id, ['title' => 'Lab inventory']);
    Todo::factory()->for($user)->create(['title' => 'Her own note']);

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->set('confirmingRevoke', true)
        ->call('revoke')
        ->assertSee('No login yet');

    expect(User::find($user->id))->toBeNull()
        ->and($this->jyoti->fresh())->not->toBeNull()
        ->and($this->jyoti->fresh()->user_id)->toBeNull()
        ->and($given->fresh()->user_id)->toBeNull()
        ->and($given->fresh()->staff_id)->toBe($this->jyoti->id);
});

it('does not let you remove your own login', function () {
    $this->jyoti->update(['user_id' => $this->admin->id]);

    Livewire::actingAs($this->admin)
        ->test(LoginAccess::class, ['staff' => $this->jyoti])
        ->assertDontSee('Remove login')
        ->call('revoke')
        ->assertDispatched('toast', variant: 'error');

    expect(User::find($this->admin->id))->not->toBeNull();
});
