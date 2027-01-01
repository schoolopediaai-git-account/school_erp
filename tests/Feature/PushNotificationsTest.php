<?php

use App\Jobs\SendPushMessages;
use App\Models\AcademicSession;
use App\Models\AttendancePush;
use App\Models\ChildLeaveRequest;
use App\Models\ClassTeacher;
use App\Models\Device;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\User;
use App\Notifications\ChildLeaveDecided;
use App\Services\AttendanceService;
use App\Services\LoginControlService;
use App\Services\StudentService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\SendReport;
use Laravel\Sanctum\Sanctum;

/*
| Push notifications to the phone app (Firebase Cloud Messaging): the
| devices API, the push beside the bell for the notifications that have one,
| the daily attendance push to parents, and cleaning up tokens Firebase no
| longer knows. Firebase itself is never called: Messaging is replaced by a
| fake that records what would have gone out.
|
| Wednesday 14 October 2026, 09:00 in Kolkata.
*/

const PUSH_PARENT_ASK = ['attendance.child-leave.ask'];
const PUSH_TEACHER = ['attendance.child-leave', 'attendance.mark', 'attendance.mark:edit'];

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-14 09:00:00'));
    Storage::fake(config('uploads.disk', 'local'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);

    foreach ([$this->a, $this->b] as $section) {
        $this->six->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $teacherRole = Role::where('code', 'teacher')->firstOrFail();
    $this->asha = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $teacherRole->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $teacherRole->id, 'user_id' => $this->asha->id,
    ]);
    foreach ([$this->a, $this->b] as $section) {
        ClassTeacher::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'school_class_id' => $this->six->id, 'section_id' => $section->id, 'staff_id' => $staff->id,
        ]);
    }

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $child = fn (Section $section, array $overrides = []) => app(StudentService::class)->admit(array_merge([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $section->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'mother_name' => 'Ranu Das',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Subodh Das', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $overrides), $this->admin->id);

    $this->tushar = $child($this->a);
    $this->ravi = $child($this->b, [
        'first_name' => 'Ravi', 'last_name' => 'Sen', 'father_name' => 'Ravi Sen Sr', 'father_mobile' => '9830000002',
        'mother_name' => 'Rita Sen', 'emergency_name' => 'Ravi Sen Sr', 'emergency_mobile' => '9830000002',
    ]);

    $parentRole = Role::where('code', 'parent')->value('id');
    $this->parent = User::factory()->create(['name' => 'Subodh Das', 'role_id' => $parentRole]);
    $this->tushar->fresh()->family->father->update(['user_id' => $this->parent->id]);
    $this->raviParent = User::factory()->create(['name' => 'Ravi Sen Sr', 'role_id' => $parentRole]);
    $this->ravi->fresh()->family->father->update(['user_id' => $this->raviParent->id]);

    app(TeachingScope::class)->forget();

    // Push on, with a key file for the same project. Never a real key.
    $key = storage_path('framework/testing/push-test-key.json');
    @mkdir(dirname($key), 0777, true);
    file_put_contents($key, json_encode(['type' => 'service_account', 'project_id' => 'erp-push-test']));
    config([
        'push.enabled' => true,
        'push.project_id' => 'erp-push-test',
        'firebase.projects.app.credentials' => $key,
    ]);
    Push::forget();

    // The fake Firebase: records every message, fails the tokens it is told to.
    $this->sent = [];
    $this->failWith = [];
    $this->batches = 0;
    $fake = Mockery::mock(Messaging::class);
    $fake->shouldReceive('sendAll')->andReturnUsing(function (array $messages) {
        $this->batches++;

        return MulticastSendReport::withItems(array_map(function (CloudMessage $message) {
            $payload = $message->jsonSerialize();
            $token = $payload['token'];
            $target = MessageTarget::with('token', $token);

            if (isset($this->failWith[$token])) {
                return SendReport::failure($target, $this->failWith[$token], $message);
            }

            $this->sent[] = $payload;

            return SendReport::success($target, ['name' => 'projects/erp-push-test/messages/1'], $message);
        }, $messages));
    });
    $this->app->instance(Messaging::class, $fake);
});

afterEach(function () {
    Push::forget();
});

function pushPhone(User $user, string $token): Device
{
    return Device::create(['user_id' => $user->id, 'token' => $token, 'platform' => 'android', 'last_seen_at' => now()]);
}

/** @return list<array<string, mixed>> */
function pushesOfType(string $type): array
{
    return array_values(array_filter(test()->sent, fn (array $m) => ($m['data']['type'] ?? null) === $type));
}

function pushLeaveNote(string $from = '2026-10-12', string $to = '2026-10-13'): ChildLeaveRequest
{
    Sanctum::actingAs(test()->parent, PUSH_PARENT_ASK);
    $id = test()->postJson('/api/v1/child-leave', [
        'student_id' => test()->tushar->id, 'from_date' => $from, 'to_date' => $to, 'reason' => 'Fever, the doctor said rest.',
    ])->assertCreated()->json('data.id');
    app(TeachingScope::class)->forget();

    return ChildLeaveRequest::findOrFail($id);
}

// ---------------------------------------------------------------- devices API

it('registers a phone, and registering the same token again updates the row', function () {
    Sanctum::actingAs($this->parent, []);

    $this->postJson('/api/v1/devices', ['token' => 'tok-A:1', 'platform' => 'android', 'app_version' => '1.0.0+1'])
        ->assertNoContent();
    $this->travel(5)->minutes();
    $this->postJson('/api/v1/devices', ['token' => 'tok-A:1', 'platform' => 'android', 'app_version' => '1.0.1+2'])
        ->assertNoContent();

    $device = Device::sole();
    expect($device->user_id)->toBe($this->parent->id)
        ->and($device->platform)->toBe('android')
        ->and($device->app_version)->toBe('1.0.1+2')
        ->and($device->last_seen_at->toDateTimeString())->toBe('2026-10-14 03:35:00');
});

it('moves a token to whoever signs in on the phone now', function () {
    pushPhone($this->parent, 'shared-phone');

    Sanctum::actingAs($this->raviParent, []);
    $this->postJson('/api/v1/devices', ['token' => 'shared-phone', 'platform' => 'android'])->assertNoContent();

    expect(Device::sole()->user_id)->toBe($this->raviParent->id)
        ->and(Device::sole()->app_version)->toBeNull();
});

it('validates the body', function () {
    Sanctum::actingAs($this->parent, []);

    $this->postJson('/api/v1/devices', ['platform' => 'android'])
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('token');
    $this->postJson('/api/v1/devices', ['token' => 'x', 'platform' => 'windows'])
        ->assertStatus(422)->assertJsonValidationErrors('platform');
    $this->postJson('/api/v1/devices', ['token' => str_repeat('a', 513), 'platform' => 'android'])
        ->assertStatus(422)->assertJsonValidationErrors('token');
    $this->postJson('/api/v1/devices', ['token' => 'x', 'platform' => 'ios', 'app_version' => str_repeat('1', 33)])
        ->assertStatus(422)->assertJsonValidationErrors('app_version');

    expect(Device::count())->toBe(0);
});

it('forgets only the caller’s own phone; anybody else’s token is a 404', function () {
    pushPhone($this->parent, 'mine:1');
    pushPhone($this->raviParent, 'theirs:2');

    Sanctum::actingAs($this->parent, []);
    $this->deleteJson('/api/v1/devices/theirs:2')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->deleteJson('/api/v1/devices/never-registered')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->deleteJson('/api/v1/devices/mine:1')->assertNoContent();

    expect(Device::pluck('token')->all())->toBe(['theirs:2']);
});

it('needs a token', function () {
    $this->postJson('/api/v1/devices', ['token' => 'x', 'platform' => 'android'])->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    $this->deleteJson('/api/v1/devices/x')->assertUnauthorized();
});

it('forgets every phone on sign-out everywhere, and when the login is blocked', function () {
    pushPhone($this->parent, 'p1');
    pushPhone($this->parent, 'p2');
    pushPhone($this->raviParent, 'r1');

    Sanctum::actingAs($this->parent, []);
    $this->deleteJson('/api/v1/auth/logout/all')->assertOk();
    expect(Device::pluck('token')->all())->toBe(['r1']);

    app(LoginControlService::class)->block($this->raviParent, 'Left the school', $this->admin);
    expect(Device::count())->toBe(0);
});

// ---------------------------------------------------------- notification push

it('pushes an approved leave request to every phone of the parent, and still rings the bell', function () {
    pushPhone($this->parent, 'dad-phone');
    pushPhone($this->parent, 'dad-tablet');
    pushPhone($this->raviParent, 'other-family');

    $note = pushLeaveNote();

    Sanctum::actingAs($this->asha, PUSH_TEACHER);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertOk();

    $pushes = pushesOfType('child-leave.decided');
    expect($pushes)->toHaveCount(2)
        ->and(collect($pushes)->pluck('token')->sort()->values()->all())->toBe(['dad-phone', 'dad-tablet']);

    expect($pushes[0]['notification'])->toBe(['title' => 'Leave request approved', 'body' => 'Tushar’s leave request was approved.'])
        ->and($pushes[0]['data'])->toBe(['route' => '/more/child-leave', 'type' => 'child-leave.decided', 'id' => (string) $note->id])
        ->and($pushes[0]['android']['priority'])->toBe('high')
        ->and($pushes[0]['android']['notification']['channel_id'])->toBe('erp_default');

    // The bell is unchanged.
    expect($this->parent->notifications()->sole()->type)->toBe(ChildLeaveDecided::class);
});

it('sends nothing to Firebase when push is off', function () {
    config(['push.enabled' => false]);
    Push::forget();
    pushPhone($this->parent, 'dad-phone');

    $note = pushLeaveNote();
    Sanctum::actingAs($this->asha, PUSH_TEACHER);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertOk();
    $this->postJson('/api/v1/attendance/section', ['class' => 'VI', 'section' => 'A', 'date' => '2026-10-14', 'marks' => [
        $this->tushar->id => ['status' => 'A'],
    ]])->assertOk();

    expect($this->batches)->toBe(0)
        ->and(AttendancePush::count())->toBe(0)
        ->and($this->parent->notifications()->count())->toBe(1);
});

it('sends nothing when the key file is for another Firebase project', function () {
    config(['push.project_id' => 'some-other-project']);
    Push::forget();
    pushPhone($this->parent, 'dad-phone');

    $note = pushLeaveNote();
    Sanctum::actingAs($this->asha, PUSH_TEACHER);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertOk();

    expect($this->batches)->toBe(0);
});

it('reads a relative key file path from the project folder, as a web request from public/ does', function () {
    config(['firebase.projects.app.credentials' => 'storage/framework/testing/push-test-key.json']);
    Push::forget();
    $cwd = getcwd();
    chdir(public_path());

    try {
        expect(app(Push::class)->enabled())->toBeTrue();
    } finally {
        chdir($cwd);
    }
});

it('sends the push without the queue, even on the database queue - the host has no worker', function () {
    config(['queue.default' => 'database']);
    pushPhone($this->parent, 'dad-phone');

    $note = pushLeaveNote();
    Sanctum::actingAs($this->asha, PUSH_TEACHER);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertOk();

    expect(pushesOfType('child-leave.decided'))->toHaveCount(1)
        ->and(DB::table('jobs')->where('payload', 'like', '%SendPushMessages%')->count())->toBe(0);
});

it('tells the parents of the section when homework is set, and not again when it is changed', function () {
    pushPhone($this->parent, 'dad-phone');
    pushPhone($this->raviParent, 'ravi-dad-phone');

    Sanctum::actingAs($this->asha, ['homework.view', 'homework.view:add', 'homework.view:edit']);
    $id = $this->postJson('/api/v1/homework', [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'title' => 'Fractions, exercise 4.2', 'due_on' => '2026-10-16',
    ])->assertCreated()->json('data.id');

    // VI A's parent only: Ravi is in VI B.
    $pushes = pushesOfType('homework.set');
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]['token'])->toBe('dad-phone')
        ->and($pushes[0]['notification']['title'])->toBe('New homework')
        ->and($pushes[0]['notification']['body'])->toBe('Fractions, exercise 4.2')
        ->and($pushes[0]['data']['route'])->toBe('/more/homework')
        ->and($pushes[0]['data']['id'])->toBe((string) $id);

    $bell = $this->parent->notifications()->sole();
    expect($bell->data['kind'])->toBe('homework.set')
        ->and($bell->data['homework_id'])->toBe($id)
        ->and($bell->data['body'])->toContain('due 16/10/2026')
        ->and($this->raviParent->notifications()->count())->toBe(0);

    $this->postJson("/api/v1/homework/{$id}", [
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'title' => 'Fractions, exercise 4.2 and 4.3', 'due_on' => '2026-10-17',
    ])->assertOk();

    expect(pushesOfType('homework.set'))->toHaveCount(1)
        ->and($this->parent->notifications()->count())->toBe(1);
});

it('deletes a device Firebase no longer knows, and keeps one that failed for another reason', function () {
    pushPhone($this->parent, 'uninstalled');
    pushPhone($this->parent, 'unregistered');
    pushPhone($this->parent, 'busy-server');
    pushPhone($this->parent, 'fine');

    $this->failWith = [
        'uninstalled' => NotFound::becauseTokenNotFound('uninstalled'),
        'unregistered' => new InvalidMessage('Requested entity was not found. UNREGISTERED'),
        'busy-server' => new ServerError('The service is currently unavailable.'),
    ];

    (new SendPushMessages([[
        'user_id' => $this->parent->id, 'title' => 'T', 'body' => 'B', 'route' => '/notices', 'type' => 'notice.published', 'id' => '1', 'extra' => [],
    ]]))->handle(app(\App\Support\Push\PushSender::class));

    expect(Device::pluck('token')->sort()->values()->all())->toBe(['busy-server', 'fine'])
        ->and(collect($this->sent)->pluck('token')->all())->toBe(['fine']);
});

// ------------------------------------------------------- daily attendance push

it('tells a parent their child’s attendance once a day, through the API register', function () {
    pushPhone($this->parent, 'dad-phone');
    pushPhone($this->raviParent, 'other-family');

    Sanctum::actingAs($this->asha, PUSH_TEACHER);
    $this->postJson('/api/v1/attendance/section', ['class' => 'VI', 'section' => 'A', 'date' => '2026-10-14', 'marks' => [
        $this->tushar->id => ['status' => 'A'],
    ]])->assertOk();

    $pushes = pushesOfType('attendance');
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]['token'])->toBe('dad-phone')
        ->and($pushes[0]['notification'])->toBe(['title' => 'Attendance', 'body' => 'Tushar was marked absent today.'])
        ->and($pushes[0]['data'])->toBe(['date' => '2026-10-14', 'route' => '/child/attendance', 'type' => 'attendance', 'id' => (string) $this->tushar->id]);

    // Not a bell entry.
    expect($this->parent->notifications()->count())->toBe(0);
});

it('sends nothing for the same status again, and a correction when it changes', function () {
    pushPhone($this->parent, 'dad-phone');
    $service = app(AttendanceService::class);

    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-14'), [$this->tushar->id => ['status' => 'A']], $this->asha->id);
    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-14'), [$this->tushar->id => ['status' => 'A']], $this->asha->id);
    expect(pushesOfType('attendance'))->toHaveCount(1);

    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-14'), [$this->tushar->id => ['status' => 'P']], $this->asha->id);
    $pushes = pushesOfType('attendance');
    expect($pushes)->toHaveCount(2)
        ->and($pushes[1]['notification']['body'])->toBe('Correction: Tushar was marked present today.');

    // A day before today says which day.
    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-13'), [$this->tushar->id => ['status' => 'H']], $this->asha->id);
    expect(pushesOfType('attendance')[2]['notification']['body'])->toBe('Tushar was marked on half day on 13/10/2026.');
});

it('sends no attendance push for a Leave the approved leave request wrote', function () {
    pushPhone($this->parent, 'dad-phone');

    $note = pushLeaveNote('2026-10-14', '2026-10-14');
    Sanctum::actingAs($this->asha, PUSH_TEACHER);
    $this->postJson('/api/v1/child-leave/'.$note->id.'/approve')->assertOk();

    $this->postJson('/api/v1/attendance/section', ['class' => 'VI', 'section' => 'A', 'date' => '2026-10-14', 'marks' => []])->assertOk();

    expect(pushesOfType('attendance'))->toBe([])
        ->and(pushesOfType('child-leave.decided'))->toHaveCount(1);
});

it('sends no attendance push to a parent without the app on a phone', function () {
    $service = app(AttendanceService::class);
    $service->saveSection($this->six, $this->a, Carbon::parse('2026-10-14'), [$this->tushar->id => ['status' => 'A']], $this->asha->id);

    expect($this->batches)->toBe(0)
        ->and(AttendancePush::count())->toBe(0);
});
