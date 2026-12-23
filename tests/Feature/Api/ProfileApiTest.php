<?php

use App\Models\AcademicSession;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\StudentService;
use App\Support\Access\Abilities;
use App\Support\Auth\DefaultPassword;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/me/profile and /me/password: the app's My profile, through the same
| AccountProfileService as the web page. The token's own user; changing the
| name, mobile or photo needs profile.app-edit (owner, 2026-12-21).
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

    $this->teacher = User::factory()->create([
        'name' => 'Asha Rao', 'email' => 'asha@school.test', 'password' => 'chalk-and-duster-1',
        'role_id' => Role::where('code', 'teacher')->value('id'),
    ]);
    $this->asha = Staff::factory()->create([
        'first_name' => 'Asha', 'middle_name' => null, 'last_name' => 'Rao',
        'mobile' => '9800000001', 'user_id' => $this->teacher->id,
    ]);

    $this->parentLogin = User::factory()->create([
        'name' => 'Ranu Das', 'email' => 'ranu@example.com', 'password' => 'school-gate-26',
        'role_id' => Role::where('code', 'parent')->value('id'),
    ]);
    $this->mother = Guardian::create([
        'school_id' => $this->school->id,
        'family_id' => app(StudentService::class)->newFamily($this->school->id)->id,
        'relationship' => 'MOTHER', 'name' => 'Ranu Das', 'mobile' => '9830000002',
        'user_id' => $this->parentLogin->id,
    ]);

    $this->admin = User::factory()->create([
        'name' => 'Office Admin', 'email' => 'admin@school.test', 'password' => 'admin-pass-99',
        'role_id' => Role::where('code', 'admin')->value('id'),
    ]);
});

/** Signed in with "Edit their own profile on the app" ticked as well. */
function profileApiActingAs(User $user): void
{
    Sanctum::actingAs($user, [...Abilities::for($user), Abilities::PROFILE_APP_EDIT]);
}

it('keeps My profile read only without Edit their own profile on the app', function () {
    // Nobody has it to start with, staff or parent.
    foreach ([$this->teacher, $this->parentLogin, $this->admin] as $user) {
        expect(Abilities::for($user))->not->toContain(Abilities::PROFILE_APP_EDIT);
    }

    foreach ([$this->teacher, $this->parentLogin] as $user) {
        Sanctum::actingAs($user, Abilities::for($user));

        $this->getJson('/api/v1/me/profile')->assertOk()->assertJsonPath('data.editable', []);
        $this->patchJson('/api/v1/me/profile', ['mobile' => '9811111111'])
            ->assertForbidden()->assertJsonPath('code', 'missing_ability');
        $this->post('/api/v1/me/profile/photo', ['photo' => UploadedFile::fake()->image('me.jpg')], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->deleteJson('/api/v1/me/profile/photo')->assertForbidden();
    }

    expect($this->asha->fresh()->mobile)->toBe('9800000001')
        ->and($this->mother->fresh()->mobile)->toBe('9830000002');

    // The password can always be changed.
    Sanctum::actingAs($this->teacher, Abilities::for($this->teacher));
    $this->postJson('/api/v1/me/password', [
        'current_password' => 'chalk-and-duster-1', 'password' => 'a-new-pass-2026', 'password_confirmation' => 'a-new-pass-2026',
    ])->assertOk();
});

it('turns down /me/profile without a token', function () {
    $this->getJson('/api/v1/me/profile')->assertUnauthorized();
    $this->postJson('/api/v1/me/password', [])->assertUnauthorized();
});

it('describes each kind of person, and where their details live', function () {
    profileApiActingAs($this->teacher);
    $this->getJson('/api/v1/me/profile')
        ->assertOk()
        ->assertJsonPath('data.kind', 'staff')
        ->assertJsonPath('data.first_name', 'Asha')
        ->assertJsonPath('data.name', 'Asha Rao')
        ->assertJsonPath('data.mobile', '9800000001')
        ->assertJsonPath('data.email', 'asha@school.test')
        ->assertJsonPath('data.role', 'teacher')
        ->assertJsonPath('data.photo_url', null)
        ->assertJsonPath('data.editable', ['first_name', 'middle_name', 'last_name', 'mobile', 'photo']);

    profileApiActingAs($this->parentLogin);
    $this->getJson('/api/v1/me/profile')
        ->assertOk()
        ->assertJsonPath('data.kind', 'parent')
        ->assertJsonPath('data.mobile', '9830000002')
        ->assertJsonPath('data.editable', ['name', 'mobile', 'photo']);

    profileApiActingAs($this->admin);
    $this->getJson('/api/v1/me/profile')
        ->assertOk()
        ->assertJsonPath('data.kind', 'account')
        ->assertJsonPath('data.mobile', null);
});

it('changes only what is sent, on the right record', function () {
    profileApiActingAs($this->teacher);
    $this->patchJson('/api/v1/me/profile', ['mobile' => '9123456780'])
        ->assertOk()
        ->assertJsonPath('data.mobile', '9123456780')
        ->assertJsonPath('data.first_name', 'Asha');

    expect($this->asha->fresh()->mobile)->toBe('9123456780')
        ->and($this->asha->fresh()->last_name)->toBe('Rao');

    profileApiActingAs($this->parentLogin);
    $this->patchJson('/api/v1/me/profile', ['name' => 'Ranu Rani Das'])->assertOk()->assertJsonPath('data.name', 'Ranu Rani Das');
    expect($this->mother->fresh()->name)->toBe('Ranu Rani Das')
        ->and($this->mother->fresh()->mobile)->toBe('9830000002')
        ->and($this->parentLogin->fresh()->name)->toBe('Ranu Rani Das');

    profileApiActingAs($this->admin);
    $this->patchJson('/api/v1/me/profile', ['name' => 'Meera Office', 'mobile' => '7001234567'])->assertOk();
    expect($this->admin->fresh()->name)->toBe('Meera Office')
        ->and($this->admin->fresh()->phone)->toBe('7001234567');
});

it('refuses a bad mobile, and refuses email, role and password outright', function () {
    profileApiActingAs($this->teacher);

    $this->patchJson('/api/v1/me/profile', ['mobile' => '12345'])
        ->assertStatus(422)
        ->assertJson(['code' => 'validation_failed'])
        ->assertJsonValidationErrors('mobile');

    $this->patchJson('/api/v1/me/profile', [
        'email' => 'other@school.test',
        'role' => 'admin',
        'role_id' => Role::where('code', 'admin')->value('id'),
        'password' => 'sneaky-pass-1',
    ])->assertStatus(422)->assertJsonValidationErrors(['email', 'role', 'role_id', 'password']);

    $teacher = $this->teacher->fresh();
    expect($teacher->email)->toBe('asha@school.test')
        ->and($teacher->role_id)->toBe(Role::where('code', 'teacher')->value('id'))
        ->and(Hash::check('chalk-and-duster-1', $teacher->password))->toBeTrue();
});

it('uploads, serves and removes the photograph', function () {
    profileApiActingAs($this->teacher);

    $this->getJson('/api/v1/me/profile/photo')->assertNotFound();

    $url = $this->post('/api/v1/me/profile/photo', ['photo' => UploadedFile::fake()->image('asha.jpg', 300, 300)])
        ->assertOk()
        ->json('data.photo_url');

    expect($url)->toContain('/api/v1/me/profile/photo')
        ->and($this->asha->fresh()->photo)->not->toBeNull();

    $this->get('/api/v1/me/profile/photo')->assertOk();

    $this->post('/api/v1/me/profile/photo', ['photo' => UploadedFile::fake()->create('notes.pdf', 50, 'application/pdf')])
        ->assertStatus(422)
        ->assertJsonValidationErrors('photo');

    $this->deleteJson('/api/v1/me/profile/photo')->assertOk()->assertJsonPath('data.photo_url', null);
    expect($this->asha->fresh()->photo)->toBeNull();
});

it('puts a parent’s photograph on their guardian record', function () {
    profileApiActingAs($this->parentLogin);

    $this->post('/api/v1/me/profile/photo', ['photo' => UploadedFile::fake()->image('ranu.png', 200, 200)])->assertOk();

    expect($this->mother->fresh()->photo_path)->not->toBeNull();
    $this->get('/api/v1/me/profile/photo')->assertOk();
});

it('refuses a wrong current password as a domain refusal on that field', function () {
    profileApiActingAs($this->teacher);

    $this->postJson('/api/v1/me/password', [
        'current_password' => 'not-it', 'password' => 'new-secret-42', 'password_confirmation' => 'new-secret-42',
    ])->assertStatus(422)
        ->assertJson(['code' => 'domain_refusal'])
        ->assertJsonValidationErrors('current_password');

    $this->postJson('/api/v1/me/password', [
        'current_password' => 'chalk-and-duster-1', 'password' => 'short', 'password_confirmation' => 'short',
    ])->assertStatus(422)->assertJsonValidationErrors('password');

    // The school's shared starting password is never one to keep.
    $default = DefaultPassword::value();
    $this->postJson('/api/v1/me/password', [
        'current_password' => 'chalk-and-duster-1', 'password' => $default, 'password_confirmation' => $default,
    ])->assertStatus(422)->assertJsonValidationErrors('password');

    expect(Hash::check('chalk-and-duster-1', $this->teacher->fresh()->password))->toBeTrue();
});

it('changes the password, keeps this phone and signs out every other phone and browser', function () {
    config(['session.driver' => 'database']);

    $thisPhone = $this->teacher->createToken('Asha’s phone');
    $this->teacher->createToken('Asha’s tablet');
    DB::table('sessions')->insert([
        'id' => 'the-staff-room-computer', 'user_id' => $this->teacher->id, 'ip_address' => '10.0.0.1',
        'user_agent' => 'Chrome/120 Windows', 'payload' => '', 'last_activity' => now()->timestamp,
    ]);

    $this->withToken($thisPhone->plainTextToken)
        ->postJson('/api/v1/me/password', [
            'current_password' => 'chalk-and-duster-1', 'password' => 'new-secret-42', 'password_confirmation' => 'new-secret-42',
        ])->assertOk();

    $teacher = $this->teacher->fresh();
    expect(Hash::check('new-secret-42', $teacher->password))->toBeTrue()
        ->and($teacher->tokens()->pluck('id')->all())->toBe([$thisPhone->accessToken->id])
        ->and(DB::table('sessions')->where('user_id', $teacher->id)->exists())->toBeFalse();
});
