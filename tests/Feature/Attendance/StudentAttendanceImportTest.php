<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Attendance\StudentAttendance as StudentAttendanceScreen;
use App\Livewire\Attendance\StudentAttendanceImport;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\StudentAttendanceImportService;
use App\Services\StudentAttendanceSampleService;
use App\Support\Access\TeachingScope;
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
| Student attendance -> Import from Excel (owner, 2026-11-09): a sample file
| to download, a Check that writes nothing and says why each row is left
| out, and an Import that writes through the register's own door.
|
| The clock is pinned to Wednesday 9 September 2026: Sunday is 06/09, the
| holiday is 08/09, tomorrow is 10/09.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));
    $this->startedAt = time();
    $this->files = [];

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

    $enrol = function (Section $section, string $no, string $first, string $last) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $no,
            'first_name' => $first, 'middle_name' => null, 'last_name' => $last,
        ]);
        $this->enrollments[$no] = Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->six->id,
            'section_id' => $section->id, 'status' => 'ACTIVE',
        ]);

        return $student;
    };

    $this->aarav = $enrol($this->a, 'A1', 'Aarav', 'Shah');
    $this->bela = $enrol($this->a, 'A2', 'Bela', 'Rao');
    $this->chirag = $enrol($this->a, 'A3', 'Chirag', 'Jain');
    $this->dhruv = $enrol($this->b, 'B1', 'Dhruv', 'Mehta');

    Holiday::create(['school_id' => $this->school->id, 'date' => '2026-09-08', 'name' => 'Ganesh Chaturthi']);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);
});

afterEach(function () {
    foreach ($this->files as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }

    // What the page kept under storage/app/imports/student-attendance for this test.
    foreach (glob(storage_path('app/imports/student-attendance/*')) ?: [] as $kept) {
        if (filemtime($kept) >= ($this->startedAt ?? PHP_INT_MAX) - 5) {
            @unlink($kept);
        }
    }
});

/** A filled "Student Attendance" sheet, as the office would upload it. */
function studentAttendanceUpload(array $rows, array &$files, ?array $headings = null): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'satt').'.xlsx';
    $files[] = $path;

    Sheet::writeBook($path, [[
        'name' => StudentAttendanceImportService::SHEET,
        'headings' => $headings ?? StudentAttendanceImportService::HEADINGS,
        'rows' => $rows,
    ]]);

    return UploadedFile::fake()->createWithContent('attendance.xlsx', (string) file_get_contents($path));
}

/** The sample file as sheet name => rows (heading row first). */
function studentAttendanceSample(string $content, array &$files): array
{
    $path = tempnam(sys_get_temp_dir(), 'sattsample').'.xlsx';
    $files[] = $path;
    file_put_contents($path, $content);

    $sheets = [];
    foreach ([StudentAttendanceImportService::SHEET, 'How to fill', 'Student list'] as $name) {
        $sheets[$name] = array_values(iterator_to_array(Sheet::rows($path, $name)));
    }

    return $sheets;
}

/** A teacher who is class teacher of VI A only. */
function studentAttendanceTeacher(object $test): User
{
    $role = Role::where('code', 'teacher')->firstOrFail();
    $user = User::factory()->create(['role_id' => $role->id]);
    $staff = Staff::factory()->create([
        'school_id' => $test->school->id, 'first_name' => 'Asha', 'last_name' => 'Rao',
        'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $role->id, 'user_id' => $user->id,
    ]);
    ClassTeacher::create([
        'school_id' => $test->school->id, 'academic_session_id' => $test->session->id,
        'school_class_id' => $test->six->id, 'section_id' => $test->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    return $user;
}

/** line => reason, from the page. */
function studentAttendanceReasons($page): array
{
    return collect($page->get('rejected'))->mapWithKeys(fn ($r) => [$r['row'] => $r['reason']])->all();
}

// ------------------------------------------------------------------ sample

it('downloads a sample with the headings, real students as examples, how to fill and the student list', function () {
    $response = $this->get(route('attendance.import.sample'))->assertOk();

    expect($response->headers->get('content-type'))->toContain('spreadsheetml');

    $sheets = studentAttendanceSample($response->streamedContent(), $this->files);
    $main = $sheets[StudentAttendanceImportService::SHEET];

    expect($main[0])->toBe(StudentAttendanceImportService::HEADINGS)
        ->and(count($main))->toBe(5)
        // Students nobody is, on the last school days (09/09, and 07/09 before the holiday).
        ->and(array_column(array_slice($main, 1), 0))->toBe(['SAMPLE-1', 'SAMPLE-2', 'SAMPLE-3', 'SAMPLE-4'])
        ->and($main[1][1])->toBe('Sample Student 1')
        ->and($main[1][4])->toBe('09-09-2026')
        ->and($main[4][4])->toBe('07-09-2026')
        ->and(collect($sheets['How to fill'])->flatten()->implode(' '))->toContain('PL = Preparation leave', 'DD-MM-YYYY', 'only examples')
        ->and(array_slice($sheets['Student list'], 1))->toBe([
            ['A1', 'Aarav Shah', 'Class VI', 'A'],
            ['A2', 'Bela Rao', 'Class VI', 'A'],
            ['A3', 'Chirag Jain', 'Class VI', 'A'],
            ['B1', 'Dhruv Mehta', 'Class VI', 'B'],
        ]);
});

it('lists only a teacher\'s own class in the sample', function () {
    $teacher = studentAttendanceTeacher($this);

    $path = tempnam(sys_get_temp_dir(), 'sattt').'.xlsx';
    $this->files[] = $path;
    app(StudentAttendanceSampleService::class)->write($path, $this->session, $teacher);

    $list = array_slice(iterator_to_array(Sheet::rows($path, 'Student list')), 1);

    expect(array_column($list, 0))->toBe(['A1', 'A2', 'A3']);
});

it('leaves every sample row out when the sample is uploaded unchanged', function () {
    $content = $this->get(route('attendance.import.sample'))->streamedContent();
    $upload = UploadedFile::fake()->createWithContent('sample.xlsx', $content);

    $page = Livewire::test(StudentAttendanceImport::class)
        ->set('file', $upload)
        ->call('check')
        ->assertSet('totals.rows_in', 0)
        ->assertSet('totals.rows_out', 4)
        ->assertSee('Admission No SAMPLE-1 is not in the ERP.');

    expect(StudentAttendance::count())->toBe(0);
});

// ------------------------------------------------------------------- check

it('checks every row, writes nothing, and says why each row is left out', function () {
    $this->attendanceService = app(AttendanceService::class);
    $this->attendanceService->markStudentDay($this->enrollments['A3'], Carbon::parse('2026-09-07'), 'A', null, $this->admin->id);
    $before = StudentAttendance::count();

    $upload = studentAttendanceUpload([
        ['A1', 'Aarav Shah', 'VI', 'A', '07-09-2026', 'P', null],                // 2 in
        ['A2', 'bela  RAO', 'Class VI', 'Section A', '2026-09-07', 'absent', 'Fever'], // 3 in: label, any case
        ['9999', 'Nobody', null, null, '07-09-2026', 'P', null],                 // 4 unknown
        ['A1', 'Rohan Gupta', null, null, '05-09-2026', 'P', null],              // 5 name
        ['A2', 'Bela Rao', 'VII', null, '05-09-2026', 'P', null],                // 6 class
        ['A2', 'Bela Rao', null, null, '31-02-2026', 'P', null],                 // 7 bad date
        ['A2', 'Bela Rao', null, null, '10-09-2026', 'P', null],                 // 8 future
        ['A2', 'Bela Rao', null, null, '08-09-2026', 'P', null],                 // 9 holiday
        ['A2', 'Bela Rao', null, null, '06-09-2026', 'P', null],                 // 10 Sunday
        ['A2', 'Bela Rao', null, null, '04-09-2026', 'X', null],                 // 11 status
        ['A1', 'Aarav', null, null, '07-09-2026', 'L', null],                    // 12 repeated
        ['A3', 'Chirag Jain', 'VI', 'A', '07-09-2026', 'P', null],               // 13 already marked
        ['B1', 'Dhruv Mehta', 'VI', 'B', '09-09-2026', 'Half day', null],        // 14 in
        ['B1', 'Dhruv Mehta', null, 'A', '04-09-2026', 'P', null],               // 15 section
        ['A3', 'Chirag Jain', null, null, '04-09-2026', 'P', str_repeat('x', 121)], // 16 remark
    ], $this->files);

    $page = Livewire::test(StudentAttendanceImport::class)
        ->set('file', $upload)
        ->call('check')
        ->assertSet('done', false)
        ->assertSet('totals.rows_in', 3)
        ->assertSet('totals.rows_out', 12)
        ->assertSet('totals.students', 3)
        ->assertSee('Admission No 9999 is not in the ERP.');

    $reasons = studentAttendanceReasons($page);

    expect($reasons[4])->toContain('not in the ERP')
        ->and($reasons[5])->toContain('name does not match')->toContain('Aarav Shah')
        ->and($reasons[6])->toContain('Class does not match')
        ->and($reasons[7])->toContain('is not a date')
        ->and($reasons[8])->toContain('not come yet')
        ->and($reasons[9])->toContain('Ganesh Chaturthi')
        ->and($reasons[10])->toContain('Sunday')
        ->and($reasons[11])->toContain('Status "X" is not known')
        ->and($reasons[12])->toContain('Repeated row: line 2')
        ->and($reasons[13])->toContain('Already marked on 07/09/2026 (Absent)')
        ->and($reasons[15])->toContain('Class does not match')
        ->and($reasons[16])->toContain('Remark is too long')
        ->and(StudentAttendance::count())->toBe($before);
});

it('leaves out a teacher\'s rows for a class that is not theirs', function () {
    $this->actingAs(studentAttendanceTeacher($this));

    $page = Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload([
            ['A1', 'Aarav Shah', null, null, '07-09-2026', 'P', null],
            ['B1', 'Dhruv Mehta', null, null, '07-09-2026', 'P', null],
        ], $this->files))
        ->call('check')
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.rows_out', 1);

    expect(studentAttendanceReasons($page)[3])->toContain('Not your class');

    $page->call('import')->tap(fn ($p) => importAllParts($p))->assertSet('done', true);

    expect(StudentAttendance::where('student_id', $this->aarav->id)->exists())->toBeTrue()
        ->and(StudentAttendance::where('student_id', $this->dhruv->id)->exists())->toBeFalse();
});

it('refuses a sheet without the needed columns', function () {
    Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload([['A1', '07-09-2026']], $this->files, ['Admission No', 'Date']))
        ->call('check')
        ->assertSet('totals', null)
        ->assertSet('stored', null);
});

// ------------------------------------------------------------------ import

it('imports the good rows with the student\'s enrollment, class and section', function () {
    $page = Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload([
            ['A2', 'Bela Rao', 'VI', 'A', '07-09-2026', 'A', 'Fever'],
            ['B1', 'Dhruv Mehta', null, null, new DateTimeImmutable('2026-09-09'), 'PL', null],
            ['9999', 'Nobody', null, null, '07-09-2026', 'P', null],
        ], $this->files))
        ->call('check')
        ->assertSet('totals.rows_in', 2)
        ->call('askImport')
        ->assertSet('confirmingImport', true)
        ->assertSee('Import this attendance?')
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true)
        ->assertSet('totals.rows_in', 2)
        ->assertSet('totals.new', 2);

    $bela = StudentAttendance::where('student_id', $this->bela->id)->firstOrFail();
    $dhruv = StudentAttendance::where('student_id', $this->dhruv->id)->firstOrFail();

    expect($bela->date->toDateString())->toBe('2026-09-07')
        ->and($bela->status)->toBe('A')
        ->and($bela->remark)->toBe('Fever')
        ->and($bela->enrollment_id)->toBe($this->enrollments['A2']->id)
        ->and($bela->school_class_id)->toBe($this->six->id)
        ->and($bela->section_id)->toBe($this->a->id)
        ->and($bela->academic_session_id)->toBe($this->session->id)
        ->and($bela->marked_by)->toBe($this->admin->id)
        ->and($dhruv->date->toDateString())->toBe('2026-09-09')
        ->and($dhruv->status)->toBe('PL')
        ->and($dhruv->section_id)->toBe($this->b->id);

    // One activity line for the whole import, not one a part.
    expect(ActivityLog::where('action', 'attendance.students.imported')->count())->toBe(1);

    // Importing the same file twice does nothing new: the days are marked now.
    $page->call('import')->tap(fn ($p) => importAllParts($p))->assertSet('done', true);
    expect(StudentAttendance::count())->toBe(2);
});

it('imports a sheet over 200 rows in parts of 200, one student\'s day never split (owner 2026-11-14)', function () {
    $row = fn (int $n, ?string $no, ?string $date) => ['row' => $n, 'admission_no' => $no, 'date' => $date];
    $service = app(StudentAttendanceImportService::class);

    // "a1" and " A1" are one student: their 7 Sept rows stay together, so the repeat is still caught.
    $parts = $service->parts([
        $row(2, 'A1', '2026-09-07'), $row(3, 'B1', '2026-09-07'), $row(4, ' a1 ', '2026-09-07'), $row(5, 'B1', '2026-09-08'),
    ], 2);
    expect(array_map(fn (array $part) => array_column($part, 'row'), $parts))->toBe([[2, 4], [3, 5]]);

    $rows = [];
    for ($i = 0; $i < 450; $i++) {
        $rows[] = $row($i + 2, 'S'.($i % 50), '2026-09-'.str_pad((string) (1 + intdiv($i, 50)), 2, '0', STR_PAD_LEFT));
    }
    expect(array_map('count', $service->parts($rows)))->toBe([200, 200, 50]);

    // A part asked for twice is done once.
    Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload([['A2', 'Bela Rao', 'VI', 'A', '07-09-2026', 'A', null]], $this->files))
        ->call('check')
        ->call('import')
        ->assertSet('partsTotal', 1)
        ->call('importNext', 0)
        ->call('importNext', 0)
        ->assertSet('done', true)
        ->assertSet('totals.rows_in', 1);

    expect(StudentAttendance::count())->toBe(1)
        ->and(glob(storage_path('app/imports/student-attendance/run-*.json')) ?: [])->toBe([]);
});

it('changes days already marked only with the Replace tick', function () {
    app(AttendanceService::class)->markStudentDay($this->enrollments['A1'], Carbon::parse('2026-09-07'), 'P', null, $this->admin->id);
    $rows = [['A1', 'Aarav Shah', null, null, '07-09-2026', 'A', 'Fever']];

    Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload($rows, $this->files))
        ->call('check')
        ->assertSet('totals.rows_in', 0)
        ->assertSet('totals.rows_out', 1)
        // Ticking it checks the file again.
        ->set('replace', true)
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.replaced', 1)
        ->assertSee('1 day is already marked and will be changed.')
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true);

    $mark = StudentAttendance::where('student_id', $this->aarav->id)->sole();

    expect($mark->status)->toBe('A')->and($mark->remark)->toBe('Fever');
});

it('writes nothing into a closed session', function () {
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    Livewire::test(StudentAttendanceImport::class)
        ->assertSee('session is closed')
        ->set('file', studentAttendanceUpload([['A1', 'Aarav Shah', null, null, '07-09-2026', 'P', null]], $this->files))
        ->call('check')
        ->assertSet('totals', null);

    expect(fn () => app(StudentAttendanceImportService::class)->import(
        ['headings' => StudentAttendanceImportService::HEADINGS, 'rows' => []], true, $this->admin,
    ))->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------------ access

it('is refused to a user without Student attendance, on the page and the sample', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'support_staff')->value('id')]);
    expect(Gate::forUser($user)->allows('attendance.mark'))->toBeFalse();

    $this->actingAs($user);
    $this->get(route('attendance.import'))->assertForbidden();
    $this->get(route('attendance.import.sample'))->assertForbidden();
    Livewire::test(StudentAttendanceImport::class)->assertForbidden();
});

it('shows Import from Excel on Student attendance to who can mark', function () {
    Livewire::test(StudentAttendanceScreen::class)->assertSee('Import from Excel')->assertSee(route('attendance.import'));

    $this->get(route('attendance.import'))->assertOk()
        ->assertSee('Import student attendance')
        ->assertSee('Download sample file')
        ->assertSee('Back to student attendance');
});

it('shows Check and Import step by step on the busy cover, with real row counts', function () {
    $progress = RecordingProgressStream::bind();

    $page = Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload([
            ['A2', 'Bela Rao', 'VI', 'A', '07-09-2026', 'A', null],
            ['B1', 'Dhruv Mehta', null, null, '09-09-2026', 'P', null],
            ['9999', 'Nobody', null, null, '07-09-2026', 'P', null],
        ], $this->files))
        ->call('check')
        ->assertSet('totals.rows_in', 2);

    $check = $progress->messages();
    expect($check[0]['steps'])->toBe(['Reading the file', 'Checking the rows', 'Making the report'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and($progress->counts())->toContain('3 of 3 rows read')
        ->and($progress->counts())->toContain('3 of 3 rows')
        ->and(end($check)['finished'])->toBeTrue()
        ->and(end($check)['percent'])->toBe(100);

    $progress->forget();
    $page->call('import')->assertSet('done', false);

    // Import reads the file in its own request (owner, 2026-11-14)...
    $import = $progress->messages();
    expect($import[0]['steps'])->toBe(['Reading the file', 'Saving the attendance', 'Making the report'])
        ->and($progress->stepsSeen())->toBe([1, 2])
        ->and($progress->counts())->toContain('3 of 3 rows read');

    // ...then the cover counts the rows saved, part by part.
    expect($page->viewData('background')['count'])->toBe('0 of 3 rows');

    expect(importAllParts($page))->toBe(1);
    $page->assertSet('done', true)->assertSet('running', null)->assertSet('totals.rows_in', 2);
    expect($page->viewData('background'))->toBeNull();
});

// ------------------------------------------------------- rows not imported

it('gives back the rows left out under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    Storage::fake('local');

    $page = Livewire::test(StudentAttendanceImport::class)
        ->set('file', studentAttendanceUpload([
            ['A1', 'Aarav Shah', 'Class VI', 'A', '07-09-2026', 'P', null],
            ['A2', 'Bela Rao', 'Class VI', 'A', '07-09-2026', 'X', 'Late bus'],
            ['9999', 'Nobody', null, null, '07-09-2026', 'P', null],
        ], $this->files))
        ->call('check')
        ->assertSet('totals.rows_out', 2)
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true)
        ->assertSee('Download 2 rows not imported (Excel)');

    $file = downloadedWorkbook($page->call('downloadReport'));
    $this->files[] = $file;
    $rows = workbookSheets($file);

    // One sheet with the import's own name, so the import finds it again.
    expect(array_keys($rows))->toBe([StudentAttendanceImportService::SHEET]);
    $rows = $rows[StudentAttendanceImportService::SHEET];

    expect($rows[0])->toBe([...StudentAttendanceImportService::HEADINGS, 'Why not imported'])
        ->and(array_slice($rows[1], 0, 7))->toBe(['A2', 'Bela Rao', 'Class VI', 'A', '07-09-2026', 'X', 'Late bus'])
        ->and($rows[1][7])->toStartWith('Row 3: ')
        ->and($rows[2][0])->toBe(9999)
        ->and($rows[2][7])->toBe('Row 4: Admission No 9999 is not in the ERP.')
        ->and(StudentAttendance::count())->toBe(1);

    // Bela's status fixed; the "Why not imported" column goes back too.
    $fixed = fixedWorkbook($file, function (array $rows) {
        $rows[1][5] = 'P';

        return $rows;
    });

    Livewire::test(StudentAttendanceImport::class)
        ->set('file', $fixed)
        ->call('check')
        ->assertSet('totals.rows_in', 1)
        ->assertSet('totals.rows_out', 1)
        ->call('import')->tap(fn ($p) => importAllParts($p))
        ->assertSet('done', true);

    expect(StudentAttendance::count())->toBe(2)
        ->and(StudentAttendance::where('student_id', $this->bela->id)->value('status'))->toBe('P');

    // Again: Bela's day is marked now - left out, not written twice.
    Livewire::test(StudentAttendanceImport::class)
        ->set('file', fixedWorkbook($file, function (array $rows) {
            $rows[1][5] = 'P';

            return $rows;
        }))
        ->call('check')
        ->assertSet('totals.rows_in', 0)
        ->call('import')->tap(fn ($p) => importAllParts($p));

    expect(StudentAttendance::count())->toBe(2);
});
