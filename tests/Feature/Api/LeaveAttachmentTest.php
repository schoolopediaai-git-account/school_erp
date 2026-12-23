<?php

use App\Livewire\Staff\Leave as LeaveScreen;
use App\Models\AcademicSession;
use App\Models\LeaveRequest;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\LeaveService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Files\Attachment;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| One optional photo or PDF with a staff leave application (owner,
| 2026-11-12): a photo at most 2 MB, a PDF at most 3 MB - the numbers the
| browser's upload-size-guard.js holds - and only for somebody with
| `leave.attach`. The rules are LeaveService's and Support\Files\Attachment's;
| the app and the Leave screen repeat none of them.
|
| Wednesday 9 September 2026.
*/

const LEAVE_TOKEN = ['leave.apply'];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $teacherRole = Role::where('code', 'teacher')->firstOrFail();

    $this->teacher = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $this->teacherStaff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->teacher->id,
    ]);

    $this->colleague = User::factory()->create(['name' => 'Bikram Sen', 'role_id' => $teacherRole->id]);
    Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Bikram', 'last_name' => 'Sen',
        'status' => 'ACTIVE', 'joined_on' => '2021-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->colleague->id,
    ]);

    $this->principal = User::factory()->create(['name' => 'Head', 'role_id' => Role::where('code', 'principal')->value('id')]);

    $this->leave = app(LeaveService::class);
    $this->casual = $this->leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 12]);
    $this->leave->allotYear();
});

/** Apply the way the app does: multipart, with or without a file. */
function applyForLeave(array $extra = [])
{
    return test()->post('/api/v1/leave/requests', array_merge([
        'leave_type_id' => test()->casual->id,
        'from_date' => '2026-09-11',
    ], $extra), ['Accept' => 'application/json']);
}

function withoutAbility(User $user, string $ability): void
{
    UserAbility::create(['user_id' => $user->id, 'ability' => $ability, 'granted' => false]);
    app(RoleAbilities::class)->forget();
}

it('gives every staff role that applies for leave the attach permission, and shows it on Permissions', function () {
    foreach (['teacher', 'class_teacher', 'clerk', 'accountant', 'principal', 'support_staff'] as $role) {
        expect(Abilities::defaults($role))->toContain('leave.apply')->toContain('leave.attach');
    }

    expect(Abilities::defaults('parent'))->toContain('attendance.child-leave.attach')->not->toContain('leave.attach');

    $ticks = collect(Abilities::catalogue(false))->flatten(1)->pluck('ability');
    expect($ticks)->toContain('leave.attach')->toContain('attendance.child-leave.attach');
});

it('tells the app whether it may attach, and the limit per kind', function () {
    Sanctum::actingAs($this->teacher, LEAVE_TOKEN);

    $this->getJson('/api/v1/leave/types')->assertOk()
        ->assertJsonPath('attachment', [
            'can_attach' => true,
            'limits' => [
                ['kind' => 'photo', 'label' => 'Photo', 'types' => ['jpg', 'jpeg', 'png', 'webp'], 'max_kb' => 2048, 'max_label' => '2 MB'],
                ['kind' => 'pdf', 'label' => 'PDF', 'types' => ['pdf'], 'max_kb' => 3072, 'max_label' => '3 MB'],
            ],
        ])
        // What was there before stays.
        ->assertJsonPath('half_days.0', ['code' => null, 'label' => 'Full day']);

    withoutAbility($this->teacher, 'leave.attach');
    $this->getJson('/api/v1/leave/types')->assertOk()->assertJsonPath('attachment.can_attach', false);
});

it('still applies with no file at all', function () {
    Sanctum::actingAs($this->teacher, LEAVE_TOKEN);

    applyForLeave()->assertCreated()->assertJsonPath('data.attachment', null);
});

it('takes a 2.5 MB PDF and hands it back behind a short-lived signed address', function () {
    Sanctum::actingAs($this->teacher, LEAVE_TOKEN);

    $response = applyForLeave(['attachment' => UploadedFile::fake()->create('doctor-note.pdf', 2560, 'application/pdf')])
        ->assertCreated()
        ->assertJsonPath('data.attachment.name', 'doctor-note.pdf')
        ->assertJsonPath('data.attachment.mime', 'application/pdf')
        ->assertJsonPath('data.attachment.bytes', 2560 * 1024)
        ->assertJsonPath('data.attachment.label', 'PDF · 2.5 MB');

    $request = LeaveRequest::findOrFail($response->json('data.id'));
    expect($request->attachment_path)->toStartWith('leave-files/'.$this->school->id.'/')
        ->and(Storage::disk(config('uploads.disk', 'local'))->exists($request->attachment_path))->toBeTrue();

    $url = $response->json('data.attachment.url');
    expect($url)->toContain('signature=');

    // The list carries it too.
    $this->getJson('/api/v1/leave/requests')->assertOk()->assertJsonPath('data.0.attachment.label', 'PDF · 2.5 MB');

    // Opens with the signature; never without it, never with it changed.
    $this->get($url)->assertOk()->assertDownload('doctor-note.pdf');
    $this->get(route('leave.attachment', ['leaveRequest' => $request->id]))->assertForbidden();
    $this->get(str_replace('leave-files/'.$request->id, 'leave-files/'.($request->id + 1), $url))->assertForbidden();
});

it('takes a photo up to 2 MB, and refuses a bigger one with its size in the sentence', function () {
    Sanctum::actingAs($this->teacher, LEAVE_TOKEN);

    applyForLeave(['attachment' => UploadedFile::fake()->image('slip.jpg')->size(3482)])
        ->assertStatus(422)
        ->assertJsonPath('code', 'domain_refusal')
        ->assertJsonPath('errors.attachment.0', 'This photo is 3.5 MB. A photo can be at most 2 MB.');

    applyForLeave(['attachment' => UploadedFile::fake()->image('slip.jpg')->size(2049)])
        ->assertStatus(422)
        ->assertJsonPath('errors.attachment.0', 'This photo is 2.1 MB. A photo can be at most 2 MB.');

    expect(LeaveRequest::count())->toBe(0)
        ->and(Storage::disk(config('uploads.disk', 'local'))->allFiles())->toBe([]);

    applyForLeave(['attachment' => UploadedFile::fake()->image('slip.jpg')->size(2048)])
        ->assertCreated()
        ->assertJsonPath('data.attachment.mime', 'image/jpeg');
});

it('refuses a PDF over 3 MB, and a file that is neither a photo nor a PDF', function () {
    Sanctum::actingAs($this->teacher, LEAVE_TOKEN);

    applyForLeave(['attachment' => UploadedFile::fake()->create('report.pdf', 4198, 'application/pdf')])
        ->assertStatus(422)
        ->assertJsonPath('errors.attachment.0', 'This PDF is 4.1 MB. A PDF can be at most 3 MB.');

    applyForLeave(['attachment' => UploadedFile::fake()->create('letter.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')])
        ->assertStatus(422)
        ->assertJsonPath('errors.attachment.0', 'Attach a photo or a PDF.');

    expect(LeaveRequest::count())->toBe(0);
});

it('refuses a file from somebody the school has not allowed to attach, with a 403', function () {
    withoutAbility($this->teacher, 'leave.attach');
    Sanctum::actingAs($this->teacher, LEAVE_TOKEN);

    applyForLeave(['attachment' => UploadedFile::fake()->create('doctor-note.pdf', 100, 'application/pdf')])
        ->assertForbidden()
        ->assertJsonPath('message', 'You are not allowed to attach a document to a leave. Send it without the file, or ask the school.');

    expect(LeaveRequest::count())->toBe(0);

    // Without the file it goes through.
    applyForLeave()->assertCreated();
});

it('hands the file only to the applicant and to those who manage or approve leave', function () {
    $request = $this->leave->apply([
        'staff_id' => $this->teacherStaff->id, 'leave_type_id' => $this->casual->id,
        'from_date' => '2026-09-11', 'to_date' => '2026-09-11',
    ], $this->teacher->id, UploadedFile::fake()->create('doctor-note.pdf', 50, 'application/pdf'));

    expect($this->leave->attachmentUrl($request, $this->teacher))->toContain('signature=')
        ->and($this->leave->attachmentUrl($request, $this->principal))->toContain('signature=')
        ->and($this->leave->attachmentUrl($request, $this->colleague))->toBeNull();

    // The principal deciding over the app sees the file on the answer.
    Sanctum::actingAs($this->principal, ['leave.apply', 'leave.approve', 'leave.manage']);
    $this->postJson("/api/v1/leave/requests/{$request->id}/approve")
        ->assertOk()
        ->assertJsonPath('data.attachment.name', 'doctor-note.pdf');
});

it('shows the file on the Leave screen and takes one with the web form', function () {
    $this->actingAs($this->principal);

    $staff = $this->teacherStaff;

    Livewire::test(LeaveScreen::class)
        ->call('openApply')
        ->assertSee('Document (optional)')
        ->set('form.staff_id', $staff->id)
        ->set('form.leave_type_id', $this->casual->id)
        ->set('form.from_date', '2026-09-11')
        ->set('form.to_date', '2026-09-11')
        ->set('attachment', UploadedFile::fake()->create('doctor-note.pdf', 2560, 'application/pdf'))
        ->call('apply')
        ->assertHasNoErrors()
        ->assertSee('PDF · 2.5 MB')
        ->assertSee('leave-files/', false);

    expect(LeaveRequest::firstOrFail()->attachment_name)->toBe('doctor-note.pdf');

    // Too big: the sentence sits under the file box, and nothing is saved.
    Livewire::test(LeaveScreen::class)
        ->call('openApply')
        ->set('form.staff_id', $staff->id)
        ->set('form.leave_type_id', $this->casual->id)
        ->set('form.from_date', '2026-09-14')
        ->set('form.to_date', '2026-09-14')
        ->set('attachment', UploadedFile::fake()->image('slip.jpg')->size(3482))
        ->call('apply')
        ->assertHasErrors(['attachment'])
        ->assertSee('This photo is 3.5 MB. A photo can be at most 2 MB.');

    expect(LeaveRequest::count())->toBe(1);

    // No permission: no file box at all.
    withoutAbility($this->principal, 'leave.attach');
    Livewire::test(LeaveScreen::class)
        ->call('openApply')
        ->assertDontSee('Document (optional)');
});

it('keeps the per-kind limits in one place, matching the browser guard', function () {
    expect(Attachment::PHOTO_MAX_KB)->toBe(2048)
        ->and(Attachment::PDF_MAX_KB)->toBe(3072)
        ->and(Attachment::maxKbFor('image/png'))->toBe(2048)
        ->and(Attachment::maxKbFor('application/pdf'))->toBe(3072);

    $guard = file_get_contents(resource_path('js/upload-size-guard.js'));
    expect($guard)->toContain('IMAGE_MAX_BYTES = 2 * MB')->toContain('PDF_MAX_BYTES = 3 * MB');
});
