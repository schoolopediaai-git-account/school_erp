<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\LeaveService;
use App\Services\StaffService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| Staff photographs on the app (owner, 2026-12-13): GET /staff/{id}/photo for
| any staff login, and `photo_url` beside a staff member's name.
|
| Wednesday 9 September 2026.
*/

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
    $make = function (string $first) use ($teacherRole): array {
        $user = User::factory()->create(['name' => $first.' Rao', 'role_id' => $teacherRole->id]);
        $staff = Staff::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => 'Rao',
            'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $user->id,
        ]);

        return [$user, $staff];
    };
    [$this->asha, $this->ashaStaff] = $make('Asha');
    [$this->bina, $this->binaStaff] = $make('Bina');

    // Asha has a photograph; Bina does not.
    app(StaffService::class)->attachDocument(
        $this->ashaStaff,
        app(LookupCatalogue::class)->firstMappedTo('staff_document_type', 'PHOTO'),
        UploadedFile::fake()->image('asha.jpg', 300, 375),
    );

    $this->principal = User::factory()->create(['name' => 'Head', 'role_id' => Role::where('code', 'principal')->value('id')]);
    $this->parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
});

it('streams a staff photograph to any staff login, with no ability needed', function () {
    Sanctum::actingAs($this->bina, []);

    $response = $this->get("/api/v1/staff/{$this->ashaStaff->id}/photo")->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('image/')
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=3600');
});

it('says so when there is no photograph', function () {
    Sanctum::actingAs($this->asha, []);

    // The API's 404 envelope, as for a student without a photograph.
    $this->getJson("/api/v1/staff/{$this->binaStaff->id}/photo")->assertNotFound();
    $this->getJson('/api/v1/staff/999999/photo')->assertNotFound();
});

it('refuses a parent and somebody not signed in', function () {
    Sanctum::actingAs($this->parent, ['students.view']);
    $this->getJson("/api/v1/staff/{$this->ashaStaff->id}/photo")->assertForbidden();

    app('auth')->forgetGuards();
    $this->getJson("/api/v1/staff/{$this->ashaStaff->id}/photo")->assertUnauthorized();
});

it('puts photo_url on the staff list and one staff member', function () {
    Sanctum::actingAs($this->principal, ['staff.view']);

    $rows = collect($this->getJson('/api/v1/staff')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$this->ashaStaff->id]['photo_url'])->toBe(route('api.staff.photo', ['staff' => $this->ashaStaff->id]))
        ->and($rows[$this->binaStaff->id])->toHaveKey('photo_url')
        ->and($rows[$this->binaStaff->id]['photo_url'])->toBeNull();

    $this->getJson("/api/v1/staff/{$this->ashaStaff->id}")->assertOk()
        ->assertJsonPath('data.photo_url', route('api.staff.photo', ['staff' => $this->ashaStaff->id]));
});

it('puts photo_url on each application in the approver\'s list', function () {
    $leave = app(LeaveService::class);
    $casual = $leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 12]);
    $leave->allotYear();
    foreach ([[$this->ashaStaff, '2026-09-11'], [$this->binaStaff, '2026-09-14']] as [$staff, $day]) {
        $leave->apply(['staff_id' => $staff->id, 'leave_type_id' => $casual->id, 'from_date' => $day, 'to_date' => $day], $this->principal->id);
    }

    Sanctum::actingAs($this->principal, ['leave.approve']);

    $items = collect($this->getJson('/api/v1/leave/approvals')->assertOk()->json('data'))->keyBy('staff.id');

    expect($items[$this->ashaStaff->id]['staff']['photo_url'])->toBe(route('api.staff.photo', ['staff' => $this->ashaStaff->id]))
        ->and($items[$this->binaStaff->id]['staff']['photo_url'])->toBeNull();
});
