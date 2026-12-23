<?php

use App\Exceptions\DomainRefusal;
use App\Http\Middleware\DrainQueueAfterResponse;
use App\Jobs\ImportStudents;
use App\Livewire\StudentImports;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\LwtcStudent;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SheetImportChange;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\StudentExportService;
use App\Services\StudentImportService;
use App\Services\StudentService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Content\UiTextStore;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Fakes\RecordingProgressStream;

/*
| Students -> Import: the export's own sheet read back. A value from a list
| must be on the list or the row stays out; a blank never blocks and never
| clears; an admission number already here is an update.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->seven->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->tushar = app(StudentService::class)->admit([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'roll_no' => '7',
        'first_name' => 'Tushar', 'last_name' => 'Das', 'dob' => '2016-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN', 'is_rte' => true, 'needs_transport' => true,
        'father_name' => 'Subodh Das', 'father_mobile' => '9804349062', 'father_occupation' => 'Service',
        'mother_name' => 'Ranu Das', 'mother_mobile' => '9804349063',
        'permanent_state_code' => 'WB', 'status' => 'ACTIVE',
    ], $this->admin->id);

    // A sheet with these headings and rows, as the office would upload it.
    $this->sheet = function (array $headings, array $rows, string $name = 'students.xlsx'): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headings));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return new UploadedFile($path, $name, null, null, true);
    };

    // Upload and run to the end (the test queue is sync).
    $this->import = function (array $headings, array $rows): StudentImport {
        $import = app(StudentImportService::class)->start(($this->sheet)($headings, $rows), $this->admin, $this->session->id);

        return $import->fresh();
    };

    // The "Not imported" workbook, as rows of cells.
    $this->rejects = function (StudentImport $import): array {
        $reader = new Reader;
        $reader->open(Storage::disk($import->disk)->path($import->rejects_path));
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();

        return $rows;
    };
});

it('admits a new student and updates one already on the register, by admission number', function () {
    $import = ($this->import)(
        ['Admission no', 'First name', 'Last name', 'Class', 'Section', 'Gender', 'Date of birth', 'Category', 'Father name', 'Father mobile'],
        [
            ['SPH-00001', 'Tushar Kumar', '', '', '', '', '', '', '', '+91 98043 49000'],
            ['', 'Riya', 'Sen', 'class vi', 'b', 'female', '05/03/2015', 'OBC', 'Amit Sen', '9830012345'],
            ['OLD/123', 'Anu', 'Roy', 'VII', 'A', 'F', '2014-12-01', '', '', ''],
        ],
    );

    expect($import->status)->toBe('DONE')
        ->and($import->total_rows)->toBe(3)
        ->and($import->processed_rows)->toBe(3)
        ->and($import->created_count)->toBe(2)
        ->and($import->updated_count)->toBe(1)
        ->and($import->rejected_count)->toBe(0)
        ->and($import->rejects_path)->toBeNull();

    $tushar = $this->tushar->fresh(['father']);
    expect($tushar->first_name)->toBe('Tushar Kumar')
        ->and($tushar->father->mobile)->toBe('9804349000')
        ->and($tushar->father->name)->toBe('Subodh Das');

    // Blank admission no: the next number in the series.
    $riya = Student::where('first_name', 'Riya')->firstOrFail();
    $enrol = Enrollment::where('student_id', $riya->id)->where('academic_session_id', $this->session->id)->firstOrFail();
    expect($riya->admission_no)->toBe('SPH-00002')
        ->and($riya->gender)->toBe('F')
        ->and($riya->category_code)->toBe('OBC')
        ->and($riya->dob->toDateString())->toBe('2015-03-05')
        ->and($riya->family_id)->not->toBeNull()
        ->and($riya->family_id)->not->toBe($tushar->family_id)
        ->and($riya->father?->name)->toBe('Amit Sen')
        ->and($enrol->school_class_id)->toBe($this->six->id)
        ->and($enrol->section_id)->toBe($this->b->id);

    // A new admission number: admitted under it.
    $anu = Student::where('admission_no', 'OLD/123')->firstOrFail();
    expect($anu->first_name)->toBe('Anu')
        ->and($anu->admission_date->toDateString())->toBe(now()->toDateString());
});

it('leaves what a student has alone where the sheet is blank', function () {
    $import = ($this->import)(
        ['Admission no', 'Class', 'Section', 'Roll no', 'Gender', 'Date of birth', 'RTE', 'School transport', 'Father name', 'Mother name', 'Mother mobile', 'State'],
        [['SPH-00001', '', '', '', '', '', '', '', '', '', '', '']],
    );

    expect($import->updated_count)->toBe(1);

    $tushar = $this->tushar->fresh(['father', 'mother', 'currentEnrollment']);
    expect($tushar->is_rte)->toBeTrue()
        ->and($tushar->needs_transport)->toBeTrue()
        ->and($tushar->gender)->toBe('M')
        ->and($tushar->dob->toDateString())->toBe('2016-06-11')
        ->and($tushar->permanent_state_code)->toBe('WB')
        ->and($tushar->father->name)->toBe('Subodh Das')
        ->and($tushar->mother->name)->toBe('Ranu Das')
        ->and($tushar->mother->mobile)->toBe('9804349063')
        ->and($tushar->currentEnrollment->school_class_id)->toBe($this->six->id)
        ->and($tushar->currentEnrollment->section_id)->toBe($this->a->id)
        ->and($tushar->currentEnrollment->roll_no)->toBe('7');
});

it('imports a row with next to nothing on it - no field is required', function () {
    $import = ($this->import)(
        ['Admission no', 'First name', 'Last name', 'Date of birth', 'Gender', 'Category', 'Place of birth'],
        [
            ['', '', '', '', '', '', 'Howrah'],
            // An empty line in the sheet is nobody: skipped, not counted.
            ['', '', '', '', '', '', ''],
        ],
    );

    expect($import->created_count)->toBe(1)->and($import->total_rows)->toBe(1);

    $new = Student::where('place_of_birth', 'Howrah')->firstOrFail();
    expect($new->dob)->toBeNull()
        ->and($new->gender)->toBeNull()
        ->and($new->category_code)->toBeNull()
        ->and($new->first_name)->toBe('')
        ->and($new->status)->toBe('ACTIVE')
        ->and($new->family_id)->not->toBeNull()
        ->and(Enrollment::where('student_id', $new->id)->where('academic_session_id', $this->session->id)->value('school_class_id'))->toBeNull()
        ->and(Enrollment::where('student_id', $new->id)->exists())->toBeTrue();
});

it('keeps a row whose list value is not on the list out, and says why in the not-imported file', function () {
    $headings = ['Admission no', 'First name', 'Gender', 'Class', 'Section', 'Parent ID', 'Date of birth'];
    $import = ($this->import)($headings, [
        ['', 'Ravi', 'Mle', '', '', '', ''],
        ['', 'Mita', '', 'Class IX', '', '', ''],
        ['', 'Sona', '', 'Class VII', 'B', '', ''],
        ['', 'Joy', '', '', '', 'SPH-PAR-09999', ''],
        ['', 'Bina', '', '', '', '', '31/02/2016'],
        ['', 'Tara', '', '', 'A', '', ''],
        ['', 'Good', 'M', 'VI', 'A', '', '11/06/2016'],
    ]);

    expect($import->created_count)->toBe(1)
        ->and($import->rejected_count)->toBe(6)
        ->and($import->rejects_path)->not->toBeNull()
        ->and(Student::whereIn('first_name', ['Ravi', 'Mita', 'Sona', 'Joy', 'Bina', 'Tara'])->exists())->toBeFalse()
        ->and(Student::where('first_name', 'Good')->exists())->toBeTrue();

    $rows = ($this->rejects)($import->fresh());
    $reasons = array_column(array_slice($rows, 1), 7);

    expect($rows[0])->toBe([...$headings, 'Why not imported'])
        ->and($rows)->toHaveCount(7)
        ->and($rows[1][1])->toBe('Ravi')
        ->and($rows[1][2])->toBe('Mle')
        ->and($reasons[0])->toBe('Row 2: Gender "Mle" is not on the Genders list.')
        ->and($reasons[1])->toBe('Row 3: Class "Class IX" is not a class of this school.')
        ->and($reasons[2])->toBe('Row 4: Section "B" is not a section of Class VII.')
        ->and($reasons[3])->toBe('Row 5: Parent ID "SPH-PAR-09999" is not a Parent ID on the register.')
        ->and($reasons[4])->toBe('Row 6: Date of birth "31/02/2016" is not a date. Write it as dd/mm/yyyy.')
        ->and($reasons[5])->toBe('Row 7: Section "A" needs a class - fill in the Class column.');

    // Downloaded behind a signed link only.
    $url = URL::temporarySignedRoute('students.import.rejects', now()->addMinutes(30), ['import' => $import->id]);
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $this->get(route('students.import.rejects', ['import' => $import->id]))->assertForbidden();
});

it('puts each student on the board the sheet gives, one the school offers', function () {
    $catalogue = app(LookupCatalogue::class);
    $this->school->boards()->attach($catalogue->find('board', 'ICSE'));
    $this->school->unsetRelation('boards');

    $import = ($this->import)(
        ['Admission no', 'First name', 'Board'],
        [
            ['SPH-00001', '', 'icse'],
            ['', 'Riya', 'ICSE'],
            ['', 'Anu', ''],
            ['', 'Mita', 'STATE'],
            ['', 'Ravi', 'Nonsense'],
        ],
    );

    expect($import->updated_count)->toBe(1)
        ->and($import->created_count)->toBe(2)
        ->and($import->rejected_count)->toBe(2)
        ->and($this->tushar->fresh()->board_code)->toBe('ICSE')
        ->and(Student::where('first_name', 'Riya')->value('board_id'))->toBe($catalogue->find('board', 'ICSE'))
        // A blank Board cell stays blank: no board is filled in for it.
        ->and(Student::where('first_name', 'Anu')->value('board_id'))->toBeNull();

    $reasons = array_column(array_slice(($this->rejects)($import->fresh()), 1), 3);
    expect($reasons[0])->toBe('Row 5: Board "STATE" is not one of this school\'s boards (System → School details).')
        ->and($reasons[1])->toBe('Row 6: Board "Nonsense" is not on the Boards list.');
});

it('puts a student into the family whose Parent ID the sheet gives', function () {
    $code = Family::find($this->tushar->family_id)->code;

    ($this->import)(['First name', 'Parent ID', 'Mother mobile'], [['Tamal', mb_strtolower($code), '9000000001']]);

    $tamal = Student::where('first_name', 'Tamal')->firstOrFail();
    expect($tamal->family_id)->toBe($this->tushar->family_id)
        // The family's mother, for every child in it.
        ->and($this->tushar->fresh()->mother->mobile)->toBe('9000000001')
        ->and($this->tushar->fresh()->mother->name)->toBe('Ranu Das');
});

it('reads yes and no in their usual spellings and ignores anything else', function () {
    $headings = ['Admission no', 'RTE', 'Single girl child', 'CWSN', 'School transport'];
    ($this->import)($headings, [['SPH-00001', 'n', 'Y', 'TRUE', 'maybe']]);

    $tushar = $this->tushar->fresh();
    expect($tushar->is_rte)->toBeFalse()
        ->and($tushar->is_single_girl_child)->toBeTrue()
        ->and($tushar->is_cwsn)->toBeTrue()
        // Not a yes or a no: left as it was.
        ->and($tushar->needs_transport)->toBeTrue();
});

it('reads a real Excel date cell and a date number', function () {
    ($this->import)(['First name', 'Date of birth', 'TC date'], [['Dilu', new DateTimeImmutable('2015-08-15'), 45000]]);

    $dilu = Student::where('first_name', 'Dilu')->firstOrFail();
    expect($dilu->dob->toDateString())->toBe('2015-08-15')
        ->and($dilu->tc_date->toDateString())->toBe('2023-03-15');
});

it('matches headings in any case, ignores unknown columns and copes with missing ones', function () {
    $service = app(StudentImportService::class);

    expect($service->columnsOf(['  first NAME ', 'Favourite colour', 'CLASS', 'Admission No']))
        ->toBe([0 => 'First name', 2 => 'Class', 3 => 'Admission no']);

    $import = ($this->import)(['FIRST NAME', 'Favourite colour', 'class'], [['Nila', 'Blue', 'Class VII']]);
    expect($import->created_count)->toBe(1);
    expect(Student::where('first_name', 'Nila')->first()->currentEnrollment->school_class_id)->toBe($this->seven->id);

    // Every export heading is one the import reads.
    $labels = app(StudentExportService::class)->labels();
    expect(count($service->columnsOf(app(StudentExportService::class)->headings())))->toBe(count($labels));
});

it('matches the school\'s own wording of a heading as well as the English', function () {
    app(UiTextStore::class)->set('First name', 'Given name');

    $service = app(StudentImportService::class);
    // The export now says "Given name"; a sheet from before still says "First name".
    expect(app(StudentExportService::class)->headings())->toContain('Given name')
        ->and($service->columnsOf(['Given name']))->toBe([0 => 'First name'])
        ->and($service->columnsOf(['First name']))->toBe([0 => 'First name']);
});

it('refuses a sheet whose headings are none of the export\'s, or with nobody on it', function () {
    $service = app(StudentImportService::class);

    expect(fn () => $service->start(($this->sheet)(['Name', 'Roll'], [['A', '1']]), $this->admin, $this->session->id))
        ->toThrow(DomainRefusal::class, 'None of the headings');

    expect(fn () => $service->start(($this->sheet)(['First name'], []), $this->admin, $this->session->id))
        ->toThrow(DomainRefusal::class, 'no students under them');

    expect(StudentImport::count())->toBe(0);
});

it('reads a big sheet a chunk at a time, queueing itself again until done', function () {
    config(['queue.default' => 'database']);
    $rows = [];
    for ($i = 1; $i <= 230; $i++) {
        $rows[] = ["Child {$i}", 'Class VI'];
    }

    $import = app(StudentImportService::class)->start(($this->sheet)(['First name', 'Class'], $rows), $this->admin, $this->session->id);
    expect(DB::table('jobs')->where('queue', 'imports')->count())->toBe(1);

    // One run by hand: a hundred rows, and the rest queued again.
    Queue::fake();
    (new ImportStudents($import->id))->handle(app(StudentImportService::class));
    Queue::assertPushedOn('imports', ImportStudents::class);

    $import->refresh();
    expect($import->status)->toBe('RUNNING')
        ->and($import->processed_rows)->toBe(StudentImportService::CHUNK_ROWS)
        ->and($import->next_row)->toBe(StudentImportService::CHUNK_ROWS + 1)
        ->and(Student::where('first_name', 'like', 'Child %')->count())->toBe(StudentImportService::CHUNK_ROWS);
});

it('works the import through to the end from the web runner', function () {
    config(['queue.default' => 'database']);
    $rows = [];
    for ($i = 1; $i <= 230; $i++) {
        $rows[] = ["Child {$i}", 'Class VI'];
    }

    $import = app(StudentImportService::class)->start(($this->sheet)(['First name', 'Class'], $rows), $this->admin, $this->session->id);

    expect(app(WebQueueRunner::class)->drain(60))->toBeTrue();

    $import->refresh();
    expect($import->status)->toBe('DONE')
        ->and($import->created_count)->toBe(230)
        ->and(Student::where('first_name', 'like', 'Child %')->count())->toBe(230)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(app(WebQueueRunner::class)->drain(5))->toBeFalse();
});

it('leaves the queue alone while another request holds the runner', function () {
    config(['queue.default' => 'database']);
    $import = app(StudentImportService::class)->start(($this->sheet)(['First name'], [['Lone']]), $this->admin, $this->session->id);

    $lock = Cache::lock(WebQueueRunner::LOCK, 60);
    $lock->get();

    expect(app(WebQueueRunner::class)->drain(5))->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and($import->fresh()->status)->toBe('QUEUED');

    $lock->release();
    expect(app(WebQueueRunner::class)->drain(5))->toBeTrue()
        ->and($import->fresh()->status)->toBe('DONE');
});

it('works the queue after a page only where the page has already gone to the browser', function () {
    config(['queue.default' => 'database']);
    $import = app(StudentImportService::class)->start(($this->sheet)(['First name'], [['Pakhi']]), $this->admin, $this->session->id);

    try {
        DrainQueueAfterResponse::$responseSentUsing = fn () => false;
        $this->get(route('dashboard'))->assertOk();
        expect($import->fresh()->status)->toBe('QUEUED');

        DrainQueueAfterResponse::$responseSentUsing = fn () => true;
        $this->get(route('dashboard'))->assertOk();
        expect($import->fresh()->status)->toBe('DONE')
            ->and(Student::where('first_name', 'Pakhi')->exists())->toBeTrue();
    } finally {
        DrainQueueAfterResponse::$responseSentUsing = null;
    }
});

it('uploads from the page and shows the import with its counts', function () {
    $upload = ($this->sheet)(['First name', 'Gender'], [['Mou', 'F'], ['Bad', 'X']], 'term-two.xlsx');

    Livewire::test(StudentImports::class)
        ->assertSee('Upload a sheet')
        ->assertSee('No imports yet')
        ->set('file', UploadedFile::fake()->createWithContent('term-two.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertHasNoErrors()
        ->assertSee('term-two.xlsx')
        ->assertSee('Download 1 row not imported (Excel)')
        ->assertSee('Finished');

    expect(StudentImport::first()->created_count)->toBe(1)->and(StudentImport::first()->rejected_count)->toBe(1);
});

it('refuses a file that is not a spreadsheet on the page', function () {
    Livewire::test(StudentImports::class)
        ->set('file', UploadedFile::fake()->create('notes.pdf', 10))
        ->assertHasErrors('file');
});

it('lets a viewer read the imports but not import, and hides the button from them', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['students.view'], true);
    $permissions->setMany($role, PageActions::EVERYDAY, false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    $upload = ($this->sheet)(['First name'], [['Sneak']]);

    Livewire::actingAs($viewer)->test(StudentImports::class)
        ->assertDontSee('Excel file (.xlsx or .csv')
        ->assertSee('need both Add and Edit')
        ->set('file', UploadedFile::fake()->createWithContent('s.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertDispatched('toast');

    expect(StudentImport::count())->toBe(0);

    Livewire::actingAs($viewer)->test(StudentList::class)->assertDontSee(route('students.import'), false);
    Livewire::actingAs($this->admin)->test(StudentList::class)->assertSee(route('students.import'), false);
});

it('opens the import page for the office', function () {
    $this->get(route('students.import'))->assertOk()->assertSee('Import students');
});

it('gives a blank template with the export headings', function () {
    Livewire::test(StudentImports::class)
        ->call('template')
        ->assertFileDownloaded('students-import-template.xlsx');
});

it('leaves a blank RTE cell alone: not given for a new student, unchanged for one already on file', function () {
    $this->tushar->forceFill(['is_rte' => true])->save();

    $import = ($this->import)(
        ['Admission no', 'First name', 'RTE'],
        [
            ['SPH-00001', '', ''],
            ['', 'Anu', ''],
            ['', 'Riya', 'Yes'],
        ],
    );

    expect($import->updated_count)->toBe(1)
        ->and($import->created_count)->toBe(2)
        ->and($this->tushar->fresh()->is_rte)->toBeTrue()
        // Not given: empty, so Incomplete data lists the student.
        ->and(Student::where('first_name', 'Anu')->value('is_rte'))->toBeNull()
        ->and(Student::where('first_name', 'Riya')->value('is_rte'))->toBeTruthy();
});

/*
| A blank Admission no: the student is found by name before anybody new is
| admitted, so a sheet filled in by hand and uploaded twice never puts the
| students on twice.
*/

it('updates the one student with the same name when the admission number is blank', function () {
    $import = ($this->import)(
        ['Admission no', 'First name', 'Last name', 'Date of birth', 'Father name', 'Place of birth'],
        [['', 'tushar', ' DAS ', '11/06/2016', 'Subodh  Das', 'Kolkata']],
    );

    expect($import->created_count)->toBe(0)
        ->and($import->updated_count)->toBe(1)
        ->and(Student::count())->toBe(1)
        ->and($this->tushar->fresh()->place_of_birth)->toBe('Kolkata')
        ->and(Enrollment::where('student_id', $this->tushar->id)->count())->toBe(1);

    $change = SheetImportChange::where('import_id', $import->id)->where('register', SheetImportChange::STUDENTS)->sole();
    expect($change->outcome)->toBe('updated')
        ->and($change->record_id)->toBe($this->tushar->id);
});

it('leaves the student count alone when the same sheet without admission numbers is imported twice', function () {
    $headings = ['Admission no', 'First name', 'Last name', 'Class', 'Section', 'Gender', 'Father name', 'Father mobile'];
    $rows = [
        ['', 'Riya', 'Sen', 'Class VI', 'B', 'F', 'Amit Sen', '9830012345'],
        ['', 'Anu', 'Roy', 'VII', 'A', 'F', '', ''],
    ];

    $first = ($this->import)($headings, $rows);
    $second = ($this->import)($headings, $rows);

    expect($first->created_count)->toBe(2)
        ->and($second->created_count)->toBe(0)
        ->and($second->updated_count)->toBe(2)
        ->and($second->rejected_count)->toBe(0)
        ->and(Student::count())->toBe(3)
        ->and(Enrollment::count())->toBe(3);
});

it('admits a new student when the same name has a different date of birth', function () {
    $import = ($this->import)(
        ['Admission no', 'First name', 'Last name', 'Date of birth'],
        [['', 'Tushar', 'Das', '01/01/2014']],
    );

    expect($import->created_count)->toBe(1)
        ->and(Student::where('first_name', 'Tushar')->count())->toBe(2)
        ->and($this->tushar->fresh()->dob->toDateString())->toBe('2016-06-11');
});

it('leaves a row out, asking for the admission number, when two students with that name cannot be told apart', function () {
    ($this->import)(['Admission no', 'First name', 'Last name', 'Date of birth'], [['', 'Tushar', 'Das', '01/01/2014']]);
    expect(Student::where('first_name', 'Tushar')->count())->toBe(2);

    $import = ($this->import)(['Admission no', 'First name', 'Last name', 'Place of birth'], [['', 'Tushar', 'Das', 'Kolkata']]);

    expect($import->updated_count)->toBe(0)
        ->and($import->created_count)->toBe(0)
        ->and($import->rejected_count)->toBe(1)
        ->and(Student::where('place_of_birth', 'Kolkata')->exists())->toBeFalse();

    $why = collect(($this->rejects)($import)[1])->filter()->implode(' ');
    expect($why)->toContain('Tushar Das matches 2 students already on the register. Fill in their Admission no on this row so the right one is updated.');
});

it('picks the right one of two students with the same name by their class, then by the father mobile', function () {
    ($this->import)(
        ['Admission no', 'First name', 'Last name', 'Date of birth', 'Class', 'Father name', 'Father mobile'],
        [['', 'Tushar', 'Das', '01/01/2014', 'VII', 'Mihir Das', '9000000001']],
    );
    $other = Student::where('first_name', 'Tushar')->where('id', '!=', $this->tushar->id)->sole();

    // The class tells them apart.
    $byClass = ($this->import)(['Admission no', 'First name', 'Last name', 'Class', 'Place of birth'], [['', 'Tushar', 'Das', 'VII', 'Howrah']]);
    expect($byClass->updated_count)->toBe(1)
        ->and($other->fresh()->place_of_birth)->toBe('Howrah')
        ->and($this->tushar->fresh()->place_of_birth)->toBeNull();

    // No class on the row: the father's mobile does.
    $byMobile = ($this->import)(['Admission no', 'First name', 'Last name', 'Father mobile', 'Place of birth'], [['', 'Tushar', 'Das', '9804349062', 'Kolkata']]);
    expect($byMobile->updated_count)->toBe(1)
        ->and($byMobile->rejected_count)->toBe(0)
        ->and($this->tushar->fresh()->place_of_birth)->toBe('Kolkata')
        ->and($other->fresh()->place_of_birth)->toBe('Howrah');
});

it('puts a student the sheet marks LWTC on Fees -> LWTC students, off the roll (owner 2026-11-12)', function () {
    $import = ($this->import)(
        ['Admission no', 'First name', 'Last name', 'Class', 'Section', 'Status'],
        [
            ['', 'Riya', 'Sen', 'VI', 'A', 'LWTC'],
            ['SPH-00001', '', '', '', '', 'LWTC'],
        ],
    );

    expect($import->created_count)->toBe(1)
        ->and($import->updated_count)->toBe(1)
        ->and($import->rejected_count)->toBe(0);

    $riya = Student::where('first_name', 'Riya')->firstOrFail();

    foreach ([$riya, $this->tushar] as $student) {
        $row = LwtcStudent::query()->where('student_id', $student->id)->first();

        expect($student->fresh()->status)->toBe('LWTC')
            ->and($row)->not->toBeNull()
            ->and($row->isOpen())->toBeTrue()
            ->and($row->previous_enrollment_status)->toBe('ACTIVE')
            ->and(Enrollment::query()->where('student_id', $student->id)->value('status'))->toBe('LWTC');
    }

    // Tushar was Active before: Make active again takes him back to it.
    expect(LwtcStudent::query()->where('student_id', $this->tushar->id)->value('previous_status_id'))
        ->toBe(app(LookupCatalogue::class)->id('student_status', 'ACTIVE'));
});

it('shows Import step by step on the busy cover, with the rows read', function () {
    $progress = RecordingProgressStream::bind();
    $upload = ($this->sheet)(['First name', 'Gender'], [['Mou', 'F'], ['Bad', 'X'], ['Rita', 'F']], 'steps.xlsx');

    Livewire::test(StudentImports::class)
        ->set('file', UploadedFile::fake()->createWithContent('steps.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertHasNoErrors();

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Saving the file', 'Reading the file', 'Starting the import'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and($progress->counts())->toContain('3 of 3 rows read')
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100])
        ->and(array_column($messages, 'percent'))->toBe(collect($messages)->pluck('percent')->sort()->values()->all());
});

it('never says Import finished when the sheet is refused', function () {
    $progress = RecordingProgressStream::bind();
    $upload = ($this->sheet)(['Nothing we know'], [['x']], 'wrong.xlsx');

    Livewire::test(StudentImports::class)
        ->set('file', UploadedFile::fake()->createWithContent('wrong.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertHasErrors('file');

    expect(collect($progress->messages())->where('finished', true))->toBeEmpty()
        ->and(StudentImport::count())->toBe(0);
});

it('covers the page with the import\'s steps while its rows are saved on the queue, and not once it is over', function () {
    Queue::fake();
    $import = app(StudentImportService::class)->start(
        ($this->sheet)(['First name'], [['Aru'], ['Bina'], ['Chiku'], ['Dola']], 'four.xlsx'),
        $this->admin,
        $this->session->id,
    );
    expect($import->status)->toBe('QUEUED');

    // Waiting for the queue: the file is kept, the import is starting.
    $page = Livewire::test(StudentImports::class);
    expect($page->viewData('background'))->toBe([
        'steps' => ['Saving the file', 'Starting the import', 'Saving the rows'],
        'step' => 2,
        'count' => null,
        'note' => 'four.xlsx',
        'percent' => 10,
        'finished' => false,
    ]);
    $page->assertSeeHtml('wire:poll.3s="tick"')
        ->assertSeeHtml('data-background="{&quot;steps&quot;:[&quot;Saving the file&quot;');

    // Saving: the real count from the row, and one bar for the whole run.
    $import->update(['status' => 'RUNNING', 'processed_rows' => 1]);
    $running = Livewire::test(StudentImports::class)->viewData('background');
    expect($running['step'])->toBe(3)
        ->and($running['count'])->toBe('1 of 4 rows')
        ->and($running['percent'])->toBe(40);

    // A row that has not moved for ten minutes is a lost job: no cover for ever.
    StudentImport::query()->whereKey($import->id)->update(['updated_at' => now()->subMinutes(11)]);
    expect(Livewire::test(StudentImports::class)->viewData('background'))->toBeNull();

    // Over: the page shows its result, no card.
    foreach (['DONE', 'FAILED'] as $status) {
        $import->update(['status' => $status]);
        Livewire::test(StudentImports::class)
            ->assertViewHas('background', null)
            ->assertSeeHtml('data-background=""')
            ->assertDontSeeHtml('wire:poll.3s="tick"');
    }
});

it('shows no cover on the import page when nothing is running', function () {
    Livewire::test(StudentImports::class)->assertViewHas('background', null);
});

it('gives back the rows not imported under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    $headings = ['Admission no', 'First name', 'Gender', 'Class', 'Date of birth'];
    $first = ($this->import)($headings, [
        ['', 'Mou', 'F', 'VI', '01/02/2015'],
        ['', 'Ravi', 'Mle', 'VI', '03/04/2015'],
        ['', 'Mita', 'F', 'Class IX', '05/06/2015'],
    ]);

    expect($first->created_count)->toBe(1)->and($first->rejected_count)->toBe(2);

    // The download: one sheet, the import's own name, the same columns in the
    // same order, the cells as typed, and the reason last.
    $url = URL::temporarySignedRoute('students.import.rejects', now()->addMinutes(30), ['import' => $first->id]);
    $file = downloadedWorkbook($this->get($url)->assertOk()->baseResponse);
    $sheets = workbookSheets($file);

    expect(array_keys($sheets))->toBe(['Students'])
        ->and($sheets['Students'][0])->toBe([...$headings, 'Why not imported'])
        ->and($sheets['Students'][1])->toBe(['', 'Ravi', 'Mle', 'VI', '03/04/2015', 'Row 3: Gender "Mle" is not on the Genders list.'])
        ->and($sheets['Students'][2])->toBe(['', 'Mita', 'F', 'Class IX', '05/06/2015', 'Row 4: Class "Class IX" is not a class of this school.']);

    // Ravi fixed, Mita not: the file goes back as it is - its "Why not
    // imported" column is not a refused heading.
    $fixed = fixedWorkbook($file, function (array $rows) {
        $rows[1][2] = 'M';

        return $rows;
    });
    $again = app(StudentImportService::class)->start($fixed, $this->admin, $this->session->id)->fresh();

    expect($again->status)->toBe('DONE')
        ->and($again->created_count)->toBe(1)
        ->and($again->rejected_count)->toBe(1)
        ->and(Student::where('first_name', 'Ravi')->count())->toBe(1)
        ->and(Student::where('first_name', 'Mita')->exists())->toBeFalse()
        ->and(workbookSheets(Storage::disk($again->disk)->path($again->rejects_path))['Students'][1][5])
        ->toBe('Row 3: Class "Class IX" is not a class of this school.');

    // The same file once more: Ravi is found, not added twice.
    $third = app(StudentImportService::class)->start(fixedWorkbook($file, function (array $rows) {
        $rows[1][2] = 'M';

        return $rows;
    }), $this->admin, $this->session->id)->fresh();

    expect($third->created_count)->toBe(0)
        ->and(Student::where('first_name', 'Ravi')->count())->toBe(1)
        ->and(Student::where('first_name', 'Mou')->count())->toBe(1);
});
