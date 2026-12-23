<?php

use App\Exceptions\DomainRefusal;
use App\Jobs\ImportStaff;
use App\Livewire\StaffImports;
use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SheetImportChange;
use App\Models\Staff;
use App\Models\StaffImport;
use App\Models\StudentImport;
use App\Models\User;
use App\Services\Payroll\SalarySetupService;
use App\Services\PermissionService;
use App\Services\StaffExportService;
use App\Services\StaffImportService;
use App\Services\StaffService;
use App\Services\StudentImportService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Queue\WebQueueRunner;
use Illuminate\Http\UploadedFile;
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
| Staff -> Import: the export's own sheet read back. A value from a list must
| be on the list or the row stays out; a blank never blocks and never clears;
| an employee code already here is an update.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->neha = app(StaffService::class)->appoint([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT', 'department_code' => 'MATHS', 'employment_type_code' => 'PERMANENT',
        'joined_on' => '2020-06-01', 'status_code' => 'ACTIVE', 'is_teaching' => true,
        'first_name' => 'Neha', 'last_name' => 'Kulkarni', 'dob' => '1990-03-14', 'gender' => 'F',
        'nationality' => 'IN', 'mobile' => '9820011223', 'current_state_code' => 'MH',
        'is_tet_qualified' => true, 'is_cwsn' => false,
        'bank_code' => 'SBI', 'bank_account_no' => '001234567890', 'bank_ifsc' => 'SBIN0000001',
        'gross_salary' => '45000.00', 'experience_years' => '7.5', 'aadhaar' => '123412341234',
    ], $this->admin->id);
    // The form no longer writes the gross salary (payroll keeps it): a record
    // from before, with a figure and no salary version yet.
    Staff::query()->whereKey($this->neha->id)->toBase()->update(['gross_salary' => '45000.00']);
    $this->neha->refresh();

    // A sheet with these headings and rows, as the office would upload it.
    $this->sheet = function (array $headings, array $rows, string $name = 'staff.xlsx'): UploadedFile {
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
    $this->import = function (array $headings, array $rows): StaffImport {
        return app(StaffImportService::class)->start(($this->sheet)($headings, $rows), $this->admin)->fresh();
    };

    // The "Not imported" workbook, as rows of cells.
    $this->rejects = function (StaffImport $import): array {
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

it('appoints new staff and updates one already on the directory, by employee code', function () {
    $import = ($this->import)(
        ['Employee code', 'First name', 'Last name', 'Designation', 'Department', 'Gender', 'Date of birth', 'Mobile', 'Role in the system', 'Reports to', 'Gross monthly salary', 'Experience (years)'],
        [
            ['SPH-MEM-00001', 'Neha R.', '', '', '', '', '', '+91 98200 11999', '', '', '₹ 48,000', ''],
            ['', 'Ravi', 'Sen', 'office clerk', 'admin', 'male', '05/03/1985', '9830012345', 'office clerk', 'Neha Kulkarni (SPH-MEM-00001)', '', '12'],
            ['OLD/7', 'Anu', 'Roy', 'PRT', 'Primary wing', 'F', '1992-12-01', '', 'teacher', 'sph-mem-00001', '', ''],
        ],
    );

    expect($import->status)->toBe('DONE')
        ->and($import->total_rows)->toBe(3)
        ->and($import->processed_rows)->toBe(3)
        ->and($import->created_count)->toBe(2)
        ->and($import->updated_count)->toBe(1)
        ->and($import->rejected_count)->toBe(0)
        ->and($import->rejects_path)->toBeNull();

    $neha = $this->neha->fresh();
    expect($neha->first_name)->toBe('Neha R.')
        ->and($neha->last_name)->toBe('Kulkarni')
        ->and($neha->mobile)->toBe('9820011999')
        ->and($neha->gross_salary)->toBe('48000.00')
        ->and($neha->designation_code)->toBe('TGT');

    // Blank code: the next one in the series, as on the form.
    $ravi = Staff::where('first_name', 'Ravi')->firstOrFail();
    expect($ravi->employee_code)->toBe('SPH-MEM-00002')
        ->and($ravi->designation_code)->toBe('CLERK')
        ->and($ravi->department_code)->toBe('ADMIN')
        ->and($ravi->gender)->toBe('M')
        ->and($ravi->dob->toDateString())->toBe('1985-03-05')
        ->and($ravi->role_id)->toBe(Role::where('code', 'clerk')->value('id'))
        ->and($ravi->reports_to_id)->toBe($this->neha->id)
        ->and($ravi->experience_years)->toBe('12.0')
        ->and($ravi->status)->toBe('ACTIVE');

    // A new code: appointed under it.
    $anu = Staff::where('employee_code', 'OLD/7')->firstOrFail();
    expect($anu->first_name)->toBe('Anu')
        ->and($anu->reports_to_id)->toBe($this->neha->id)
        ->and($anu->joined_on->toDateString())->toBe(now()->toDateString());
});

it('leaves what a person has alone where the sheet is blank', function () {
    $headings = ['Employee code', 'Designation', 'Department', 'Teaching staff', 'TET / CTET qualified', 'Date of birth', 'Gender',
        'Current state', 'Bank', 'IFSC', 'Gross monthly salary', 'Experience (years)', 'Mobile', 'Role in the system', 'Status', 'Date of joining'];
    $import = ($this->import)($headings, [array_merge(['SPH-MEM-00001'], array_fill(0, count($headings) - 1, ''))]);

    expect($import->updated_count)->toBe(1);

    $neha = $this->neha->fresh();
    expect($neha->is_teaching)->toBeTrue()
        ->and($neha->is_tet_qualified)->toBeTrue()
        ->and($neha->designation_code)->toBe('TGT')
        ->and($neha->department_code)->toBe('MATHS')
        ->and($neha->dob->toDateString())->toBe('1990-03-14')
        ->and($neha->gender)->toBe('F')
        ->and($neha->current_state_code)->toBe('MH')
        ->and($neha->bank_code)->toBe('SBI')
        ->and($neha->bank_account_no)->toBe('001234567890')
        ->and($neha->bank_ifsc)->toBe('SBIN0000001')
        ->and($neha->gross_salary)->toBe('45000.00')
        ->and($neha->experience_years)->toBe('7.5')
        ->and($neha->mobile)->toBe('9820011223')
        ->and($neha->role_id)->toBe(Role::where('code', 'teacher')->value('id'))
        ->and($neha->status_code)->toBe('ACTIVE')
        ->and($neha->joined_on->toDateString())->toBe('2020-06-01');
});

it('never writes back the masked or read-only columns', function () {
    $export = app(StaffExportService::class);
    $row = array_combine($export->headings(), iterator_to_array($export->rows(Staff::query()), false)[0]);
    $row['Login email'] = 'someone@example.com';
    $row['Subjects on the timetable'] = 'Physics';

    $import = ($this->import)(array_keys($row), [array_values($row)]);

    expect($import->updated_count)->toBe(1)->and($import->rejected_count)->toBe(0);

    $neha = $this->neha->fresh();
    // The export's own row read back changes nothing - masked values included.
    expect($neha->aadhaar)->toBe('123412341234')
        ->and($neha->bank_account_no)->toBe('001234567890')
        ->and($neha->user_id)->toBeNull()
        ->and($neha->canTeach()->count())->toBe(0)
        ->and($neha->first_name)->toBe('Neha')
        ->and($neha->joined_on->toDateString())->toBe('2020-06-01')
        ->and($neha->gross_salary)->toBe('45000.00');
});

it('appoints a person from a row with next to nothing on it - no field is required', function () {
    $import = ($this->import)(
        ['Employee code', 'First name', 'Last name', 'Date of birth', 'Gender', 'Mobile', 'Current city / town'],
        [
            ['', '', '', '', '', '', 'Howrah'],
            // An empty line in the sheet is nobody: skipped, not counted.
            ['', '', '', '', '', '', ''],
        ],
    );

    expect($import->created_count)->toBe(1)->and($import->total_rows)->toBe(1);

    $new = Staff::where('current_city', 'Howrah')->firstOrFail();
    expect($new->dob)->toBeNull()
        ->and($new->gender)->toBeNull()
        ->and($new->first_name)->toBe('')
        ->and($new->mobile)->toBe('')
        ->and($new->employee_code)->toBe('SPH-MEM-00002')
        ->and($new->status)->toBe('ACTIVE');

    // The directory and the drawer still open with a person like that on it.
    Livewire::test(StaffList::class)->assertOk()->call('view', $new->id)->assertOk();
});

it('keeps a row with a value not on its list out, and says why in the not-imported file', function () {
    Staff::create(['employee_code' => 'SPH-MEM-00050', 'first_name' => 'Gone', 'last_name' => 'Away', 'mobile' => '9000000000', 'joined_on' => '2020-01-01'])->delete();

    $headings = ['Employee code', 'First name', 'Designation', 'Department', 'Role in the system', 'Reports to', 'Date of birth', 'Gross monthly salary', 'Experience (years)', 'Email', 'Status'];
    $import = ($this->import)($headings, [
        ['', 'Ravi', 'Teachr', '', '', '', '', '', '', '', ''],
        ['', 'Mita', '', 'Astrology', '', '', '', '', '', '', ''],
        ['', 'Sona', '', '', 'Wizard', '', '', '', '', '', ''],
        ['', 'Joy', '', '', '', 'SPH-MEM-09999', '', '', '', '', ''],
        ['', 'Bina', '', '', '', '', '31/02/1990', '', '', '', ''],
        ['', 'Tara', '', '', '', '', '', 'forty thousand', '', '', ''],
        ['', 'Uma', '', '', '', '', '', '', '2.25', '', ''],
        ['', 'Vik', '', '', '', '', '', '', '', 'vik@', ''],
        ['SPH-MEM-00050', 'Gone', '', '', '', '', '', '', '', '', ''],
        ['SPH-MEM-00001', '', '', '', '', 'SPH-MEM-00001', '', '', '', '', ''],
        ['', 'Two', 'Teachr', 'Astrology', '', '', '', '', '', '', 'Sacked'],
        ['', 'Good', 'PGT', 'Science', 'Teacher', 'SPH-MEM-00001', '11/06/1988', '52000', '3.5', 'good@school.in', 'Active'],
    ]);

    expect($import->created_count)->toBe(1)
        ->and($import->updated_count)->toBe(0)
        ->and($import->rejected_count)->toBe(11)
        ->and($import->rejects_path)->not->toBeNull()
        ->and(Staff::whereIn('first_name', ['Ravi', 'Mita', 'Sona', 'Joy', 'Bina', 'Tara', 'Uma', 'Vik', 'Two'])->exists())->toBeFalse()
        ->and(Staff::where('first_name', 'Good')->exists())->toBeTrue()
        ->and(Staff::onlyTrashed()->where('employee_code', 'SPH-MEM-00050')->first()->first_name)->toBe('Gone');

    $rows = ($this->rejects)($import->fresh());
    $reasons = array_column(array_slice($rows, 1), count($headings));

    expect($rows[0])->toBe([...$headings, 'Why not imported'])
        ->and($rows)->toHaveCount(12)
        ->and($rows[1][1])->toBe('Ravi')
        ->and($rows[1][2])->toBe('Teachr')
        ->and($reasons[0])->toBe('Row 2: Designation "Teachr" is not on the Designations list.')
        ->and($reasons[1])->toBe('Row 3: Department "Astrology" is not on the Departments list.')
        ->and($reasons[2])->toBe('Row 4: Role in the system "Wizard" is not a staff role on Settings → Roles.')
        ->and($reasons[3])->toBe('Row 5: Reports to "SPH-MEM-09999" is not an employee code on the staff directory.')
        ->and($reasons[4])->toBe('Row 6: Date of birth "31/02/1990" is not a date. Write it as dd/mm/yyyy.')
        ->and($reasons[5])->toBe('Row 7: Gross monthly salary "forty thousand" is not a number.')
        ->and($reasons[6])->toBe('Row 8: Experience (years) "2.25" is not a number from 0 to 99.9, with at most one decimal place.')
        ->and($reasons[7])->toBe('Row 9: Email "vik@" is not an email address.')
        ->and($reasons[8])->toBe('Row 10: Employee code "SPH-MEM-00050" belongs to a member of staff who was removed from the directory.')
        ->and($reasons[9])->toBe('Row 11: Reports to: Neha Kulkarni cannot report to themselves.')
        // Every problem on a row is named, not just the first.
        ->and($reasons[10])->toBe('Row 12: Designation "Teachr" is not on the Designations list; Department "Astrology" is not on the Departments list; Status "Sacked" is not on the Staff statuses list.');

    // One sheet, with the import's own sheet name - upload it again as it is.
    $reader = new Reader;
    $reader->open(Storage::disk($import->disk)->path($import->fresh()->rejects_path));
    $names = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        $names[] = $sheet->getName();
    }
    $reader->close();

    expect($names)->toBe(['Staff']);

    // Downloaded behind a signed link only.
    $url = URL::temporarySignedRoute('staff.import.rejects', now()->addMinutes(30), ['import' => $import->id]);
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $this->get(route('staff.import.rejects', ['import' => $import->id]))->assertForbidden();
});

it('treats a leaving date as leaving, the way the form does', function () {
    ($this->import)(['Employee code', 'Date of leaving'], [['SPH-MEM-00001', '31/03/2026']]);

    $neha = $this->neha->fresh();
    expect($neha->left_on->toDateString())->toBe('2026-03-31')
        ->and($neha->status)->toBe('RESIGNED');

    // Back to Active: the leaving date goes.
    ($this->import)(['Employee code', 'Status'], [['SPH-MEM-00001', 'active']]);
    expect($this->neha->fresh()->left_on)->toBeNull()
        ->and($this->neha->fresh()->status)->toBe('ACTIVE');
});

it('reads yes and no in their usual spellings and ignores anything else', function () {
    ($this->import)(['Employee code', 'Teaching staff', 'CWSN', 'TET / CTET qualified'], [['SPH-MEM-00001', 'n', 'Y', 'maybe']]);

    $neha = $this->neha->fresh();
    expect($neha->is_teaching)->toBeFalse()
        ->and($neha->is_cwsn)->toBeTrue()
        // Not a yes or a no: left as it was.
        ->and($neha->is_tet_qualified)->toBeTrue();
});

it('reads a real Excel date cell and numbers typed as numbers', function () {
    ($this->import)(['First name', 'Date of birth', 'Date of joining', 'TET / CTET year', 'Training hours this year', 'Gross monthly salary'],
        [['Dilu', new DateTimeImmutable('1985-08-15'), 45000, 2019, 40, 32500.5]]);

    $dilu = Staff::where('first_name', 'Dilu')->firstOrFail();
    expect($dilu->dob->toDateString())->toBe('1985-08-15')
        ->and($dilu->joined_on->toDateString())->toBe('2023-03-15')
        ->and((int) $dilu->tet_year)->toBe(2019)
        ->and((int) $dilu->training_hours)->toBe(40)
        // Saved as the person's salary (the admin may set salaries); payroll
        // pays whole rupees, so the record carries payroll's 32,501.
        ->and($dilu->gross_salary)->toBe('32501.00')
        ->and(app(SalarySetupService::class)->monthlySalaryOf($dilu))->toBe('32501.00');
});

it('says which column is too long instead of an SQL error', function () {
    $import = ($this->import)(['First name', 'Current PIN code'], [['Long', '7000241234']]);

    expect($import->rejected_count)->toBe(1)
        ->and($import->rejects()->first()->reason)->toBe('Could not save: Current PIN code is too long.');
});

it('matches headings in any case, ignores unknown columns and copes with missing ones', function () {
    $service = app(StaffImportService::class);

    expect($service->columnsOf(['  first NAME ', 'Favourite colour', 'DESIGNATION', 'Employee Code']))
        ->toBe([0 => 'First name', 2 => 'Designation', 3 => 'Employee code']);

    $import = ($this->import)(['FIRST NAME', 'Favourite colour', 'designation'], [['Nila', 'Blue', 'pgt']]);
    expect($import->created_count)->toBe(1)
        ->and(Staff::where('first_name', 'Nila')->first()->designation_code)->toBe('PGT');
});

it('refuses a sheet whose headings are none of the export\'s, or with nobody on it', function () {
    $service = app(StaffImportService::class);

    expect(fn () => $service->start(($this->sheet)(['Name', 'Roll'], [['A', '1']]), $this->admin))
        ->toThrow(DomainRefusal::class, 'None of the headings');

    expect(fn () => $service->start(($this->sheet)(['First name'], []), $this->admin))
        ->toThrow(DomainRefusal::class, 'no staff under them');

    expect(StaffImport::count())->toBe(0);
});

it('runs one staff import at a time, apart from student imports', function () {
    config(['queue.default' => 'database']);
    app(StaffImportService::class)->start(($this->sheet)(['First name'], [['One']]), $this->admin);

    expect(fn () => app(StaffImportService::class)->start(($this->sheet)(['First name'], [['Two']]), $this->admin))
        ->toThrow(DomainRefusal::class, 'An import is still running');

    // A student import is its own queue of work and is not held up.
    $students = app(StudentImportService::class)->start(($this->sheet)(['First name'], [['Kid']]), $this->admin, $this->session->id);
    expect($students)->toBeInstanceOf(StudentImport::class);
});

it('reads a big sheet a chunk at a time, queueing itself again until done', function () {
    config(['queue.default' => 'database']);
    $rows = [];
    for ($i = 1; $i <= 230; $i++) {
        $rows[] = ["Person {$i}", 'PRT'];
    }

    $import = app(StaffImportService::class)->start(($this->sheet)(['First name', 'Designation'], $rows), $this->admin);
    expect(DB::table('jobs')->where('queue', 'imports')->count())->toBe(1);

    // One run by hand: a hundred rows, and the rest queued again.
    Queue::fake();
    (new ImportStaff($import->id))->handle(app(StaffImportService::class));
    Queue::assertPushedOn('imports', ImportStaff::class);

    $import->refresh();
    expect($import->status)->toBe('RUNNING')
        ->and($import->processed_rows)->toBe(StaffImportService::CHUNK_ROWS)
        ->and($import->next_row)->toBe(StaffImportService::CHUNK_ROWS + 1)
        ->and(Staff::where('first_name', 'like', 'Person %')->count())->toBe(StaffImportService::CHUNK_ROWS);
});

it('works the import through to the end from the web runner, numbering every new person', function () {
    config(['queue.default' => 'database']);
    $rows = [];
    for ($i = 1; $i <= 230; $i++) {
        $rows[] = ["Person {$i}"];
    }

    $import = app(StaffImportService::class)->start(($this->sheet)(['First name'], $rows), $this->admin);

    expect(app(WebQueueRunner::class)->drain(60))->toBeTrue();

    $import->refresh();
    expect($import->status)->toBe('DONE')
        ->and($import->created_count)->toBe(230)
        ->and(Staff::where('first_name', 'like', 'Person %')->count())->toBe(230)
        ->and(Staff::where('first_name', 'like', 'Person %')->distinct()->count('employee_code'))->toBe(230)
        ->and(Staff::where('first_name', 'Person 230')->value('employee_code'))->toBe('SPH-MEM-00231')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('uploads from the page and shows the import with its counts', function () {
    $upload = ($this->sheet)(['First name', 'Gender'], [['Mou', 'F'], ['Bad', 'X']], 'new-staff.xlsx');

    Livewire::test(StaffImports::class)
        ->assertSee('Upload a sheet')
        ->assertSee('No imports yet')
        ->set('file', UploadedFile::fake()->createWithContent('new-staff.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertHasNoErrors()
        ->assertSee('new-staff.xlsx')
        ->assertSee('Download 1 row not imported (Excel)')
        ->assertSee('Finished');

    expect(StaffImport::first()->created_count)->toBe(1)->and(StaffImport::first()->rejected_count)->toBe(1);
});

it('refuses a file that is not a spreadsheet on the page', function () {
    Livewire::test(StaffImports::class)
        ->set('file', UploadedFile::fake()->create('notes.pdf', 10))
        ->assertHasErrors('file');
});

it('lets a viewer read the imports but not import, and hides the button from them', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.view', 'staff.view:add'], true);
    $permissions->setMany($role, ['staff.view:edit', ...PageActions::EVERYDAY], false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    $upload = ($this->sheet)(['First name'], [['Sneak']]);

    Livewire::actingAs($viewer)->test(StaffImports::class)
        ->assertDontSee('Excel file (.xlsx or .csv')
        ->assertSee('needs Add and Edit')
        ->set('file', UploadedFile::fake()->createWithContent('s.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertDispatched('toast');

    expect(StaffImport::count())->toBe(0);

    Livewire::actingAs($viewer)->test(StaffList::class)->assertDontSee(route('staff.import'), false);
    Livewire::actingAs($this->admin)->test(StaffList::class)->assertSee(route('staff.import'), false);
});

it('keeps somebody without the staff directory off the import page and its downloads', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get(route('staff.import'))->assertForbidden();
});

it('opens the import page for the office', function () {
    $this->get(route('staff.import'))->assertOk()->assertSee('Import staff');
});

it('gives a blank template with the export headings', function () {
    Livewire::test(StaffImports::class)
        ->call('template')
        ->assertFileDownloaded('staff-import-template.xlsx');
});

it('finds the bank on the bank list by its name, any case, and refuses a bank that is not on it', function () {
    $import = ($this->import)(
        ['Employee code', 'Bank'],
        [['SPH-MEM-00001', '  hdfc bank ']],
    );

    expect($import->updated_count)->toBe(1)
        ->and($this->neha->fresh()->bank_code)->toBe('HDFC')
        ->and($this->neha->fresh()->lookupLabel('bank_code'))->toBe('HDFC Bank');

    $import = ($this->import)(
        ['Employee code', 'Bank'],
        [['SPH-MEM-00001', 'Bank of Nowhere']],
    );

    expect($import->rejected_count)->toBe(1)
        ->and($this->neha->fresh()->bank_code)->toBe('HDFC')
        ->and(($this->rejects)($import)[1])->toContain('Row 2: Bank "Bank of Nowhere" is not on the Banks list.');
});

/*
| A blank Employee code: the person is found by name before anybody new is
| added, so a sheet filled in by hand and uploaded twice never puts the staff
| on twice.
*/

it('updates the one person with the same name when the employee code is blank', function () {
    $import = ($this->import)(
        ['Employee code', 'First name', 'Last name', 'Date of birth', 'Specialisation'],
        [['', '  NEHA ', 'kulkarni', '14/03/1990', 'Algebra']],
    );

    expect($import->created_count)->toBe(0)
        ->and($import->updated_count)->toBe(1)
        ->and(Staff::count())->toBe(1)
        ->and($this->neha->fresh()->specialisation)->toBe('Algebra');

    $change = SheetImportChange::where('import_id', $import->id)->where('register', SheetImportChange::STAFF)->sole();
    expect($change->outcome)->toBe('updated')
        ->and($change->record_id)->toBe($this->neha->id);
});

it('leaves the staff count alone when the same sheet without codes is imported twice', function () {
    $headings = ['Employee code', 'First name', 'Last name', 'Mobile', 'Father name'];
    $rows = [
        ['', 'Ajay', 'Sharma', '9414612394', 'Ram Sharma'],
        ['', 'Jaimala', 'Gautam', '9414612394', ''],
        ['', 'Kiran', 'Bala', '', ''],
    ];

    $first = ($this->import)($headings, $rows);
    $second = ($this->import)($headings, $rows);

    expect($first->created_count)->toBe(3)
        ->and($second->created_count)->toBe(0)
        ->and($second->updated_count)->toBe(3)
        ->and($second->rejected_count)->toBe(0)
        ->and(Staff::count())->toBe(4);
});

it('adds a new person when the same name has a different date of birth', function () {
    $import = ($this->import)(
        ['Employee code', 'First name', 'Last name', 'Date of birth'],
        [['', 'Neha', 'Kulkarni', '01/01/1995']],
    );

    expect($import->created_count)->toBe(1)
        ->and(Staff::where('first_name', 'Neha')->count())->toBe(2)
        ->and($this->neha->fresh()->dob->toDateString())->toBe('1990-03-14');
});

it('leaves a row out, asking for the code, when two people with that name cannot be told apart', function () {
    ($this->import)(['Employee code', 'First name', 'Last name', 'Date of birth'], [['', 'Neha', 'Kulkarni', '01/01/1995']]);
    expect(Staff::where('first_name', 'Neha')->count())->toBe(2);

    $import = ($this->import)(['Employee code', 'First name', 'Last name', 'Specialisation'], [['', 'Neha', 'Kulkarni', 'Algebra']]);

    expect($import->created_count)->toBe(0)
        ->and($import->updated_count)->toBe(0)
        ->and($import->rejected_count)->toBe(1)
        ->and(Staff::where('first_name', 'Neha')->count())->toBe(2)
        ->and(Staff::where('specialisation', 'Algebra')->exists())->toBeFalse();

    $why = collect(($this->rejects)($import)[1])->filter()->implode(' ');
    expect($why)->toContain('Neha Kulkarni matches 2 people already on the staff list. Fill in their Employee code on this row so the right one is updated.');
});

it('picks the right one of two people with the same name by their mobile', function () {
    ($this->import)(['Employee code', 'First name', 'Last name', 'Date of birth', 'Mobile'], [['', 'Neha', 'Kulkarni', '01/01/1995', '9000000001']]);
    $other = Staff::where('first_name', 'Neha')->where('id', '!=', $this->neha->id)->sole();

    $import = ($this->import)(
        ['Employee code', 'First name', 'Last name', 'Mobile', 'Specialisation'],
        [['', 'Neha', 'Kulkarni', '+91 90000 00001', 'Geometry']],
    );

    expect($import->updated_count)->toBe(1)
        ->and($import->rejected_count)->toBe(0)
        ->and($other->fresh()->specialisation)->toBe('Geometry')
        ->and($this->neha->fresh()->specialisation)->toBeNull();
});

it('shows Import step by step on the busy cover, with the rows read', function () {
    $progress = RecordingProgressStream::bind();
    $upload = ($this->sheet)(['First name', 'Gender'], [['Mou', 'F'], ['Bad', 'X']], 'steps.xlsx');

    Livewire::test(StaffImports::class)
        ->set('file', UploadedFile::fake()->createWithContent('steps.xlsx', file_get_contents($upload->getPathname())))
        ->call('import')
        ->assertHasNoErrors();

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Saving the file', 'Reading the file', 'Starting the import'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and($progress->counts())->toContain('2 of 2 rows read')
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100]);
});

it('covers the page while the staff rows are saved on the queue, and not once it is over', function () {
    Queue::fake();
    $import = app(StaffImportService::class)->start(($this->sheet)(['First name'], [['Asha'], ['Bela']], 'staff.xlsx'), $this->admin);

    expect(Livewire::test(StaffImports::class)->viewData('background'))->toMatchArray([
        'steps' => ['Saving the file', 'Starting the import', 'Saving the rows'],
        'step' => 2,
        'note' => 'staff.xlsx',
    ]);

    $import->update(['status' => 'RUNNING', 'processed_rows' => 1]);
    expect(Livewire::test(StaffImports::class)->viewData('background'))->toMatchArray([
        'step' => 3, 'count' => '1 of 2 rows', 'percent' => 60,
    ]);

    $import->update(['status' => 'DONE', 'processed_rows' => 2]);
    Livewire::test(StaffImports::class)->assertViewHas('background', null);
});

it('gives back the rows not imported under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    $headings = ['Employee code', 'First name', 'Designation', 'Date of birth'];
    $first = ($this->import)($headings, [
        ['', 'Ravi', 'Teachr', '03/04/1990'],
        ['', 'Mita', 'PGT', '31/02/1990'],
    ]);

    expect($first->rejected_count)->toBe(2);

    $url = URL::temporarySignedRoute('staff.import.rejects', now()->addMinutes(30), ['import' => $first->id]);
    $file = downloadedWorkbook($this->get($url)->assertOk()->baseResponse);
    $sheets = workbookSheets($file);

    expect(array_keys($sheets))->toBe(['Staff'])
        ->and($sheets['Staff'][0])->toBe([...$headings, 'Why not imported'])
        ->and($sheets['Staff'][1])->toBe(['', 'Ravi', 'Teachr', '03/04/1990', 'Row 2: Designation "Teachr" is not on the Designations list.']);

    $again = app(StaffImportService::class)->start(fixedWorkbook($file, function (array $rows) {
        $rows[1][2] = 'PGT';

        return $rows;
    }), $this->admin)->fresh();

    expect($again->status)->toBe('DONE')
        ->and($again->created_count)->toBe(1)
        ->and($again->rejected_count)->toBe(1)
        ->and(Staff::where('first_name', 'Ravi')->count())->toBe(1)
        ->and(Staff::where('first_name', 'Mita')->exists())->toBeFalse();
});
