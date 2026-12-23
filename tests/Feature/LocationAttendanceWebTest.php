<?php

use App\Livewire\Attendance\StaffAttendance as StaffAttendanceScreen;
use App\Livewire\Attendance\StaffDayLocations;
use App\Livewire\Reports\StaffLocationReports;
use App\Livewire\Settings\LocationAttendanceSettings;
use App\Livewire\Settings\SchoolProfile;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffLocationEvent;
use App\Models\StaffLocationSetting;
use App\Models\User;
use App\Services\StaffLocationReportService;
use App\Support\Access\Abilities;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Staff attendance by location, the web side (staff-location-attendance-
| contract.md §5): School details' point on the map, Settings -> Attendance
| by location, the staff register's badges and in / out drawer, and the three
| reports behind their own tick.
|
| The clock is pinned to Wednesday 9 September 2026.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 16:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    $this->user = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->clerk = User::factory()->create(['role_id' => Role::where('code', 'clerk')->value('id')]);

    $this->teacher = Staff::factory()->create(['school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'first_name' => 'Meena', 'last_name' => 'Rao']);
    $this->staffUser = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->event = function (string $time, string $kind, array $extra = []) {
        return StaffLocationEvent::create($extra + [
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'staff_id' => $this->teacher->id,
            'user_id' => $this->staffUser->id,
            'kind' => $kind,
            'event_time' => $time,
            'received_at' => $time,
            'sent_late' => false,
            'latitude' => 26.9124336,
            'longitude' => 75.7872709,
            'accuracy_m' => 12.5,
            'distance_m' => $kind === 'in' ? 20 : 140,
            'is_mock_location' => false,
            'device_model' => 'Redmi Note 12',
            'os_version' => 'Android 14',
            'app_version' => '1.40.0',
            'device_id' => 'phone-a',
            'ip_address' => '49.36.10.20',
            'source' => 'geofence',
            'result' => 'accepted',
            'nonce' => (string) Str::uuid(),
        ]);
    };

    $this->setPoint = function () {
        $this->school->forceFill(['latitude' => 26.9124336, 'longitude' => 75.7872709])->save();
        app(SchoolContext::class)->forget();
    };
});

// ------------------------------------------------------------ school details

it('saves the school point on School details', function () {
    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.latitude', '26.9124336')
        ->set('form.longitude', '75.7872709')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('form.latitude', '26.9124336');

    $school = $this->school->fresh();
    expect((float) $school->latitude)->toBe(26.9124336)
        ->and((float) $school->longitude)->toBe(75.7872709);
});

it('refuses a bad school point: out of range, too many decimals, only one of the two', function () {
    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.latitude', '95')
        ->set('form.longitude', '75.12345678')
        ->call('save')
        ->assertHasErrors(['form.latitude' => 'between', 'form.longitude' => 'regex']);

    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.latitude', '26.9')
        ->set('form.longitude', '')
        ->call('save')
        ->assertHasErrors(['form.longitude' => 'required_with']);

    expect($this->school->fresh()->latitude)->toBeNull();
});

it('will not clear the school point while attendance by location is on', function () {
    ($this->setPoint)();
    StaffLocationSetting::current()->forceFill(['is_enabled' => true])->save();

    Livewire::actingAs($this->user)
        ->test(SchoolProfile::class)
        ->set('form.latitude', '')
        ->set('form.longitude', '')
        ->call('save')
        ->assertHasErrors(['form.latitude']);

    expect($this->school->fresh()->latitude)->not->toBeNull();
});

it('shows the location card with the map link and the current-location button', function () {
    ($this->setPoint)();

    $this->actingAs($this->user)->get(route('settings.school'))
        ->assertOk()
        ->assertSee('School location')
        ->assertSee('Use my current location')
        ->assertSee('Open in Google Maps');
});

// ------------------------------------------------------------ settings

it('opens Attendance by location for the principal, a System page, not for admin or a clerk by default', function () {
    $principal = User::factory()->create(['role_id' => Role::where('code', 'principal')->value('id')]);
    $this->actingAs($principal)->get(route('settings.attendance-location'))
        ->assertOk()
        ->assertSee('Allowed distance (range) in metres');

    // A System page (owner, 2026-12-12): in the System menu, a tick under System on Permissions.
    expect(Abilities::SYSTEM_PAGES)->toContain('attendance.location-settings')
        ->and(collect(Abilities::catalogue(false)[__('System')])->pluck('ability'))->toContain('attendance.location-settings')
        ->and(collect(Abilities::catalogue(false)[__('Staff')])->pluck('ability'))->not->toContain('attendance.location-settings');

    $this->actingAs($this->admin)->get(route('settings.attendance-location'))->assertForbidden();

    $this->actingAs($this->clerk)->get(route('settings.attendance-location'))->assertForbidden();
    Livewire::actingAs($this->clerk)->test(LocationAttendanceSettings::class)->assertForbidden();
});

it('saves the settings', function () {
    ($this->setPoint)();

    Livewire::actingAs($this->user)
        ->test(LocationAttendanceSettings::class)
        ->set('form.is_enabled', true)
        ->set('form.allowed_distance_m', '120')
        ->set('form.exit_buffer_m', '40')
        ->set('form.school_start_time', '07:45')
        ->set('form.school_end_time', '14:00')
        ->set('form.half_day_after', '10:30')
        ->set('form.half_day_if_checkout_before', '12:00')
        ->set('form.mark_late', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('form.school_start_time', '07:45');

    $s = StaffLocationSetting::current();
    expect($s->is_enabled)->toBeTrue()
        ->and($s->allowed_distance_m)->toBe(120)
        ->and($s->exit_buffer_m)->toBe(40)
        ->and(StaffLocationSetting::hm($s->school_start_time))->toBe('07:45')
        ->and(StaffLocationSetting::hm((string) $s->half_day_if_checkout_before))->toBe('12:00')
        ->and($s->mark_late)->toBeFalse()
        ->and($s->updated_by)->toBe($this->user->id);
});

it('will not switch on without the school point, and says where to set it', function () {
    Livewire::actingAs($this->user)
        ->test(LocationAttendanceSettings::class)
        ->assertSee('Set it on School details')
        ->set('form.is_enabled', true)
        ->call('save')
        ->assertHasErrors(['form.is_enabled']);

    expect(StaffLocationSetting::current()->is_enabled)->toBeFalse();
});

it('keeps the allowed distance between 30 and 2000 metres', function (string $value, bool $ok) {
    $test = Livewire::actingAs($this->user)
        ->test(LocationAttendanceSettings::class)
        ->set('form.allowed_distance_m', $value)
        ->call('save');

    $ok ? $test->assertHasNoErrors() : $test->assertHasErrors(['form.allowed_distance_m']);
})->with([
    'too small' => ['29', false],
    'smallest' => ['30', true],
    'largest' => ['2000', true],
    'too large' => ['2001', false],
    'not a number' => ['abc', false],
]);

it('refuses timings out of order and saves nothing', function () {
    Livewire::actingAs($this->user)
        ->test(LocationAttendanceSettings::class)
        ->set('form.school_start_time', '09:00')
        ->set('form.half_day_after', '08:00')
        ->set('form.allowed_distance_m', '75')
        ->call('save')
        ->assertHasErrors(['form.timings']);

    expect(StaffLocationSetting::current()->allowed_distance_m)->toBe(50);
});

// ------------------------------------------------------------ register

it('shows the location badges and the in / out button on the staff register', function () {
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacher->id, 'date' => '2026-09-09', 'status' => 'P',
        'check_in' => '08:02', 'check_out' => '14:30', 'source' => 'location',
        'check_out_auto' => true, 'check_in_sent_late' => true,
    ]);
    ($this->event)('2026-09-09 08:02:00', 'in');

    Livewire::actingAs($this->user)
        ->test(StaffAttendanceScreen::class)
        ->assertSeeHtml('data-badge="location"')
        ->assertSeeHtml('data-badge="auto"')
        ->assertSeeHtml('data-badge="sent-late"')
        ->assertSee('In / out (1)');
});

it('shows no location marks on a day marked by hand with nothing sent', function () {
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacher->id, 'date' => '2026-09-09', 'status' => 'P',
    ]);

    Livewire::actingAs($this->user)
        ->test(StaffAttendanceScreen::class)
        ->assertDontSeeHtml('data-badge="location"')
        ->assertDontSee('In / out (');
});

it('lists the day in the drawer and lets an editor write a note on an out only', function () {
    $in = ($this->event)('2026-09-09 08:02:00', 'in');
    $out = ($this->event)('2026-09-09 11:10:00', 'out', ['sent_late' => true, 'received_at' => '2026-09-09 12:00:00']);

    $drawer = Livewire::actingAs($this->user)
        ->test(StaffDayLocations::class)
        ->call('open', $this->teacher->id, '2026-09-09')
        ->assertSee('Meena Rao')
        ->assertSee('08:02')
        ->assertSee('11:10')
        ->assertSee('Sent late')
        ->assertSee('Redmi Note 12')
        ->assertSeeHtml('dusk="note-'.$out->id.'"')
        ->assertDontSeeHtml('dusk="note-'.$in->id.'"')
        ->set('notes.'.$out->id, 'Went to the bank for school work')
        ->call('saveNote', $out->id)
        ->assertHasNoErrors();

    $out->refresh();
    expect($out->note)->toBe('Went to the bank for school work')
        ->and($out->noted_by)->toBe($this->user->id)
        ->and($out->noted_at)->not->toBeNull();

    // A note is never written on an in.
    $drawer->set('notes.'.$in->id, 'x')->call('saveNote', $in->id)->assertHasErrors(['notes.'.$in->id]);
    expect($in->fresh()->note)->toBeNull();

    // Blank takes the note away.
    $drawer->set('notes.'.$out->id, '  ')->call('saveNote', $out->id);
    expect($out->fresh()->note)->toBeNull()->and($out->fresh()->noted_by)->toBeNull();
});

it('does not let a viewer without Edit write a note', function () {
    $out = ($this->event)('2026-09-09 11:10:00', 'out');
    Gate::define('attendance.staff.mark:edit', fn () => false);

    Livewire::actingAs($this->user)
        ->test(StaffDayLocations::class)
        ->call('open', $this->teacher->id, '2026-09-09')
        ->assertDontSeeHtml('dusk="note-'.$out->id.'"')
        ->set('notes.'.$out->id, 'Sneaky')
        ->call('saveNote', $out->id);

    expect($out->fresh()->note)->toBeNull();
});

// ------------------------------------------------------------ reports

it('keeps the reports behind their own tick, which admin does not have', function () {
    $this->actingAs($this->admin)->get(route('reports.attendance.location'))->assertForbidden();
    Livewire::actingAs($this->admin)->test(StaffLocationReports::class)->assertForbidden();

    $this->actingAs($this->user)->get(route('reports.attendance.location'))->assertOk()->assertSee('In / out log');
});

it('renders the in / out log and flags a day with two phones on one login', function () {
    ($this->event)('2026-09-09 08:02:00', 'in');
    ($this->event)('2026-09-09 11:10:00', 'out', ['device_id' => 'phone-b', 'device_model' => 'Galaxy A14', 'note' => 'Bank']);
    ($this->event)('2026-09-09 13:00:00', 'out', ['result' => 'ignored', 'reason' => 'Still inside the school area']);

    Livewire::actingAs($this->user)
        ->test(StaffLocationReports::class, ['report' => 'log'])
        ->assertSee('Meena Rao')
        ->assertSee('Galaxy A14')
        ->assertSee('49.36.10.20')
        ->assertSee('Still inside the school area')
        ->assertSee('Bank')
        ->assertSee('2 phones this day')
        ->assertSeeHtml('data-multi-device');
});

it('renders Missing check-out by day and by month', function () {
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacher->id, 'date' => '2026-09-08', 'status' => 'P',
        'check_in' => '08:00', 'check_out' => '14:30', 'source' => 'location', 'check_out_auto' => true,
    ]);

    Livewire::actingAs($this->user)
        ->test(StaffLocationReports::class, ['report' => 'missing'])
        ->assertSee('08/09/2026')
        ->assertSee('Meena Rao')
        ->set('group', 'month')
        ->assertSee('Sep 2026')
        ->assertSeeHtml('data-report="missing-month"');
});

it('works out the time outside between the first in and the last out', function () {
    ($this->event)('2026-09-09 08:00:00', 'in');
    ($this->event)('2026-09-09 10:00:00', 'out');
    ($this->event)('2026-09-09 10:45:00', 'in');
    ($this->event)('2026-09-09 12:00:00', 'out');
    ($this->event)('2026-09-09 12:30:00', 'in');
    ($this->event)('2026-09-09 14:30:00', 'out');
    // Not counted: it never moved the day.
    ($this->event)('2026-09-09 11:00:00', 'out', ['result' => 'ignored']);

    $rows = app(StaffLocationReportService::class)->outside(['from' => '2026-09-09', 'to' => '2026-09-09', 'staff_id' => null]);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['minutes'])->toBe(75)
        ->and($rows[0]['outs'])->toBe(2)
        ->and($rows[0]['first_in'])->toBe('08:00')
        ->and($rows[0]['last_out'])->toBe('14:30');

    Livewire::actingAs($this->user)
        ->test(StaffLocationReports::class, ['report' => 'outside'])
        ->assertSee('1 h 15 min');
});

it('opens each report as a print view', function (string $report) {
    ($this->event)('2026-09-09 08:00:00', 'in');
    ($this->event)('2026-09-09 10:00:00', 'out');
    ($this->event)('2026-09-09 10:30:00', 'in');
    StaffAttendance::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'staff_id' => $this->teacher->id, 'date' => '2026-09-09', 'status' => 'P',
        'check_in' => '08:00', 'check_out' => '14:30', 'source' => 'location', 'check_out_auto' => true,
    ]);

    $test = Livewire::actingAs($this->user)
        ->test(StaffLocationReports::class, ['report' => $report])
        ->call('printReport');

    $url = $test->effects['redirect'] ?? null;
    expect($url)->toContain('/print/');

    $this->actingAs($this->user)->get($url)
        ->assertOk()
        ->assertSee('Test School')
        ->assertSee('Meena Rao');

    // Download Excel on the print view: the same tables as a workbook.
    $excel = $this->actingAs($this->user)->get($url.'?excel=1');
    $excel->assertOk();
    expect((string) $excel->headers->get('content-disposition'))->toContain('.xlsx');
})->with(['log', 'missing', 'outside']);

it('keeps the report dates inside the session open in the top bar', function () {
    Livewire::actingAs($this->user)
        ->test(StaffLocationReports::class, ['from' => '2025-01-01', 'to' => '2028-01-01'])
        ->assertSet('from', '2026-04-01')
        ->assertSet('to', '2027-03-31');
});
