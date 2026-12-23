<?php

use App\Models\AcademicSession;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffAttendanceChange;
use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\LeaveService;
use App\Services\StaffLocation\SchoolGeo;
use App\Services\StaffLocation\StaffDayStatus;
use App\Services\StaffLocation\StaffLocationEventService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Schedule\DailyTasks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/*
| Staff attendance by location (staff-location-attendance-plan.md §7.2,
| contract §3): the in / out events the staff app sends, the day rebuilt from
| the accepted ones, what is refused or ignored and why, the manual register
| winning, and the two daily tasks.
|
| Wednesday 9 September 2026. School 08:00-14:30, grace 10 minutes, Half day
| after 10:00, an in counts until 14:30 (an out all day), allowed distance
| 50 m + 30 m buffer.
*/

const SLA_LAT = 26.9124336;
const SLA_LNG = 75.7872709;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 07:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->school->forceFill(['latitude' => SLA_LAT, 'longitude' => SLA_LNG])->save();
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'user_id' => $this->user->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
    ]);

    $this->settings = StaffLocationSetting::current();
    $this->settings->update(['is_enabled' => true]);

    $this->service = app(StaffLocationEventService::class);

    // One event; online unless event_time is given. ~11 m from the school
    // for an in, ~111 m for an out.
    $this->event = fn (string $kind, array $extra = []) => array_merge([
        'kind' => $kind,
        'event_time' => now()->toIso8601String(),
        'latitude' => $kind === 'in' ? SLA_LAT + 0.0001 : SLA_LAT + 0.001,
        'longitude' => SLA_LNG,
        'accuracy_m' => 12.5,
        'is_mock_location' => false,
        'device_model' => 'Redmi Note 12',
        'os_version' => 'Android 14',
        'app_version' => '1.40.0',
        'device_id' => 'phone-1',
        'source' => 'geofence',
        'nonce' => (string) Str::uuid(),
    ], $extra);

    // Send one event at a clock time; returns its result.
    $this->at = function (string $time, string $kind, array $extra = []) {
        $this->travelTo(Carbon::parse("2026-09-09 {$time}"));

        return $this->service->record($this->user, [($this->event)($kind, $extra)], '203.0.113.7')[0];
    };

    $this->day = fn () => StaffAttendance::query()->where('staff_id', $this->staff->id)->where('date', '2026-09-09')->first();
});

// ------------------------------------------------------------------ rules

it('measures the distance from the school point', function () {
    expect(SchoolGeo::distanceM($this->school, SLA_LAT, SLA_LNG))->toBe(0)
        ->and(SchoolGeo::distanceM($this->school, SLA_LAT + 0.001, SLA_LNG))->toBeBetween(110, 112)
        ->and(SchoolGeo::distanceM(new School, SLA_LAT, SLA_LNG))->toBeNull();
});

it('works out Present, Late and Half day from the check-in', function () {
    $s = $this->settings;
    $at = fn (string $t) => Carbon::parse("2026-09-09 {$t}");

    expect(StaffDayStatus::forCheckIn($at('07:40'), $s))->toBe('P')
        ->and(StaffDayStatus::forCheckIn($at('08:10'), $s))->toBe('P')
        ->and(StaffDayStatus::forCheckIn($at('08:11'), $s))->toBe('L')
        ->and(StaffDayStatus::forCheckIn($at('10:00'), $s))->toBe('H');

    $s->mark_late = false;
    expect(StaffDayStatus::forCheckIn($at('09:30'), $s))->toBe('P');

    $s->half_day_if_checkout_before = '12:00:00';
    expect(StaffDayStatus::afterCheckOut('P', $at('11:59'), $s))->toBe('H')
        ->and(StaffDayStatus::afterCheckOut('P', $at('12:00'), $s))->toBe('P')
        ->and(StaffDayStatus::afterCheckOut('LV', $at('11:00'), $s))->toBe('LV');
});

it('checks the timings on the settings row', function () {
    $s = $this->settings;
    expect($s->timingErrors())->toBe([]);

    $s->half_day_after = '15:00:00';
    expect($s->timingErrors())->not->toBe([]);

    $s->half_day_after = '10:00:00';
    $s->half_day_if_checkout_before = '07:00:00';
    expect($s->timingErrors())->toHaveCount(1);

    [$from, $to] = $s->windowFor(Carbon::parse('2026-09-09'));
    expect($from->format('H:i'))->toBe('00:00')->and($to->format('H:i'))->toBe('14:30');
});

it('gives Early in, Early out and Late out badges against the school timings', function () {
    $mark = fn (?string $in, ?string $out, bool $auto = false) => new StaffAttendance(['check_in' => $in, 'check_out' => $out, 'check_out_auto' => $auto]);
    $none = ['early_in' => false, 'early_out' => false, 'late_out' => false];

    expect($this->settings->timeBadges(null))->toBe($none)
        ->and($this->settings->timeBadges($mark('07:40:00', '13:00:00')))->toBe(['early_in' => true, 'early_out' => true, 'late_out' => false])
        ->and($this->settings->timeBadges($mark('08:00:00', '14:30:00')))->toBe($none)
        ->and($this->settings->timeBadges($mark('08:05:00', '16:10:00')))->toBe(['early_in' => false, 'early_out' => false, 'late_out' => true])
        // The automatic check-out is never Early or Late out.
        ->and($this->settings->timeBadges($mark('08:05:00', '15:00:00', true)))->toBe($none);
});

// ------------------------------------------------------------------ the day

it('marks an early in and a late out, and ignores the in of a staff member coming home near the school', function () {
    expect(($this->at)('06:40', 'in')['result'])->toBe('accepted');
    expect(($this->at)('16:20', 'out')['result'])->toBe('accepted');

    $day = ($this->day)();
    expect($day->check_in)->toBe('06:40:00')->and($day->check_out)->toBe('16:20:00')
        ->and($this->settings->timeBadges($day))->toBe(['early_in' => true, 'early_out' => false, 'late_out' => true]);

    // Home near the school in the evening, out again at night: neither counts.
    expect(($this->at)('19:00', 'in')['result'])->toBe('ignored')
        ->and(($this->at)('21:00', 'out')['result'])->toBe('ignored')
        ->and(($this->day)()->check_out)->toBe('16:20:00');
});

it('marks a check-in on time as Present from a location event', function () {
    $result = ($this->at)('08:05', 'in');

    $day = ($this->day)();
    expect($result['result'])->toBe('accepted')
        ->and($day->status)->toBe('P')
        ->and($day->checkIn())->toBe('08:05')
        ->and($day->check_out)->toBeNull()
        ->and($day->source)->toBe('location');

    $event = StaffLocationEvent::query()->sole();
    expect($event->staff_attendance_id)->toBe($day->id)
        ->and($event->ip_address)->toBe('203.0.113.7')
        ->and($event->device_model)->toBe('Redmi Note 12')
        ->and($event->distance_m)->toBeLessThanOrEqual(50)
        ->and($event->sent_late)->toBeFalse();
});

it('marks Late after the grace, Present when Mark Late is off, and Half day after Half day after', function () {
    ($this->at)('08:20', 'in');
    expect(($this->day)()->status)->toBe('L');

    StaffAttendance::query()->delete();
    StaffLocationEvent::query()->delete();
    $this->settings->update(['mark_late' => false]);
    ($this->at)('08:20', 'in');
    expect(($this->day)()->status)->toBe('P');

    StaffAttendance::query()->delete();
    StaffLocationEvent::query()->delete();
    ($this->at)('10:30', 'in');
    expect(($this->day)()->status)->toBe('H');
});

it('makes the day Half day when the last out is before Half day if check-out before', function () {
    $this->settings->update(['half_day_if_checkout_before' => '12:00:00']);

    ($this->at)('08:05', 'in');
    ($this->at)('11:00', 'out');
    expect(($this->day)()->status)->toBe('H')->and(($this->day)()->checkOut())->toBe('11:00');

    // Came back and left after 12:00: the last out decides.
    ($this->at)('11:30', 'in');
    ($this->at)('13:00', 'out');
    expect(($this->day)()->status)->toBe('P')->and(($this->day)()->checkOut())->toBe('13:00');
});

it('keeps one row for many ins and outs: first in, last out, and an in after an out clears the check-out', function () {
    ($this->at)('08:02', 'in');
    ($this->at)('10:15', 'out');
    expect(($this->day)()->checkOut())->toBe('10:15');

    ($this->at)('10:40', 'in');
    expect(($this->day)()->check_out)->toBeNull();

    ($this->at)('13:50', 'out');

    $day = ($this->day)();
    expect(StaffAttendance::query()->count())->toBe(1)
        ->and($day->checkIn())->toBe('08:02')
        ->and($day->checkOut())->toBe('13:50')
        ->and($day->status)->toBe('P')
        ->and(StaffLocationEvent::query()->where('staff_attendance_id', $day->id)->count())->toBe(4);
});

it('puts an event sent late in its right place by its own time', function () {
    ($this->at)('09:00', 'in');
    expect(($this->day)()->status)->toBe('L');

    // A second phone was offline at 08:02 and sends at 09:30.
    $this->travelTo(Carbon::parse('2026-09-09 09:30'));
    $late = $this->service->record($this->user, [($this->event)('in', [
        'event_time' => '2026-09-09T08:02:00+05:30', 'device_id' => 'phone-2',
    ])], null)[0];

    $day = ($this->day)();
    expect($late['result'])->toBe('accepted')
        ->and($day->checkIn())->toBe('08:02')
        ->and($day->status)->toBe('P')
        ->and($day->check_in_sent_late)->toBeTrue()
        ->and(StaffLocationEvent::query()->where('event_time', '2026-09-09 08:02:00')->value('sent_late'))->toBeTrue();

    // An out at 13:00, then a late in from 12:00: the last event is still the out.
    ($this->at)('13:00', 'out');
    $this->travelTo(Carbon::parse('2026-09-09 13:20'));
    $this->service->record($this->user, [($this->event)('in', ['event_time' => '2026-09-09T12:00:00+05:30', 'device_id' => 'phone-2'])], null);
    expect(($this->day)()->checkOut())->toBe('13:00');
});

it('refuses a late event from before the phone’s last on-time event', function () {
    ($this->at)('09:00', 'in');

    $this->travelTo(Carbon::parse('2026-09-09 09:30'));
    $result = $this->service->record($this->user, [($this->event)('in', ['event_time' => '2026-09-09T08:02:00+05:30'])], null)[0];

    expect($result['result'])->toBe('refused')
        ->and($result['reason'])->toContain('clock')
        ->and(($this->day)()->checkIn())->toBe('09:00');
});

it('refuses a late event older than 7 days', function () {
    $this->travelTo(Carbon::parse('2026-09-09 09:00'));
    $result = $this->service->record($this->user, [($this->event)('in', ['event_time' => '2026-09-01T08:00:00+05:30', 'device_id' => null])], null)[0];

    expect($result['result'])->toBe('refused')->and($result['reason'])->toContain('7 days');
});

it('leaves a day marked by hand alone and only logs the event', function () {
    app(AttendanceService::class)->saveStaff(Carbon::parse('2026-09-09'), [$this->staff->id => ['status' => 'OD', 'remark' => 'Board meeting']]);

    $result = ($this->at)('08:05', 'in');

    $day = ($this->day)();
    expect($result['result'])->toBe('accepted')
        ->and($result['reason'])->toContain('marked by the school')
        ->and($day->status)->toBe('OD')
        ->and($day->check_in)->toBeNull()
        ->and($day->source)->toBe('manual')
        ->and(StaffLocationEvent::query()->value('staff_attendance_id'))->toBe($day->id);
});

it('waits for an in before an out makes a day', function () {
    ($this->at)('09:00', 'out');
    expect(($this->day)())->toBeNull();

    $this->travelTo(Carbon::parse('2026-09-09 09:20'));
    $this->service->record($this->user, [($this->event)('in', ['event_time' => '2026-09-09T08:00:00+05:30', 'device_id' => 'phone-2'])], null);

    $day = ($this->day)();
    expect($day->checkIn())->toBe('08:00')
        ->and($day->checkOut())->toBe('09:00')
        ->and(StaffLocationEvent::query()->whereNull('staff_attendance_id')->count())->toBe(0);
});

// ------------------------------------------------------------------ refused / ignored

it('refuses events when the switch is off, there is no school point, a mock location or a weak reading', function () {
    $this->settings->update(['is_enabled' => false]);
    expect(($this->at)('08:05', 'in'))->toMatchArray(['result' => 'refused'])
        ->and(StaffLocationEvent::query()->latest('id')->value('reason'))->toContain('switched off');

    $this->settings->update(['is_enabled' => true]);
    $this->school->forceFill(['latitude' => null, 'longitude' => null])->save();
    app(SchoolContext::class)->forget();
    expect(($this->at)('08:06', 'in')['reason'])->toContain('location is not set');

    $this->school->forceFill(['latitude' => SLA_LAT, 'longitude' => SLA_LNG])->save();
    app(SchoolContext::class)->forget();
    expect(($this->at)('08:07', 'in', ['is_mock_location' => true])['reason'])->toContain('mock')
        ->and(($this->at)('08:08', 'in', ['accuracy_m' => 150])['reason'])->toContain('too weak');

    expect(($this->day)())->toBeNull()
        ->and(StaffLocationEvent::query()->where('result', 'refused')->count())->toBe(4);
});

it('ignores an in after school end, an out after it with no in, a holiday, an in from outside the area and an out still inside it', function () {
    expect(($this->at)('15:00', 'in'))->toMatchArray(['result' => 'ignored'])
        ->and(StaffLocationEvent::query()->latest('id')->value('reason'))->toContain('after school end time (14:30)')
        ->and(($this->at)('16:00', 'out')['reason'])->toContain('with no in before it');
    StaffLocationEvent::query()->delete();

    // ~67 m: not inside 50 m for an in, not beyond 80 m for an out.
    expect(($this->at)('08:00', 'in', ['latitude' => SLA_LAT + 0.0006])['reason'])->toContain('Outside the school area');

    ($this->at)('08:05', 'in');
    $out = ($this->at)('12:00', 'out', ['latitude' => SLA_LAT + 0.0006]);
    expect($out['result'])->toBe('ignored')
        ->and($out['reason'])->toContain('Still inside the school area')
        ->and(($this->day)()->check_out)->toBeNull();

    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-10', 'name' => 'Staff picnic', 'applies_to' => Holiday::APPLIES_STAFF]);
    $this->travelTo(Carbon::parse('2026-09-10 08:00'));
    $holiday = $this->service->record($this->user, [($this->event)('in')], null)[0];
    expect($holiday['result'])->toBe('ignored')->and($holiday['reason'])->toContain('Staff picnic')
        ->and(StaffAttendance::query()->where('date', '2026-09-10')->exists())->toBeFalse();
});

it('ignores approved full-day leave and marks Half day on approved half-day leave', function () {
    $leave = app(LeaveService::class);
    $casual = $leave->saveType(['code' => 'CL', 'name' => 'Casual leave', 'days_per_year' => 6, 'is_paid' => true, 'half_day_allowed' => true]);
    $request = LeaveRequest::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->staff->id, 'leave_type_id' => $casual->id,
        'from_date' => '2026-09-09', 'to_date' => '2026-09-09', 'days' => 1, 'status' => LeaveRequest::APPROVED,
    ]);

    $result = ($this->at)('08:05', 'in');
    expect($result['result'])->toBe('ignored')->and($result['reason'])->toContain('leave')
        ->and(($this->day)())->toBeNull();

    $request->update(['half_day' => 'FIRST', 'days' => 0.5]);
    ($this->at)('08:06', 'in');
    expect(($this->day)()->status)->toBe('H');
});

it('refuses staff not on the roll, and a login with no staff record without logging it', function () {
    $this->staff->update(['status' => 'RESIGNED', 'left_on' => '2026-08-31']);
    expect(($this->at)('08:05', 'in')['reason'])->toContain('not on the roll');

    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $result = $this->service->record($parent, [($this->event)('in')], null)[0];

    expect($result['result'])->toBe('refused')
        ->and($result['reason'])->toContain('not linked to a staff record')
        ->and(StaffLocationEvent::query()->count())->toBe(1);
});

it('answers a repeated nonce with its earlier result and saves it once', function () {
    $this->travelTo(Carbon::parse('2026-09-09 08:05'));
    $event = ($this->event)('in');

    $first = $this->service->record($this->user, [$event], null);
    $this->travelTo(Carbon::parse('2026-09-09 08:06'));
    $again = $this->service->record($this->user, [$event], null);

    expect($again)->toBe($first)
        ->and(StaffLocationEvent::query()->count())->toBe(1)
        ->and(($this->day)()->checkIn())->toBe('08:05');

    // Another login cannot reuse it, and learns nothing about it.
    $other = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $other->id, 'status' => 'ACTIVE']);
    expect($this->service->record($other, [$event], null)[0])->toMatchArray(['result' => 'refused']);
});

it('takes whose event it is from the login alone', function () {
    $colleague = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE']);

    $this->travelTo(Carbon::parse('2026-09-09 08:05'));
    $this->service->record($this->user, [($this->event)('in', ['staff_id' => $colleague->id, 'user_id' => 999999])], null);

    expect(StaffLocationEvent::query()->sole()->staff_id)->toBe($this->staff->id)
        ->and(StaffAttendance::query()->where('staff_id', $colleague->id)->exists())->toBeFalse();
});

it('tells the app the day in one line', function () {
    expect($this->service->today($this->staff)['message'])->toBe('Not marked in yet today');

    ($this->at)('08:20', 'in');
    $today = $this->service->today($this->staff);
    expect($today)->toMatchArray(['status' => 'L', 'check_in' => '08:20', 'inside' => true])
        ->and($today['message'])->toBe('In since 08:20 · Late');

    ($this->at)('13:00', 'out');
    expect($this->service->today($this->staff))->toMatchArray(['inside' => false, 'check_out' => '13:00', 'message' => 'Out at 13:00 · Late']);
});

// ------------------------------------------------------------------ manual changes

it('keeps a history of manual changes and makes the day manual', function () {
    ($this->at)('08:05', 'in');
    $day = ($this->day)();

    // Saved with nothing changed: the location day stays a location day.
    app(AttendanceService::class)->saveStaff(Carbon::parse('2026-09-09'), [$this->staff->id => ['status' => 'P', 'check_in' => '08:05']], $this->user->id);
    expect($day->fresh()->source)->toBe('location')->and(StaffAttendanceChange::query()->count())->toBe(0);

    app(AttendanceService::class)->saveStaff(Carbon::parse('2026-09-09'), [$this->staff->id => ['status' => 'L', 'check_in' => '08:25']], $this->user->id);

    $changes = StaffAttendanceChange::query()->where('staff_attendance_id', $day->id)->orderBy('field')->get();
    expect($day->fresh()->source)->toBe('manual')
        ->and($changes->pluck('field')->all())->toBe(['check_in', 'status'])
        ->and($changes->firstWhere('field', 'status')->only(['old_value', 'new_value', 'changed_by']))->toBe(['old_value' => 'P', 'new_value' => 'L', 'changed_by' => $this->user->id])
        ->and($changes->firstWhere('field', 'check_in')->only(['old_value', 'new_value']))->toBe(['old_value' => '08:05', 'new_value' => '08:25']);

    // A later location event only logs.
    ($this->at)('13:00', 'out');
    expect($day->fresh()->check_out)->toBeNull();

    // markStaffDay too.
    app(AttendanceService::class)->markStaffDay($this->staff, Carbon::parse('2026-09-09'), 'LV', 'Fever', $this->user->id);
    expect(StaffAttendanceChange::query()->where('field', 'status')->latest('id')->value('new_value'))->toBe('LV')
        ->and($day->fresh()->checkIn())->toBe('08:25');
});

// ------------------------------------------------------------------ daily tasks

it('checks out days still in at the school end time, once, and a later real out replaces it', function () {
    ($this->at)('08:05', 'in');

    $this->travelTo(Carbon::parse('2026-09-09 14:40'));
    Artisan::call('attendance:location-auto-checkout');
    expect(($this->day)()->check_out)->toBeNull();

    $this->travelTo(Carbon::parse('2026-09-09 15:01'));
    Artisan::call('attendance:location-auto-checkout');
    $day = ($this->day)();
    expect($day->checkOut())->toBe('14:30')->and($day->check_out_auto)->toBeTrue();

    expect($this->service->autoCheckOut())->toBe(0);

    // The real out, sent late from a phone that was offline.
    $this->travelTo(Carbon::parse('2026-09-09 15:30'));
    $this->service->record($this->user, [($this->event)('out', ['event_time' => '2026-09-09T14:05:00+05:30', 'device_id' => 'phone-2'])], null);

    $day = ($this->day)();
    expect($day->checkOut())->toBe('14:05')
        ->and($day->check_out_auto)->toBeFalse()
        ->and($day->check_out_sent_late)->toBeTrue();
});

it('lists the two tasks in the daily list, the check-out half an hour after school end', function () {
    $tasks = app(DailyTasks::class);

    expect($tasks->find('attendance:location-auto-checkout')?->time)->toBe('15:00')
        ->and($tasks->find('attendance:location-prune')?->time)->toBe('03:10');
});

it('clears old locations from the log and keeps the rest', function () {
    $make = fn (string $when) => StaffLocationEvent::query()->create([
        'staff_id' => $this->staff->id, 'user_id' => $this->user->id, 'kind' => 'in',
        'event_time' => $when, 'received_at' => $when, 'latitude' => SLA_LAT, 'longitude' => SLA_LNG,
        'accuracy_m' => 10, 'distance_m' => 5, 'device_model' => 'Pixel 7', 'ip_address' => '203.0.113.9',
        'source' => 'geofence', 'result' => 'accepted', 'nonce' => (string) Str::uuid(),
    ]);
    $old = $make('2026-06-01 08:00:00');
    $recent = $make('2026-09-01 08:00:00');

    Artisan::call('attendance:location-prune');

    expect($old->fresh()->only(['latitude', 'longitude', 'accuracy_m', 'distance_m']))->toBe(['latitude' => null, 'longitude' => null, 'accuracy_m' => null, 'distance_m' => null])
        ->and($old->fresh()->device_model)->toBe('Pixel 7')
        ->and($old->fresh()->ip_address)->toBe('203.0.113.9')
        ->and($recent->fresh()->latitude)->not->toBeNull();
});

// ------------------------------------------------------------------ out timing

it('takes a geofence out arriving within out_after_minutes as on time, keeping the phone’s crossing time', function () {
    ($this->at)('08:05', 'in');

    // Crossed at 12:00, stayed out 5 minutes, sent at 12:06.
    $this->travelTo(Carbon::parse('2026-09-09 12:06'));
    $result = $this->service->record($this->user, [($this->event)('out', ['event_time' => '2026-09-09T12:00:00+05:30'])], null)[0];

    $day = ($this->day)();
    expect($result['result'])->toBe('accepted')
        ->and($day->checkOut())->toBe('12:00')
        ->and($day->check_out_sent_late)->toBeFalse()
        ->and(StaffLocationEvent::query()->where('kind', 'out')->sole()->sent_late)->toBeFalse();
});

it('marks an out arriving later than out_after_minutes + 2 minutes as sent late', function () {
    ($this->at)('08:05', 'in');

    $this->travelTo(Carbon::parse('2026-09-09 12:10'));
    $this->service->record($this->user, [($this->event)('out', ['event_time' => '2026-09-09T12:00:00+05:30'])], null);

    $day = ($this->day)();
    expect($day->checkOut())->toBe('12:00')
        ->and($day->check_out_sent_late)->toBeTrue()
        ->and(StaffLocationEvent::query()->where('kind', 'out')->sole()->sent_late)->toBeTrue();
});

it('still saves an in arriving after 3 minutes as sent late', function () {
    $this->travelTo(Carbon::parse('2026-09-09 08:08'));
    $this->service->record($this->user, [($this->event)('in', ['event_time' => '2026-09-09T08:05:00+05:30'])], null);

    expect(($this->day)()->checkIn())->toBe('08:05')->and(($this->day)()->check_in_sent_late)->toBeTrue();
});
