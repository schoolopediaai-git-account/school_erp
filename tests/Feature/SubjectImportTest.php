<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Settings\SubjectImport;
use App\Livewire\Settings\SubjectMaster;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\SubjectImportService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fakes\RecordingProgressStream;

/*
| Settings -> Subjects -> Import from Excel: sample file, check, import.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    $this->classI = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'I', 'sequence' => 10]);
    $this->classII = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'II', 'sequence' => 20]);

    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);
});

/** A workbook on disk with these lines under the sample's headings. */
function subjectSheet(array $rows, ?array $headings = null): string
{
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'subj-'.bin2hex(random_bytes(6)).'.xlsx';
    Sheet::writeBook($path, [['name' => 'Subjects', 'headings' => $headings ?? SubjectImportService::HEADINGS, 'rows' => $rows]]);

    return $path;
}

function subjectRow(array $cells): array
{
    $row = array_fill_keys(SubjectImportService::HEADINGS, null);

    return array_values(array_merge($row, $cells));
}

it('downloads a sample workbook with the Subjects and Help sheets', function () {
    $response = app(SubjectImportService::class)->sample();

    ob_start();
    $response->sendContent();
    $bytes = ob_get_clean();

    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sample-'.bin2hex(random_bytes(4)).'.xlsx';
    file_put_contents($path, $bytes);

    $rows = iterator_to_array(Sheet::rows($path, 'Subjects'), false);
    expect(Sheet::text($rows[0][0]))->toBe('Code *')
        ->and(count($rows))->toBeGreaterThan(3)
        ->and(iterator_to_array(Sheet::rows($path, 'Help'), false))->not->toBeEmpty();

    // The sample's own example lines import cleanly.
    $lines = app(SubjectImportService::class)->check($path, true);
    expect(collect($lines)->where('action', 'error')->all())->toBe([]);
});

it('checks each line and imports the good ones with their classes', function () {
    Subject::create(['school_id' => $this->school->id, 'code' => 'ENG', 'name' => 'English', 'source' => 'BOARD', 'type' => 'THEORY', 'category' => 'SCHOLASTIC']);

    $path = subjectSheet([
        subjectRow(['Code' => 'eng', 'Name' => 'English Language']),
        subjectRow(['Code' => 'MATH', 'Name' => 'Mathematics', 'Short name' => 'Maths', 'Whose subject' => 'Board subject', 'Examined as' => 'theory only', 'Theory pass marks' => 33, 'Classes' => 'All']),
        subjectRow(['Code' => 'GK', 'Name' => 'General Knowledge', 'Whose subject' => 'SCHOOL', 'Decides pass' => 'No', 'Classes' => 'II']),
        subjectRow(['Code' => 'BAD CODE', 'Name' => 'Bad']),
        subjectRow(['Code' => 'ART', 'Name' => 'Art', 'Subject category' => 'Painting', 'Classes' => 'IX']),
        subjectRow(['Code' => 'MATH', 'Name' => 'Maths again']),
    ]);

    $service = app(SubjectImportService::class);
    $lines = $service->check($path, true);

    expect(array_column($lines, 'action'))->toBe(['update', 'add', 'add', 'error', 'error', 'error'])
        ->and(implode(' ', $lines[4]['errors']))->toContain('Painting')->toContain('IX')
        ->and($lines[5]['errors'][0])->toContain('line 3');

    expect($service->import($lines, true))->toBe(['added' => 2, 'updated' => 1]);

    expect(Subject::where('code', 'ENG')->value('name'))->toBe('English Language');

    $math = Subject::where('code', 'MATH')->first();
    expect($math->short_name)->toBe('Maths')
        ->and($math->theory_pass_marks)->toBe(33)
        ->and($math->schoolClasses()->pluck('school_classes.id')->sort()->values()->all())->toBe([$this->classI->id, $this->classII->id]);

    $gk = Subject::where('code', 'GK')->first();
    expect($gk->source)->toBe('SCHOOL')
        ->and($gk->decides_pass)->toBeFalse()
        ->and($gk->schoolClasses()->pluck('school_classes.id')->all())->toBe([$this->classII->id]);

    expect(Subject::where('code', 'ART')->exists())->toBeFalse();
});

it('refuses a file without Code and Name headings', function () {
    $path = subjectSheet([['x', 'y']], ['Subject', 'Title']);

    app(SubjectImportService::class)->check($path, true);
})->throws(DomainRefusal::class);

it('runs from the drawer: upload, preview, import, list refreshed', function () {
    $path = subjectSheet([
        subjectRow(['Code' => 'HIN', 'Name' => 'Hindi', 'Classes' => 'I, II']),
        subjectRow(['Code' => '', 'Name' => 'No code']),
    ]);
    $file = UploadedFile::fake()->createWithContent('subjects.xlsx', file_get_contents($path));

    Livewire::test(SubjectImport::class)
        ->call('openDrawer')
        ->set('file', $file)
        ->assertSee('Will be added')
        ->assertSee('Code is empty.')
        ->call('askToImport')
        ->assertSet('confirming', true)
        ->call('import')
        ->assertDispatched('subjects-imported')
        // A line was left out: the drawer stays on the result, with that
        // line to download (owner 2026-11-13).
        ->assertSet('open', true)
        ->assertSet('imported.left_out', 1)
        ->assertSee('Download 1 row not imported (Excel)');

    expect(Subject::where('code', 'HIN')->first()->schoolClasses()->count())->toBe(2);

    Livewire::test(SubjectMaster::class)->assertSee('Import from Excel')->assertSee('Hindi');
});

it('keeps the drawer from somebody who may not add subjects', function () {
    $this->actingAs(User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'clerk'], ['name' => 'Clerk', 'scope' => 'staff'])->id]));

    Livewire::test(SubjectImport::class)->call('openDrawer')->assertForbidden();
});

it('takes a dot or a hyphen in a code, and no other symbol (owner 2026-11-12)', function () {
    $path = subjectSheet([
        subjectRow(['Code' => 'w.e.', 'Name' => 'Work Experience']),
        subjectRow(['Code' => 'MAT-APPLIED', 'Name' => 'Applied Mathematics']),
        subjectRow(['Code' => 'SOC_SCI', 'Name' => 'Social Science']),
        subjectRow(['Code' => 'G/SCI', 'Name' => 'General Science']),
        subjectRow(['Code' => 'IT TH', 'Name' => 'Information Technology']),
        subjectRow(['Code' => 'PHY&CHEM', 'Name' => 'Physics and Chemistry']),
        subjectRow(['Code' => 'ABCDEFGH-1234', 'Name' => 'Too long']),
    ]);

    $service = app(SubjectImportService::class);
    $lines = $service->check($path, true);

    expect(array_column($lines, 'action'))->toBe(['add', 'add', 'add', 'error', 'error', 'error', 'error'])
        ->and($lines[3]['errors'][0])->toBe('Code “G/SCI” must be letters, digits, _ . and - only, up to 12.');

    $service->import($lines, true);

    expect(Subject::where('code', 'W.E.')->value('name'))->toBe('Work Experience')
        ->and(Subject::where('code', 'MAT-APPLIED')->exists())->toBeTrue();
});

it('shows the check and the import step by step, with real counts', function () {
    $progress = RecordingProgressStream::bind();

    $path = subjectSheet([
        subjectRow(['Code' => 'HIN', 'Name' => 'Hindi']),
        subjectRow(['Code' => 'SAN', 'Name' => 'Sanskrit']),
        subjectRow(['Code' => '', 'Name' => 'No code']),
    ]);

    $page = Livewire::test(SubjectImport::class)
        ->call('openDrawer')
        ->set('file', UploadedFile::fake()->createWithContent('subjects.xlsx', file_get_contents($path)));

    // The check right after the upload.
    $check = $progress->messages();
    expect($check[0]['steps'])->toBe(['Reading the file', 'Checking the lines'])
        ->and($progress->stepsSeen())->toBe([1, 2])
        ->and($progress->counts())->toContain('3 of 3 rows read')
        ->and($progress->counts())->toContain('3 of 3 lines')
        ->and(end($check))->toMatchArray(['finished' => true, 'percent' => 100])
        ->and(array_column($check, 'percent'))->toBe(collect($check)->pluck('percent')->sort()->values()->all());

    $progress->forget();
    $page->call('import')->assertDispatched('subjects-imported');

    $import = $progress->messages();
    expect($import[0]['steps'])->toBe(['Reading the file', 'Checking the lines', 'Saving the subjects'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        // Only the two good lines are saved.
        ->and($progress->counts())->toContain('2 of 2 subjects')
        ->and(end($import)['finished'])->toBeTrue()
        ->and(array_column($import, 'percent'))->toBe(collect($import)->pluck('percent')->sort()->values()->all());
});

it('sends no finished message when the file is not a subject sheet', function () {
    $progress = RecordingProgressStream::bind();
    $path = subjectSheet([['x', 'y']], ['Subject', 'Title']);

    Livewire::test(SubjectImport::class)
        ->call('openDrawer')
        ->set('file', UploadedFile::fake()->createWithContent('subjects.xlsx', file_get_contents($path)))
        ->assertHasErrors('file');

    expect(collect($progress->messages())->where('finished', true))->toBeEmpty();
});

it('gives back the lines not imported under the sheet\'s own columns, and takes that file back fixed (owner 2026-11-13)', function () {
    Storage::fake('local');

    $path = subjectSheet([
        subjectRow(['Code' => 'HIN', 'Name' => 'Hindi', 'Classes' => 'I']),
        subjectRow(['Code' => 'SKT', 'Name' => 'Sanskrit', 'Classes' => 'IX']),
        subjectRow(['Code' => '', 'Name' => 'No code']),
    ]);

    $page = Livewire::test(SubjectImport::class)
        ->call('openDrawer')
        ->set('file', UploadedFile::fake()->createWithContent('subjects.xlsx', file_get_contents($path)))
        ->assertSee('Download 2 rows not imported (Excel)')
        ->call('import')
        ->assertSet('open', true)
        ->assertSet('imported', ['added' => 1, 'updated' => 0, 'left_out' => 2])
        ->assertSee('2 lines were not imported.')
        ->assertSee('Download 2 rows not imported (Excel)');

    $file = downloadedWorkbook($page->call('downloadNotImported'));
    $sheets = workbookSheets($file);

    expect(array_keys($sheets))->toBe(['Subjects'])
        ->and($sheets['Subjects'][0])->toBe([...SubjectImportService::HEADINGS, 'Why not imported'])
        ->and(array_slice($sheets['Subjects'][1], 0, 2))->toBe(['SKT', 'Sanskrit'])
        ->and($sheets['Subjects'][1][12])->toBe('IX')
        ->and($sheets['Subjects'][1][13])->toStartWith('Row 3: No class named')
        ->and($sheets['Subjects'][2][13])->toStartWith('Row 4: Code is empty.');

    // Sanskrit's class fixed, the line without a code not: the file goes back.
    $fixed = fixedWorkbook($file, function (array $rows) {
        $rows[1][12] = 'II';

        return $rows;
    }, 'subjects-fixed.xlsx');

    Livewire::test(SubjectImport::class)
        ->call('openDrawer')
        ->set('file', $fixed)
        ->assertHasNoErrors()
        ->call('import')
        ->assertSet('imported', ['added' => 1, 'updated' => 0, 'left_out' => 1]);

    expect(Subject::where('code', 'SKT')->first()?->schoolClasses()->pluck('name')->all())->toBe(['II'])
        ->and(Subject::where('code', 'HIN')->count())->toBe(1)
        ->and(Subject::count())->toBe(2);
});
