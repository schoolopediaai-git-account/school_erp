<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| /api/v1/attendance/location/* and /attendance/own (contract §4): the staff
| app's config, its in / out events, and My attendance - only ever the
| token's own staff record.
|
| Wednesday 9 September 2026, school point in Jaipur.
*/

const SLA_API_LAT = 26.9124336;
const SLA_API_LNG = 75.7872709;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 08:04'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->school->forceFill(['latitude' => SLA_API_LAT, 'longitude' => SLA_API_LNG])->save();
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->asha = Staff::factory()->create([
        'school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'first_name' => 'Asha', 'last_name' => 'Verma',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
    ]);

    $this->colleague = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->bharat = Staff::factory()->create([
        'school_id' => $this->school->id, 'user_id' => $this->colleague->id, 'first_name' => 'Bharat', 'status' => 'ACTIVE',
    ]);

    StaffLocationSetting::current()->update(['is_enabled' => true]);

    $this->as = fn (User $user) => Sanctum::actingAs($user, Abilities::for($user));

    $this->event = fn (string $kind, array $extra = []) => array_merge([
        'kind' => $kind,
        'event_time' => now()->toIso8601String(),
        'latitude' => $kind === 'in' ? SLA_API_LAT + 0.0001 : SLA_API_LAT + 0.001,
        'longitude' => SLA_API_LNG,
        'accuracy_m' => 15,
        'is_mock_location' => false,
        'device_model' => 'Redmi Note 12',
        'os_version' => 'Android 14',
        'app_version' => '1.40.0',
        'device_id' => 'phone-1',
        'source' => 'geofence',
        'nonce' => (string) Str::uuid(),
    ], $extra);
});

it('gives the staff app its config', function () {
    ($this->as)($this->teacher);

    $this->getJson('/api/v1/attendance/location/config')
        ->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.location_set', true)
        ->assertJsonPath('data.school_latitude', SLA_API_LAT)
        ->assertJsonPath('data.allowed_distance_m', 50)
        ->assertJsonPath('data.exit_buffer_m', 30)
        ->assertJsonPath('data.out_after_minutes', 5)
        ->assertJsonPath('data.window_start', '00:00')
        ->assertJsonPath('data.window_end', '23:59')
        ->assertJsonPath('data.school_start', '08:00')
        ->assertJsonPath('data.school_end', '14:30')
        ->assertJsonPath('data.is_staff', true)
        ->assertJsonPath('data.closed_today', false)
        ->assertJsonPath('data.server_time', '2026-09-09T08:04:00+05:30');
});

it('says a parent is not staff, and the switch is off without a school point', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    ($this->as)($parent);
    $this->getJson('/api/v1/attendance/location/config')->assertOk()->assertJsonPath('data.is_staff', false);

    $this->school->forceFill(['latitude' => null, 'longitude' => null])->save();
    app(SchoolContext::class)->forget();
    ($this->as)($this->teacher);
    $this->getJson('/api/v1/attendance/location/config')
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.location_set', false)
        ->assertJsonPath('data.school_latitude', null);
});

it('needs a token', function () {
    $this->getJson('/api/v1/attendance/location/config')->assertUnauthorized();
    $this->postJson('/api/v1/attendance/location/events', [])->assertUnauthorized();
    $this->getJson('/api/v1/attendance/own')->assertUnauthorized();
});

it('takes the events, answers each, and gives today’s line', function () {
    ($this->as)($this->teacher);
    $in = ($this->event)('in');

    $response = $this->postJson('/api/v1/attendance/location/events', ['events' => [$in]], ['REMOTE_ADDR' => '203.0.113.7'])
        ->assertOk()
        ->assertJsonPath('data.results.0.nonce', $in['nonce'])
        ->assertJsonPath('data.results.0.result', 'accepted')
        ->assertJsonPath('data.results.0.reason', null)
        ->assertJsonPath('data.today.status', 'P')
        ->assertJsonPath('data.today.check_in', '08:04')
        ->assertJsonPath('data.today.inside', true)
        ->assertJsonPath('data.today.message', 'In since 08:04 · Present');

    expect(StaffLocationEvent::query()->sole()->ip_address)->toBe('203.0.113.7');

    // The same call again (a retry): the same answer, nothing saved twice.
    $this->postJson('/api/v1/attendance/location/events', ['events' => [$in]])
        ->assertOk()
        ->assertJsonPath('data.results.0.result', 'accepted');
    expect(StaffLocationEvent::query()->count())->toBe(1);
});

it('ignores any staff or user id in the body', function () {
    ($this->as)($this->teacher);

    $this->postJson('/api/v1/attendance/location/events', [
        'staff_id' => $this->bharat->id,
        'user_id' => $this->colleague->id,
        'events' => [($this->event)('in', ['staff_id' => $this->bharat->id, 'user_id' => $this->colleague->id])],
    ])->assertOk();

    expect(StaffLocationEvent::query()->sole()->only(['staff_id', 'user_id']))->toBe(['staff_id' => $this->asha->id, 'user_id' => $this->teacher->id])
        ->and(StaffAttendance::query()->where('staff_id', $this->bharat->id)->exists())->toBeFalse();
});

it('refuses a badly shaped batch with 422', function () {
    ($this->as)($this->teacher);

    $this->postJson('/api/v1/attendance/location/events', ['events' => []])->assertStatus(422);
    $this->postJson('/api/v1/attendance/location/events', ['events' => [($this->event)('sideways')]])->assertStatus(422);
    $this->postJson('/api/v1/attendance/location/events', ['events' => [($this->event)('in', ['latitude' => 'north'])]])->assertStatus(422);

    $many = array_map(fn () => ($this->event)('in'), range(1, 51));
    $this->postJson('/api/v1/attendance/location/events', ['events' => $many])->assertStatus(422);

    $twice = ($this->event)('in');
    $this->postJson('/api/v1/attendance/location/events', ['events' => [$twice, $twice]])->assertStatus(422);

    expect(StaffLocationEvent::query()->count())->toBe(0);
});

it('answers each event of a batch on its own', function () {
    ($this->as)($this->teacher);

    $this->postJson('/api/v1/attendance/location/events', ['events' => [
        ($this->event)('in', ['is_mock_location' => true]),
        ($this->event)('in'),
    ]])
        ->assertOk()
        ->assertJsonPath('data.results.0.result', 'refused')
        ->assertJsonPath('data.results.1.result', 'accepted');
});

it('reads My attendance for the token’s own staff record only', function () {
    ($this->as)($this->teacher);
    $this->postJson('/api/v1/attendance/location/events', ['events' => [($this->event)('in')]])->assertOk();
    $this->travelTo(Carbon::parse('2026-09-09 13:10'));
    $this->postJson('/api/v1/attendance/location/events', ['events' => [($this->event)('out')]])->assertOk();

    StaffAttendance::query()->create([
        'school_id' => $this->school->id, 'staff_id' => $this->bharat->id, 'date' => '2026-09-08', 'status' => 'A',
    ]);

    $response = $this->getJson('/api/v1/attendance/own?month=2026-09&staff_id='.$this->bharat->id)
        ->assertOk()
        ->assertJsonPath('data.month', '2026-09')
        ->assertJsonPath('data.staff.id', $this->asha->id)
        ->assertJsonPath('data.staff.name', $this->asha->fullName())
        ->assertJsonCount(30, 'data.days')
        ->assertJsonPath('data.totals.P', 1)
        ->assertJsonPath('data.totals.A', 0);

    $day = collect($response->json('data.days'))->firstWhere('date', '2026-09-09');
    expect($day)->toMatchArray([
        'status' => 'P', 'status_label' => 'Present', 'check_in' => '08:04', 'check_out' => '13:10',
        'check_out_auto' => false, 'check_in_sent_late' => false, 'source' => 'location',
    ])->and($day['events'])->toBe([
        ['kind' => 'in', 'time' => '08:04', 'sent_late' => false],
        ['kind' => 'out', 'time' => '13:10', 'sent_late' => false],
    ])->and(collect($response->json('data.days'))->firstWhere('date', '2026-09-06')['closed'])->not->toBeNull();

    // Bharat reads his own, never Asha's.
    ($this->as)($this->colleague);
    $this->getJson('/api/v1/attendance/own?month=2026-09')
        ->assertOk()
        ->assertJsonPath('data.staff.id', $this->bharat->id)
        ->assertJsonPath('data.totals.A', 1)
        ->assertJsonPath('data.totals.P', 0);
});

it('refuses My attendance without the tick, and to a login with no staff record', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    ($this->as)($parent);
    $this->getJson('/api/v1/attendance/own')->assertForbidden();

    Sanctum::actingAs($this->teacher, array_values(array_diff(Abilities::for($this->teacher), ['attendance.own'])));
    $this->getJson('/api/v1/attendance/own')->assertForbidden();

    ($this->as)($this->teacher);
    $this->getJson('/api/v1/attendance/own?month=2026-13')->assertStatus(422);
});
