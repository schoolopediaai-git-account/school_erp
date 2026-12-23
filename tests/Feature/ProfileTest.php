<?php

use App\Livewire\Account\MyProfile;
use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| My profile (/profile): every signed-in person's own name, mobile, photo and
| password - saved on the staff record for staff, the guardian row for a
| parent, and the login itself for an account with no person behind it.
*/

beforeEach(function () {
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    // A teacher: the staff record is the person, the login is named after it.
    $this->teacher = User::factory()->create([
        'name' => 'Asha Rao', 'email' => 'asha@school.test', 'password' => 'chalk-and-duster-1',
        'role_id' => Role::where('code', 'teacher')->value('id'),
    ]);
    $this->asha = Staff::factory()->create([
        'first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Rao',
        'mobile' => '9800000001', 'user_id' => $this->teacher->id,
    ]);

    // A father with a login.
    $this->parentLogin = User::factory()->create([
        'name' => 'Subodh Das', 'email' => 'subodh@example.com', 'password' => 'school-gate-26',
        'role_id' => Role::where('code', 'parent')->value('id'),
    ]);
    $this->family = app(StudentService::class)->newFamily($this->school->id);
    $this->father = Guardian::create([
        'school_id' => $this->school->id, 'family_id' => $this->family->id,
        'relationship' => 'FATHER', 'name' => 'Subodh Das', 'mobile' => '9804349062',
        'user_id' => $this->parentLogin->id,
    ]);

    // An admin who was never given a staff file.
    $this->admin = User::factory()->create([
        'name' => 'Office Admin', 'email' => 'admin@school.test', 'password' => 'admin-pass-99',
        'role_id' => Role::where('code', 'admin')->value('id'),
    ]);
});

function profilePage(User $user): Testable
{
    return Livewire::actingAs($user)->test(MyProfile::class);
}

function profilePhotoFile(string $name = 'me.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 400, 400);
}

// ------------------------------------------------------------ the page

it('opens My profile for every kind of signed-in person, and sends a guest to sign in', function () {
    $this->get(route('profile'))->assertRedirect(route('login'));

    foreach ([$this->teacher, $this->parentLogin, $this->admin] as $user) {
        $this->actingAs($user)->get(route('profile'))
            ->assertOk()
            ->assertSee('My profile')
            ->assertSee($user->email)
            ->assertSee('To change the email you sign in with, ask the school admin.');
    }
});

it('links My profile from the account menu, with the initial when there is no photo', function () {
    $this->actingAs($this->admin)->get(route('profile'))
        ->assertOk()
        ->assertSee(route('profile'), false)
        ->assertSee('data-account-profile', false)
        ->assertDontSee(route('profile.photo'), false);
});

it('shows a member of staff their name in three parts, as the staff form does', function () {
    profilePage($this->teacher)
        ->assertSet('form.first_name', 'Asha')
        ->assertSet('form.last_name', 'Rao')
        ->assertSet('form.mobile', '9800000001')
        ->assertSee('saved on your staff record');
});

// ------------------------------------------------------------ details

it('saves a teacher’s name and mobile on the staff record, and the login follows', function () {
    profilePage($this->teacher)
        ->set('form.first_name', 'Asha')
        ->set('form.middle_name', 'Kumari')
        ->set('form.last_name', 'Rao-Iyer')
        ->set('form.mobile', '9123456780')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('profile'));

    $staff = $this->asha->fresh();
    expect($staff->fullName())->toBe('Asha Kumari Rao-Iyer')
        ->and($staff->mobile)->toBe('9123456780')
        ->and($this->teacher->fresh()->name)->toBe('Asha Kumari Rao-Iyer')
        // Nothing lands on the login's own phone column for staff.
        ->and($this->teacher->fresh()->phone)->toBeNull();
});

it('saves a parent’s name and mobile on their guardian record', function () {
    profilePage($this->parentLogin)
        ->assertSet('form.name', 'Subodh Das')
        ->set('form.name', 'Subodh Kumar Das')
        ->set('form.mobile', '9830012345')
        ->call('save')
        ->assertHasNoErrors();

    $father = $this->father->fresh();
    expect($father->name)->toBe('Subodh Kumar Das')
        ->and($father->mobile)->toBe('9830012345')
        ->and($this->parentLogin->fresh()->name)->toBe('Subodh Kumar Das');
});

it('saves an admin without a staff record on the login itself', function () {
    profilePage($this->admin)
        ->set('form.name', 'Meera Office')
        ->set('form.mobile', '7001234567')
        ->call('save')
        ->assertHasNoErrors();

    $admin = $this->admin->fresh();
    expect($admin->name)->toBe('Meera Office')
        ->and($admin->phone)->toBe('7001234567');

    // Optional for an account: it can be cleared.
    profilePage($admin)->set('form.mobile', '')->call('save')->assertHasNoErrors();
    expect($admin->fresh()->phone)->toBeNull();
});

it('refuses a mobile number that is not ten digits starting 6 to 9, and a blank name', function () {
    profilePage($this->teacher)
        ->set('form.mobile', '12345')
        ->set('form.first_name', '')
        ->call('save')
        ->assertHasErrors(['form.mobile', 'form.first_name']);

    profilePage($this->parentLogin)->set('form.mobile', '5123456789')->call('save')->assertHasErrors(['form.mobile' => 'regex']);
    profilePage($this->parentLogin)->set('form.mobile', '')->call('save')->assertHasErrors(['form.mobile' => 'required']);

    expect($this->asha->fresh()->mobile)->toBe('9800000001')
        ->and($this->father->fresh()->mobile)->toBe('9804349062');
});

it('never changes the email, role or school, whatever is sent', function () {
    $roleBefore = $this->admin->role_id;

    profilePage($this->admin)
        ->set('form.name', 'Office Admin')
        ->set('form.email', 'hacker@example.com')
        ->set('form.role_id', Role::where('code', 'super_admin')->value('id'))
        ->set('form.school_id', 999)
        ->call('save')
        ->assertHasNoErrors();

    $admin = $this->admin->fresh();
    expect($admin->email)->toBe('admin@school.test')
        ->and($admin->role_id)->toBe($roleBefore);

    profilePage($this->teacher)
        ->set('form.email', 'other@school.test')
        ->set('form.role_id', Role::where('code', 'admin')->value('id'))
        ->call('save');

    expect($this->teacher->fresh()->email)->toBe('asha@school.test')
        ->and($this->teacher->fresh()->role_id)->toBe(Role::where('code', 'teacher')->value('id'))
        ->and($this->asha->fresh()->role_id)->toBe(Role::where('code', 'teacher')->value('id'));
});

// ------------------------------------------------------------ photo

it('puts a teacher’s photo on their staff file and shows it in the avatar', function () {
    profilePage($this->teacher)
        ->set('photo', profilePhotoFile())
        ->assertHasNoErrors()
        ->call('savePhoto')
        ->assertHasNoErrors()
        ->assertRedirect(route('profile'));

    $photo = $this->asha->fresh()->photo;
    expect($photo)->not->toBeNull()
        ->and($photo->mime)->toBe('image/webp');

    $this->actingAs($this->teacher)->get(route('profile'))
        ->assertOk()
        ->assertSee(route('profile.photo'), false);

    // A teacher has no staff.view, yet their own face is theirs to load.
    $this->actingAs($this->teacher)->get(route('profile.photo'))->assertOk();
});

it('puts a parent’s photo on their guardian record', function () {
    profilePage($this->parentLogin)->set('photo', profilePhotoFile())->call('savePhoto')->assertHasNoErrors();

    $father = $this->father->fresh();
    expect($father->photo_path)->not->toBeNull();
    Storage::disk($father->photo_disk)->assertExists($father->photo_path);

    $this->actingAs($this->parentLogin)->get(route('profile.photo'))->assertOk();
});

it('puts an admin’s photo on the login, and removes it after the confirmation', function () {
    profilePage($this->admin)->set('photo', profilePhotoFile())->call('savePhoto')->assertHasNoErrors();

    $admin = $this->admin->fresh();
    expect($admin->photo_path)->not->toBeNull();
    $this->actingAs($admin)->get(route('profile.photo'))->assertOk();

    profilePage($admin)
        ->assertSee('Remove photo')
        ->set('confirmingPhotoRemoval', true)
        ->assertSee('Remove your photo?')
        ->call('removePhoto')
        ->assertRedirect(route('profile'));

    expect($admin->fresh()->photo_path)->toBeNull();
    $this->actingAs($admin->fresh())->get(route('profile.photo'))->assertNotFound();
});

it('removes every photograph from a teacher’s file, so an older one does not come back', function () {
    profilePage($this->teacher)->set('photo', profilePhotoFile('one.jpg'))->call('savePhoto');
    profilePage($this->teacher)->set('photo', profilePhotoFile('two.jpg'))->call('savePhoto');

    profilePage($this->teacher)->call('removePhoto');

    expect($this->asha->fresh()->photo)->toBeNull();
});

it('refuses a file that is not a picture, or one over 4 MB', function () {
    profilePage($this->admin)
        ->set('photo', UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf'))
        ->assertHasErrors('photo')
        ->call('savePhoto')
        ->assertHasErrors('photo');

    profilePage($this->admin)
        ->set('photo', UploadedFile::fake()->image('huge.jpg')->size(5000))
        ->call('savePhoto')
        ->assertHasErrors(['photo' => 'max']);

    expect($this->admin->fresh()->photo_path)->toBeNull();
});

// ------------------------------------------------------------ password

it('refuses a wrong current password and keeps the old one', function () {
    profilePage($this->teacher)
        ->set('passwords.current_password', 'not-my-password')
        ->set('passwords.password', 'new-secret-42')
        ->set('passwords.password_confirmation', 'new-secret-42')
        ->call('changePassword')
        ->assertHasErrors('passwords.current_password');

    expect(Hash::check('chalk-and-duster-1', $this->teacher->fresh()->password))->toBeTrue();
});

it('refuses a weak, mismatched or unchanged new password', function () {
    profilePage($this->teacher)
        ->set('passwords.current_password', 'chalk-and-duster-1')
        ->set('passwords.password', 'short1')
        ->set('passwords.password_confirmation', 'short1')
        ->call('changePassword')
        ->assertHasErrors('passwords.password');

    profilePage($this->teacher)
        ->set('passwords.current_password', 'chalk-and-duster-1')
        ->set('passwords.password', 'onlyletters')
        ->set('passwords.password_confirmation', 'onlyletters')
        ->call('changePassword')
        ->assertHasErrors('passwords.password');

    profilePage($this->teacher)
        ->set('passwords.current_password', 'chalk-and-duster-1')
        ->set('passwords.password', 'new-secret-42')
        ->set('passwords.password_confirmation', 'new-secret-43')
        ->call('changePassword')
        ->assertHasErrors('passwords.password');

    profilePage($this->teacher)
        ->set('passwords.current_password', 'chalk-and-duster-1')
        ->set('passwords.password', 'chalk-and-duster-1')
        ->set('passwords.password_confirmation', 'chalk-and-duster-1')
        ->call('changePassword')
        ->assertHasErrors('passwords.password');

    expect(Hash::check('chalk-and-duster-1', $this->teacher->fresh()->password))->toBeTrue();
});

it('changes the password, keeps this browser and signs out every other browser and phone', function () {
    config(['session.driver' => 'database']);

    $this->teacher->createToken('Asha’s phone');
    $this->teacher->createToken('Asha’s tablet');
    $session = fn (string $id) => DB::table('sessions')->insert([
        'id' => $id, 'user_id' => $this->teacher->id, 'ip_address' => '10.0.0.1',
        'user_agent' => 'Chrome/120 Windows', 'payload' => '', 'last_activity' => now()->timestamp,
    ]);
    $session('the-staff-room-computer');

    $page = profilePage($this->teacher);
    $session(session()->getId());

    $page->set('passwords.current_password', 'chalk-and-duster-1')
        ->set('passwords.password', 'new-secret-42')
        ->set('passwords.password_confirmation', 'new-secret-42')
        ->call('changePassword')
        ->assertHasNoErrors()
        ->assertSet('passwords.password', '');

    $teacher = $this->teacher->fresh();
    expect(Hash::check('new-secret-42', $teacher->password))->toBeTrue()
        ->and($teacher->tokens()->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', 'the-staff-room-computer')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', session()->getId())->exists())->toBeTrue();

    // The new password signs in; the old one does not.
    auth()->guard('web')->logout();
    $this->post(route('login.store'), ['email' => 'asha@school.test', 'password' => 'chalk-and-duster-1'])->assertSessionHasErrors('email');
    // The failed try's flashed error is still in the test session, so check the sign-in itself.
    $this->post(route('login.store'), ['email' => 'asha@school.test', 'password' => 'new-secret-42']);
    $this->assertAuthenticatedAs($teacher, 'web');
});

it('stops guessing the current password after five wrong tries', function () {
    foreach (range(1, 5) as $try) {
        profilePage($this->admin)
            ->set('passwords.current_password', "wrong-{$try}")
            ->set('passwords.password', 'new-secret-42')
            ->set('passwords.password_confirmation', 'new-secret-42')
            ->call('changePassword');
    }

    // Even the right one is refused until the minute is up.
    profilePage($this->admin)
        ->set('passwords.current_password', 'admin-pass-99')
        ->set('passwords.password', 'new-secret-42')
        ->set('passwords.password_confirmation', 'new-secret-42')
        ->call('changePassword')
        ->assertHasErrors('passwords.current_password');

    expect(Hash::check('admin-pass-99', $this->admin->fresh()->password))->toBeTrue();
});
