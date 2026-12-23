<?php

use App\Livewire\Attendance\StaffAttendanceImport;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\PermissionService;
use App\Services\StaffAttendanceImportService;
use App\Services\StaffAttendanceSampleService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fakes\RecordingProgressStream;

/*
| Staff attendance -> Import from Excel (owner, 2026-11-09): a sample file to
| download, a Check that writes nothing and says why each row is left out,
| and an Import that writes through AttendanceService.
|
| The clock is pinned to Wednesday 9 September 2026; Tuesday the 8th is a
| staff holiday, Sunday the 6th the weekly one.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    $this->startedAt = time();

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->anita = Staff::factory()->create([
        'school_id' => $this->school->id, 'employee_code' => 'T001', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
        'first_name' => 'Anita', 'middle_name' => null, 'last_name' => 'Rao',
    ]);
    $this->ravi = Staff::factory()->create([
        'school_id' => $this->school->id, 'employee_code' => 'T002', 'status' => 'ACTIVE', 'joined_on' => '2020-06-01',
        'first_name' => 'Ravi', 'middle_name' => null, 'last_name' => 'Kumar',
    ]);

    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-08', 'name' => 'Teachers Day off', 'applies_to' => Holiday::APPLIES_STAFF]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->files = [];
});

afterEach(function () {
    foreach ($this->files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    // What the page kept under storage/app/imports/staff-attendance for this test.
    foreach (glob(storage_path('app/imports/staff-attendance/*')) ?: [] as $kept) {
        if (filemtime($kept) >= $this->startedAt - 5) {
            @unlink($kept);
        }
    }
});

function staffAttendanceUpload(array $rows, array &$files, array $headings = StaffAttendanceImportService::HEADINGS): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'staffatt').'.xlsx';
    $files[] = $path;

    Sheet::writeBook($path, [[
        'name' => StaffAttendanceImportService::SHEET,
        'headings' => $headings,
        'rows' => $rows,
    ]]);

    return UploadedFile::fake()->createWithContent('staff-attendance.xlsx', (string) file_get_contents($path));
}

/** @return array<string, list<list<mixed>>> sheet name => its rows, headings first */
function staffSampleSheets(string $path): array
{
    $sheets = [];
    foreach ([StaffAttendanceImportService::SHEET, 'How to fill', 'Staff list'] as $name) {
        $sheets[$name] = array_values(array_filter(
            iterator_to_array(Sheet::rows($path, $name)),
            fn (array $row) => ! Sheet::isBlankRow($row),
        ));
    }

    return $sheets;
}

it('downloads a sample file with the headings, this school\'s staff and how to fill it', function () {
    $response = $this->get(route('attendance.staff.import.sample'));

    $response->assertOk()->assertHeader('content-type', Sheet::MIME);

    $path = tempnam(sys_get_temp_dir(), 'staffsample').'.xlsx';
    $this->files[] = $path;
    file_put_contents($path, $response->streamedContent());
    $sheets = staffSampleSheets($path);

    $examples = array_slice($sheets[StaffAttendanceImportService::SHEET], 1);
    $how = collect($sheets['How to fill'])->map(fn ($r) => implode(' | ', array_map(fn ($c) => (string) $c, $r)))->implode("\n");

    expect($sheets[StaffAttendanceImportService::SHEET][0])->toBe(StaffAttendanceImportService::HEADINGS)
        ->and(count($examples))->toBeGreaterThanOrEqual(3)
        // Made-up people, never this school's staff; dates as DD-MM-YYYY text.
        ->and(collect($examples)->pluck(0)->all())->toBe(['SAMPLE-1', 'SAMPLE-2', 'SAMPLE-3', 'SAMPLE-4'])
        ->and(collect($examples)->pluck(1)->all())->toBe(['Sample Teacher 1', 'Sample Teacher 2', 'Sample Teacher 3', 'Sample Teacher 4'])
        ->and(collect($examples)->pluck(2)->every(fn ($d) => is_string($d) && preg_match('/^\d{2}-\d{2}-\d{4}$/', $d) === 1))->toBeTrue()
        ->and(array_slice($sheets['Staff list'], 1))->toBe([['T001', 'Anita Rao'], ['T002', 'Ravi Kumar']])
        ->and($how)->toContain('Employee Code')->toContain('DD-MM-YYYY')
        ->and($how)->toContain('OD | On duty')->toContain('LV | Leave')
        ->and($how)->toContain('SAMPLE rows')->toContain('only examples');
});

it('leaves its own sample rows out if the sample is uploaded unchanged', function () {
    $path = tempnam(sys_get_temp_dir(), 'staffsample').'.xlsx';
    $this->files[] = $path;
    app(StaffAttendanceSampleService::class)->write($path);

    $import = app(StaffAttendanceImportService::class);
    $result = $import->import($import->read($path), true, $this->admin);

    expect($result['imported'])->toBe([])
        ->and(collect($result['rejected'])->pluck('reason')->all())->toBe([
            'Employee Code SAMPLE-1 is not in the ERP.',
            'Employee Code SAMPLE-2 is not in the ERP.',
            'Employee Code SAMPLE-3 is not in the ERP.',
            'Employee Code SAMPLE-4 is not in the ERP.',
        ])
        ->and(StaffAttendance::count())->toBe(0);
});

it('makes the same made-up examples and an empty staff list when the school has no staff yet', function () {
    Staff::query()->delete();

    $path = tempnam(sys_get_temp_dir(), 'staffsample').'.xlsx';
    $this->files[] = $path;
    app(StaffAttendanceSampleService::class)->write($path);

    $sheets = staffSampleSheets($path);

    expect(collect(array_slice($sheets[StaffAttendanceImportService::SHEET], 1))->pluck(0)->all())
        ->toBe(['SAMPLE-1', 'SAMPLE-2', 'SAMPLE-3', 'SAMPLE-4'])
        ->and($sheets['Staff list'])->toHaveCount(1);
});

it('checks without writing and says why each row is left out', function () {
    app(AttendanceService::class)->markStaffDay($this->ravi, Carbon::parse('2026-09-07'), 'P', null, $this->admin->id);

    $upload = staffAttendanceUpload([
        ['T001', 'Anita Rao', '09-09-2026', 'P', '09:05', '15:30', 'On time'],      // 2: in
        ['T001', 'anita', '2026-09-07', 'absent', '', '', ''],                       // 3: in (word status, part of the name, ISO date)
        ['T999', 'Nobody', '09-09-2026', 'P', '', '', ''],                           // 4: unknown code
        ['T002', 'Sunita Sharma', '09-09-2026', 'P', '', '', ''],                    // 5: name mismatch
        ['T002', 'Ravi Kumar', '31-02-2026', 'P', '', '', ''],                       // 6: bad date
        ['T002', 'Ravi Kumar', '10-09-2026', 'P', '', '', ''],                       // 7: future
        ['T002', 'Ravi Kumar', '08-09-2026', 'P', '', '', ''],                       // 8: holiday
        ['T002', 'Ravi Kumar', '06-09-2026', 'P', '', '', ''],                       // 9: Sunday
        ['T002', 'Ravi Kumar', '04-09-2026', 'X', '', '', ''],                       // 10: bad status
        ['T001', 'Anita Rao', '09-09-2026', 'A', '', '', ''],                        // 11: repeated
        ['T002', 'Ravi Kumar', '07-09-2026', 'A', '', '', ''],                       // 12: already marked
        ['T002', 'Ravi Kumar', '04-09-2026', 'P', '25:00', '', ''],                  // 13: bad time
        ['T002', 'Ravi Kumar', '03-09-2026', 'P', '15:00', '09:00', ''],             // 14: out before in
        ['T002', 'Ravi Kumar', '02-09-2026', 'P', '', '', str_repeat('x', 121)],     // 15: long remark
        ['T002', 'Ravi Kumar', '20-03-2026', 'P', '', '', ''],                       // 16: outside the session
    ], $this->files);

    $page = Livewire::test(StaffAttendanceImport::class)
        ->set('file', $upload)
        ->call('check')
        ->assertSet('done', false)
        ->assertSet('totals.rows_in', 2)
        ->assertSet('totals.rows_out', 13)
        ->assertSee('Nothing has been saved yet.');

    $reasons = collect($page->get('rejected'))->pluck('reason', 'row');

    expect($reasons[4])->toBe('Employee Code T999 is not in the ERP.')
        ->and($reasons[5])->toContain('Name does not match')->toContain('Ravi Kumar')
        ->and($reasons[6])->toContain('is not a date')
        ->and($reasons[7])->toContain('not come yet')
        ->and($reasons[8])->toContain('Teachers Day off')
        ->and($reasons[9])->toContain('Sunday')
        ->and($reasons[10])->toContain('Status "X" is not one we know')
        ->and($reasons[11])->toContain('Repeated row: line 2')
        ->and($reasons[12])->toContain('already marked Present')
        ->and($reasons[13])->toContain('In Time "25:00" is not a time')
        ->and($reasons[14])->toBe('Out Time is before In Time.')
        ->and($reasons[15])->toContain('longer than 120')
        ->and($reasons[16])->toContain('outside the 2026-27 session');

    // Check wrote nothing: only the day marked before the test is there.
    expect(StaffAttendance::count())->toBe(1);
});

it('imports the rows that pass, with times, remark and who imported them', function () {
    $upload = staffAttendanceUpload([
        ['T001', 'Anita Rao', '09-09-2026', 'P', '9:05 AM', '3:30 pm', 'On time'],
        ['T002', 'Ravi Kumar', '09-09-2026', 'OD', '', '', 'Exam duty'],
        ['T002', 'Ravi Kumar', '07-09-2026', 'half day', '09:00', '12:30', ''],
        ['T999', 'Nobody', '09-09-2026', 'P', '', '', ''],
    ], $this->files);

    Livewire::test(StaffAttendanceImport::class)
        ->set('file', $upload)
        ->call('check')
        ->assertSet('totals.rows_in', 3)
        ->call('askImport')
        ->assertSet('confirmingImport', true)
        ->assertSee('Import this staff attendance?')
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true)
        ->assertSet('totals.new', 3)
        ->call('downloadReport')
        ->assertFileDownloaded();

    $anita = StaffAttendance::where('staff_id', $this->anita->id)->first();
    $ravi = StaffAttendance::where('staff_id', $this->ravi->id)->orderBy('date')->get();

    expect(StaffAttendance::count())->toBe(3)
        ->and($anita->status)->toBe('P')
        ->and($anita->checkIn())->toBe('09:05')
        ->and($anita->checkOut())->toBe('15:30')
        ->and($anita->remark)->toBe('On time')
        ->and((int) $anita->marked_by)->toBe($this->admin->id)
        ->and((int) $anita->academic_session_id)->toBe($this->session->id)
        ->and($ravi->pluck('status')->all())->toBe(['H', 'OD']);

    // One activity line for the whole import, not one a part.
    expect(ActivityLog::where('action', 'attendance.staff.imported')->count())->toBe(1);
});

it('imports a sheet over 200 rows in parts of 200, one person\'s day never split (owner 2026-11-14)', function () {
    $row = fn (int $n, ?string $code, ?string $date) => ['row' => $n, 'code' => $code, 'date' => $date];
    $service = app(StaffAttendanceImportService::class);

    // "t001" and " T001" are one person: their 9 Sept rows stay together, so the repeat is still caught.
    $parts = $service->parts([
        $row(2, 'T001', '2026-09-09'), $row(3, 'T002', '2026-09-09'), $row(4, ' t001 ', '2026-09-09'), $row(5, 'T002', '2026-09-10'),
    ], 2);
    expect(array_map(fn (array $part) => array_column($part, 'row'), $parts))->toBe([[2, 4], [3, 5]]);

    $rows = [];
    for ($i = 0; $i < 450; $i++) {
        $rows[] = $row($i + 2, 'T'.($i % 50), '2026-09-'.str_pad((string) (1 + intdiv($i, 50)), 2, '0', STR_PAD_LEFT));
    }
    expect(array_map('count', $service->parts($rows)))->toBe([200, 200, 50]);

    // A part asked for twice is done once.
    $page = Livewire::test(StaffAttendanceImport::class)
        ->set('file', staffAttendanceUpload([['T001', 'Anita Rao', '09-09-2026', 'P', '', '', '']], $this->files))
        ->call('check')
        ->call('import')
        ->assertSet('partsTotal', 1)
        ->call('importNext', 0)
        ->call('importNext', 0)
        ->assertSet('done', true)
        ->assertSet('totals.rows_in', 1);

    expect(StaffAttendance::count())->toBe(1)
        ->and(glob(storage_path('app/imports/staff-attendance/run-*.json')) ?: [])->toBe([]);
});

it('replaces a day already marked only when the tick is on', function () {
    app(AttendanceService::class)->markStaffDay($this->anita, Carbon::parse('2026-09-07'), 'P', 'Was here', $this->admin->id, '09:10', '15:20');

    $upload = staffAttendanceUpload([
        ['T001', 'Anita Rao', '07-09-2026', 'A', '', '', 'Fever'],
    ], $this->files);

    $page = Livewire::test(StaffAttendanceImport::class)
        ->set('file', $upload)
        ->call('check')
        ->assertSet('totals.rows_in', 0)
        ->assertSet('totals.rows_out', 1)
        // Ticking it after the Check checks the same file again.
        ->set('replace', true)
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.replaced', 1);

    expect(StaffAttendance::sole()->status)->toBe('P');

    $page->call('import')->tap(fn ($p) => importAllParts($p))->assertSet('done', true);

    // Blank times on the sheet keep the times the day had.
    expect(StaffAttendance::sole()->status)->toBe('A')
        ->and(StaffAttendance::sole()->remark)->toBe('Fever')
        ->and(StaffAttendance::sole()->checkIn())->toBe('09:10')
        ->and(StaffAttendance::sole()->checkOut())->toBe('15:20');
});

it('reads headings in any case and spacing, and refuses a sheet without the needed columns', function () {
    $upload = staffAttendanceUpload([
        ['T001', 'Anita Rao', '09/09/2026', 'p'],
    ], $this->files, ['employee  code', 'NAME', 'date', 'Status']);

    Livewire::test(StaffAttendanceImport::class)
        ->set('file', $upload)
        ->call('check')
        ->assertSet('totals.rows_in', 1);

    $bad = staffAttendanceUpload([['T001', '09-09-2026']], $this->files, ['Employee Code', 'Date']);

    Livewire::test(StaffAttendanceImport::class)
        ->set('file', $bad)
        ->call('check')
        ->assertSet('totals', null)
        ->assertDispatched('toast');
});

it('writes nothing into a closed session', function () {
    $this->session->forceFill(['is_locked' => true])->save();
    app(SchoolContext::class)->forget();

    $upload = staffAttendanceUpload([['T001', 'Anita Rao', '09-09-2026', 'P', '', '', '']], $this->files);

    Livewire::test(StaffAttendanceImport::class)
        ->assertSee('session is closed')
        ->set('file', $upload)
        ->call('check')
        ->assertSet('totals', null);

    expect(StaffAttendance::count())->toBe(0);
});

it('refuses the page, the sample and the import to someone without the staff register', function () {
    $role = Role::where('code', 'librarian')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['attendance.staff.mark'], false);
    app(RoleAbilities::class)->forget();
    $librarian = User::factory()->create(['role_id' => $role->id]);

    expect(Gate::forUser($librarian)->allows('attendance.staff.mark'))->toBeFalse();

    $this->actingAs($librarian)->get(route('attendance.staff.import'))->assertForbidden();
    $this->actingAs($librarian)->get(route('attendance.staff.import.sample'))->assertForbidden();

    Livewire::actingAs($librarian)->test(StaffAttendanceImport::class)->assertForbidden();
});

it('keeps the import from someone who may only view the staff register', function () {
    $role = Role::where('code', 'librarian')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['attendance.staff.mark'], true);
    app(PermissionService::class)->setMany($role, ['attendance.staff.mark:edit'], false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    expect(Gate::forUser($viewer)->allows('attendance.staff.mark'))->toBeTrue()
        ->and(Gate::forUser($viewer)->allows(StaffAttendanceImport::ABILITY))->toBeFalse();

    $this->actingAs($viewer)->get(route('attendance.staff'))->assertOk()->assertDontSee('Import from Excel');
    $this->actingAs($viewer)->get(route('attendance.staff.import'))->assertForbidden();
});

it('shows the Import from Excel button on the staff register to who can mark it', function () {
    $this->get(route('attendance.staff'))
        ->assertOk()
        ->assertSee('Import from Excel')
        ->assertSee(route('attendance.staff.import'));

    $this->get(route('attendance.staff.import'))
        ->assertOk()
        ->assertSee('Download sample file')
        ->assertSee('Back to staff attendance');
});

it('sets the times markStaffDay is given, and keeps the times of the day when it is given none', function () {
    $attendance = app(AttendanceService::class);
    $day = Carbon::parse('2026-09-07');

    $attendance->markStaffDay($this->anita, $day, 'P', null, $this->admin->id, '09:00', '15:30');
    $attendance->markStaffDay($this->anita, $day, 'L');
    $mark = StaffAttendance::sole();

    expect($mark->status)->toBe('L')
        ->and($mark->checkIn())->toBe('09:00')
        ->and($mark->checkOut())->toBe('15:30');

    $attendance->markStaffDay($this->anita, $day, 'L', null, null, '09:45');

    expect(StaffAttendance::sole()->checkIn())->toBe('09:45')
        ->and(StaffAttendance::sole()->checkOut())->toBe('15:30');
});

it('shows Check and Import step by step on the busy cover, with real row counts', function () {
    $progress = RecordingProgressStream::bind();

    $page = Livewire::test(StaffAttendanceImport::class)
        ->set('file', staffAttendanceUpload([
            ['T001', 'Anita Rao', '09-09-2026', 'P', '', '', ''],
            ['T002', 'Ravi Kumar', '09-09-2026', 'OD', '', '', ''],
            ['T002', 'Ravi Kumar', '07-09-2026', 'P', '', '', ''],
            ['T999', 'Nobody', '09-09-2026', 'P', '', '', ''],
        ], $this->files))
        ->call('check')
        ->assertSet('totals.rows_in', 3);

    $check = $progress->messages();
    expect($check[0]['steps'])->toBe(['Reading the file', 'Checking the rows', 'Making the report'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and($progress->counts())->toContain('4 of 4 rows read')
        ->and($progress->counts())->toContain('4 of 4 rows')
        ->and(end($check)['finished'])->toBeTrue();

    $progress->forget();
    $page->call('import')->assertSet('done', false);

    // Import reads the file in its own request (owner, 2026-11-14)...
    $import = $progress->messages();
    expect($import[0]['steps'])->toBe(['Reading the file', 'Saving the attendance', 'Making the report'])
        ->and($progress->stepsSeen())->toBe([1, 2])
        ->and($progress->counts())->toContain('4 of 4 rows read');

    // ...then the cover counts the rows saved, part by part.
    expect($page->viewData('background')['count'])->toBe('0 of 4 rows');

    expect(importAllParts($page))->toBe(1);
    $page->assertSet('done', true)->assertSet('running', null)->assertSet('totals.rows_in', 3);
    expect($page->viewData('background'))->toBeNull();
});

// ------------------------------------------------------- rows not imported

it('gives back the rows left out under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    Storage::fake('local');

    $page = Livewire::test(StaffAttendanceImport::class)
        ->set('file', staffAttendanceUpload([
            ['T001', 'Anita Rao', '07-09-2026', 'P', '9:05 AM', '', 'On time'],
            ['T002', 'Ravi Kumar', '07-09-2026', 'Z', '', '', 'Exam duty'],
        ], $this->files))
        ->call('check')
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true)
        ->assertSee('Download 1 row not imported (Excel)');

    $file = downloadedWorkbook($page->call('downloadNotImported'));
    $this->files[] = $file;
    $sheets = workbookSheets($file);

    expect(array_keys($sheets))->toBe([StaffAttendanceImportService::SHEET])
        ->and($sheets[StaffAttendanceImportService::SHEET][0])->toBe([...StaffAttendanceImportService::HEADINGS, 'Why not imported'])
        ->and(array_slice($sheets[StaffAttendanceImportService::SHEET][1], 0, 7))->toBe(['T002', 'Ravi Kumar', '07-09-2026', 'Z', '', '', 'Exam duty'])
        ->and($sheets[StaffAttendanceImportService::SHEET][1][7])->toStartWith('Row 3: ');

    Livewire::test(StaffAttendanceImport::class)
        ->set('file', fixedWorkbook($file, function (array $rows) {
            $rows[1][3] = 'OD';

            return $rows;
        }))
        ->call('check')
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.rows_out', 0)
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true)
        ->assertDontSee('not imported (Excel)');

    expect(StaffAttendance::count())->toBe(2)
        ->and(StaffAttendance::where('staff_id', $this->ravi->id)->value('status'))->toBe('OD');
});
