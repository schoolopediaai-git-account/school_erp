<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\ImportChanges;
use App\Livewire\StaffImports;
use App\Livewire\StudentImports;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SheetImportChange;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\StaffImportService;
use App\Services\StaffService;
use App\Services\StudentImportService;
use App\Services\StudentService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Fakes\RecordingProgressStream;

/*
| "Build change list": an import made before imports kept their change list
| (1.17.0) gets one afterwards, from its stored sheet. A row with a code is
| that person; a blank code is the person the import added with that name.
| The values an update replaced were never kept - they say Not recorded.
*/

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->sheet = function (array $headings, array $rows, string $name = 'sheet.xlsx'): UploadedFile {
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

    // A student on the register long before the import.
    $this->tushar = app(StudentService::class)->admit([
        'admission_date' => '2026-04-01', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'first_name' => 'Tushar', 'last_name' => 'Das', 'gender' => 'M', 'status' => 'ACTIVE',
    ], $this->admin->id);
    Student::query()->whereKey($this->tushar->id)->toBase()->update(['created_at' => now()->subMonth()]);

    // A real student import, then its change list taken away - an import as
    // it was before 1.17.0.
    $this->oldStudentImport = function (): StudentImport {
        $import = app(StudentImportService::class)->start(($this->sheet)(
            ['Admission no', 'First name', 'Last name', 'Class', 'Date of birth', 'Aadhaar (masked)'],
            [
                ['SPH-00001', 'Tushar', 'Das', '', '11/06/2016', 'XXXX-XXXX-1234'],
                ['', 'Riya', 'Sen', 'class vi', '05/03/2015', ''],
                ['OLD/9', 'Anu', 'Roy', 'VI', '2014-12-01', ''],
                ['', 'Bad', 'Row', 'Class XII', '', ''],
            ],
            '11th Humanities.xlsx',
        ), $this->admin, $this->session->id)->fresh();

        SheetImportChange::where('register', 'students')->where('import_id', $import->id)->delete();

        return $import;
    };
});

it('builds the change list of an old student import: added, updated with Not recorded, rejects skipped', function () {
    $import = ($this->oldStudentImport)();
    expect($import->created_count)->toBe(2)->and($import->updated_count)->toBe(1)->and($import->rejected_count)->toBe(1);

    $service = app(StudentImportService::class);
    expect($service->rebuildChanges($import))->toBe(3);

    $lines = SheetImportChange::where('register', 'students')->where('import_id', $import->id)->orderBy('row_number')->get();
    expect($lines->pluck('row_number')->all())->toBe([1, 2, 3]);

    // Tushar: a code already on the register, before the import - updated.
    [$tushar, $riya, $anu] = $lines->all();
    expect($tushar->outcome)->toBe('updated')
        ->and($tushar->record_id)->toBe($this->tushar->id)
        ->and($tushar->who)->toBe('Tushar Das (SPH-00001)')
        ->and(collect($tushar->changes)->pluck('column')->all())->toBe(['Admission no', 'First name', 'Last name', 'Date of birth'])
        ->and($tushar->changes[3])->toBe(['column' => 'Date of birth', 'old' => 'Not recorded', 'new' => '11/06/2016', 'not_recorded' => true]);

    // Riya: no code - the student this import added with her name.
    $riyaRecord = Student::where('first_name', 'Riya')->sole();
    expect($riya->outcome)->toBe('created')
        ->and($riya->record_id)->toBe($riyaRecord->id)
        ->and($riya->who)->toBe('Riya Sen ('.$riyaRecord->admission_no.')')
        ->and($riya->changes)->toBe([
            ['column' => 'First name', 'old' => null, 'new' => 'Riya'],
            ['column' => 'Last name', 'old' => null, 'new' => 'Sen'],
            ['column' => 'Class', 'old' => null, 'new' => 'class vi'],
            ['column' => 'Date of birth', 'old' => null, 'new' => '05/03/2015'],
        ]);

    // Anu: a new code - added; a typed yyyy-mm-dd date shows as dd/mm/yyyy.
    expect($anu->outcome)->toBe('created')
        ->and(collect($anu->changes)->firstWhere('column', 'Date of birth')['new'])->toBe('01/12/2014');

    expect($service->rebuildMessage())
        ->toContain('Change list built: 2 added, 1 updated.')
        ->toContain('before 31/10/2026, so they show as Not recorded')
        ->not->toContain('could not be matched');
});

it('refuses a second time, a running import, and an import whose sheet is gone', function () {
    $import = ($this->oldStudentImport)();
    $service = app(StudentImportService::class);
    $service->rebuildChanges($import);

    expect(fn () => $service->rebuildChanges($import))->toThrow(DomainRefusal::class, 'already has its change list');
    expect(SheetImportChange::where('import_id', $import->id)->where('register', 'students')->count())->toBe(3);

    SheetImportChange::where('register', 'students')->where('import_id', $import->id)->delete();
    $import->update(['status' => 'RUNNING']);
    expect(fn () => $service->rebuildChanges($import))->toThrow(DomainRefusal::class, 'only for an import that has finished');

    $import->update(['status' => 'DONE']);
    Storage::disk($import->disk)->delete($import->path);
    expect(fn () => $service->rebuildChanges($import))->toThrow(DomainRefusal::class, 'no longer on the server');
    expect(SheetImportChange::where('import_id', $import->id)->where('register', 'students')->count())->toBe(0);
});

it('still writes, and says so, when a row can no longer be matched', function () {
    $import = ($this->oldStudentImport)();
    Student::where('admission_no', 'OLD/9')->sole()->forceDelete();

    $service = app(StudentImportService::class);
    expect($service->rebuildChanges($import))->toBe(2);
    expect($service->rebuildMessage())
        ->toContain('Change list built: 1 added, 1 updated.')
        ->toContain('The import itself counted 2 added and 1 updated.')
        ->toContain('1 row could not be matched to a person');
});

it('shows Build change list only for an old import, only to importers, and builds it from the page', function () {
    $fresh = app(StudentImportService::class)->start(($this->sheet)(['Admission no', 'First name'], [['SPH-00001', 'Tushar']], 'new.xlsx'), $this->admin, $this->session->id);
    $old = ($this->oldStudentImport)();

    Livewire::test(StudentImports::class)
        ->assertSeeHtml('wire:click="rebuildChanges('.$old->id.')"')
        ->assertDontSeeHtml('wire:click="rebuildChanges('.$fresh->id.')"')
        ->call('rebuildChanges', $old->id)
        ->assertDispatched('toast', fn ($name, $params) => $params['variant'] === 'success' && str_contains($params['message'], '2 added, 1 updated'))
        ->assertDontSeeHtml('wire:click="rebuildChanges('.$old->id.')"');

    expect(SheetImportChange::where('register', 'students')->where('import_id', $old->id)->count())->toBe(3);

    // A second press (a stale page) is refused in words.
    Livewire::test(StudentImports::class)
        ->call('rebuildChanges', $old->id)
        ->assertDispatched('toast', fn ($name, $params) => $params['variant'] === 'error' && str_contains($params['message'], 'already has its change list'));

    // Somebody who may read the imports but not import: no button, no build.
    SheetImportChange::where('register', 'students')->where('import_id', $old->id)->delete();
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['students.view'], true);
    $permissions->setMany($role, PageActions::EVERYDAY, false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)->test(StudentImports::class)
        ->assertSee('11th Humanities.xlsx')
        ->assertDontSee('Build change list')
        ->call('rebuildChanges', $old->id)
        ->assertDispatched('toast', fn ($name, $params) => $params['variant'] === 'error');

    expect(SheetImportChange::where('register', 'students')->where('import_id', $old->id)->count())->toBe(0);
});

it('shows Not recorded in italics with one note above an old import\'s lines', function () {
    $old = ($this->oldStudentImport)();
    app(StudentImportService::class)->rebuildChanges($old);

    Livewire::test(ImportChanges::class)
        ->set('import', (string) $old->id)
        ->assertSee('This sheet was imported before changes were tracked (31/10/2026). The values before an update were not saved.')
        ->assertSeeHtml('italic')
        ->assertSee('Not recorded');

    // An import that kept its own changes: no note.
    $fresh = app(StudentImportService::class)->start(($this->sheet)(['Admission no', 'First name'], [['SPH-00001', 'Tushar K']], 'new.xlsx'), $this->admin, $this->session->id);
    Livewire::test(ImportChanges::class)
        ->set('import', (string) $fresh->id)
        ->assertSee('Tushar K')
        ->assertDontSee('imported before changes were tracked');
});

it('builds the change list of an old staff import too', function () {
    $neha = app(StaffService::class)->appoint([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT', 'employment_type_code' => 'PERMANENT', 'joined_on' => '2020-06-01',
        'status_code' => 'ACTIVE', 'first_name' => 'Neha', 'last_name' => 'Kulkarni', 'gender' => 'F',
        'mobile' => '9820011223',
    ], $this->admin->id);
    Staff::query()->whereKey($neha->id)->toBase()->update(['created_at' => now()->subYear()]);
    $neha->refresh();

    $import = app(StaffImportService::class)->start(($this->sheet)(
        ['Employee code', 'First name', 'Last name', 'Mobile', 'PAN (masked)'],
        [
            [$neha->employee_code, 'Neha', 'Kulkarni', '9820011999', 'XXXXX1234X'],
            ['', 'Ravi', 'Sen', '9830012345', ''],
        ],
        'staff-old.xlsx',
    ), $this->admin)->fresh();
    SheetImportChange::where('register', 'staff')->where('import_id', $import->id)->delete();

    Livewire::test(StaffImports::class)
        ->assertSee('Build change list')
        ->call('rebuildChanges', $import->id)
        ->assertDispatched('toast', fn ($name, $params) => $params['variant'] === 'success' && str_contains($params['message'], '1 added, 1 updated'))
        ->assertDontSee('Build change list');

    $lines = SheetImportChange::where('register', 'staff')->where('import_id', $import->id)->orderBy('row_number')->get();
    $ravi = Staff::where('first_name', 'Ravi')->sole();

    expect($lines)->toHaveCount(2)
        ->and($lines[0]->outcome)->toBe('updated')
        ->and($lines[0]->record_id)->toBe($neha->id)
        ->and(collect($lines[0]->changes)->pluck('column')->all())->toBe(['Employee code', 'First name', 'Last name', 'Mobile'])
        ->and(collect($lines[0]->changes)->pluck('old')->unique()->all())->toBe(['Not recorded'])
        ->and($lines[1]->outcome)->toBe('created')
        ->and($lines[1]->record_id)->toBe($ravi->id);

    // A staff viewer without Edit sees no button.
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.view', 'staff.view:add'], true);
    $permissions->setMany($role, ['staff.view:edit', ...PageActions::EVERYDAY], false);
    app(RoleAbilities::class)->forget();
    SheetImportChange::where('register', 'staff')->where('import_id', $import->id)->delete();

    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))->test(StaffImports::class)
        ->assertSee('staff-old.xlsx')
        ->assertDontSee('Build change list');
});

it('shows Build change list step by step on the busy cover, with real counts', function () {
    $old = ($this->oldStudentImport)();
    $progress = RecordingProgressStream::bind();

    Livewire::test(StudentImports::class)->call('rebuildChanges', $old->id);

    $messages = $progress->messages();
    expect($messages[0]['steps'])->toBe(['Matching the rows to people', 'Saving the change list'])
        ->and($progress->stepsSeen())->toBe([1, 2])
        // All four rows of the sheet are gone through; the rejected one gets no line.
        ->and($progress->counts())->toContain('4 of 4 rows')
        ->and($progress->counts())->toContain('3 of 3 changes')
        ->and(end($messages))->toMatchArray(['finished' => true, 'percent' => 100])
        ->and(array_column($messages, 'percent'))->toBe(collect($messages)->pluck('percent')->sort()->values()->all());
});
