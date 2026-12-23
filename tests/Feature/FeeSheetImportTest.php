<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\FeeSheetImport;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeGroup;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fakes\RecordingProgressStream;

/*
| Class-wise fees from one Excel sheet (M08-47..M08-51): the template, the
| strict check (nothing is created to make a name fit), the preview, and the
| save into each class's fee group.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'St. Joseph First Step School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->pgroup = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'PG', 'name' => 'P.Group', 'sequence' => 1]);
    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    $this->three = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'III', 'name' => 'Class III', 'sequence' => 30]);
    $this->four = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IV', 'name' => 'Class IV', 'sequence' => 40]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);
    $this->sheets = app(FeeSheetService::class);

    // Quarterly, named as the school's own sheet names them.
    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10');
    foreach (['April-June', 'July-Sept', 'Oct-Dec', 'Jan-Mar'] as $i => $name) {
        FeePlanInstalment::query()->where('fee_plan_id', $this->quarterly->id)->where('seq', $i + 1)->update(['name' => $name]);
    }

    $this->once = $this->fees->savePlan(['code' => 'ONE', 'name' => 'One-time', 'cycle' => FeePlan::ONE_TIME]);
    $this->fees->generateInstalments($this->once, $this->session, '2026-04-10');

    $this->admission = $this->fees->saveHead(['code' => 'ADM', 'name' => 'Admission Fee', 'kind_code' => 'ADMISSION', 'applies_to_code' => 'NEW', 'charge_once' => true, 'sort_order' => 1, 'amount' => 4500, 'fee_plan_id' => $this->once->id]);
    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $this->quarterly->id]);

    $this->travelTo('2026-05-15 10:00:00');
});

const FS_HEADINGS = ['Class', 'Admission Fee', 'Tuition Fee - April-June', 'Tuition Fee - July-Sept', 'Tuition Fee - Oct-Dec', 'Tuition Fee - Jan-Mar'];

/** A sheet on disk, as Excel writes it. */
function fsSheet(array $headings, array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'fs').'.xlsx';
    Sheet::write($path, 'Class fees', $headings, $rows);

    return $path;
}

/** The St. Joseph sheet. */
function fsStJoseph(array $override = []): string
{
    $rows = array_replace([
        'P.Group' => ['P.Group', 0, 3600, 3600, 3600, 3600],
        'Class I' => ['Class I', 4500, 6900, 6900, 6900, 6900],
        'Class III' => ['Class III', 4500, 7500, 7500, 7500, 7500],
        'Class IV' => ['Class IV', 4500, 7500, 7500, 7500, 7500],
    ], $override);

    return fsSheet(FS_HEADINGS, array_values(array_filter($rows)));
}

function fsCheck(string $path): array
{
    return test()->sheets->check($path, test()->session);
}

function fsMessages(array $result): array
{
    return array_column($result['errors'], 'message');
}

/** A group's heads as name => yearly amount. */
function fsGroupAmounts(FeeGroup $group): array
{
    return $group->fresh()->heads->mapWithKeys(fn ($h) => [$h->name => (float) $h->pivot->amount])->all();
}

function fsEnrol(SchoolClass $class, string $first = 'Asha'): Student
{
    $student = Student::factory()->admittedOn('2024-04-01')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

/** A group linked to these classes, at these yearly amounts. */
function fsLinkedGroup(string $name, array $classes, array $amounts): FeeGroup
{
    $group = test()->groups->saveGroup(['name' => $name]);

    foreach ($amounts as $headId => $amount) {
        test()->groups->setGroupHead($group, $headId, $amount);
    }

    foreach ($classes as $class) {
        FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $class->id]);
    }

    return $group;
}

// ============================================================== template

it('builds the template from the ERP: a row per class, a column per instalment, today\'s amounts', function () {
    $fine = $this->fees->saveHead(['code' => 'LIB', 'name' => 'Library fine', 'kind_code' => 'OTHER', 'sort_order' => 9, 'amount' => 10, 'fee_plan_id' => $this->quarterly->id]);
    FeeHead::query()->whereKey($fine->id)->update(['system_key' => FeeHead::SYSTEM_LIBRARY_FINE]);
    $this->fees->saveHead(['code' => 'OLD', 'name' => 'Old Fee', 'kind_code' => 'OTHER', 'amount' => 100, 'fee_plan_id' => $this->quarterly->id, 'is_active' => false]);

    fsLinkedGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);

    $response = $this->sheets->template($this->session);
    ob_start();
    $response->sendContent();
    $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
    file_put_contents($path, ob_get_clean());

    $rows = iterator_to_array(Sheet::rows($path));

    expect($rows[0])->toBe(FS_HEADINGS)
        ->and(array_map(fn ($r) => $r[0], array_slice($rows, 1)))->toBe(['P.Group', 'Class I', 'Class III', 'Class IV'])
        ->and(array_map('floatval', array_slice($rows[2], 1)))->toBe([4500.0, 6900.0, 6900.0, 6900.0, 6900.0])
        ->and(array_map('floatval', array_slice($rows[1], 1)))->toBe([0.0, 0.0, 0.0, 0.0, 0.0]);

    // A monthly head brings twelve columns.
    $monthly = $this->fees->savePlan(['code' => 'MON', 'name' => 'Monthly', 'cycle' => FeePlan::MONTHLY]);
    $this->fees->generateInstalments($monthly, $this->session, '2026-04-10');
    $this->fees->saveHead(['code' => 'BUS', 'name' => 'Transport Fee', 'kind_code' => 'TRANSPORT', 'sort_order' => 3, 'amount' => 12000, 'fee_plan_id' => $monthly->id]);

    $labels = array_column($this->sheets->columns($this->session), 'label');
    expect($labels)->toHaveCount(5 + 12)
        ->and($labels[5])->toBe('Transport Fee - April')
        ->and($labels[16])->toBe('Transport Fee - March');
});

it('downloads the template from its route, and only with Fee setup', function () {
    $this->get(route('fees.setup.import.template'))->assertOk()->assertDownload('class-fees-2026-27.xlsx');

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]));
    $this->get(route('fees.setup.import.template'))->assertForbidden();
    $this->get(route('fees.setup.import'))->assertForbidden();
});

// ================================================================= check

it('imports a sheet where everything matches: a group per class, yearly amounts, totals for existing and new', function () {
    $result = fsCheck(fsStJoseph());

    expect($result['errors'])->toBe([]);

    $preview = $result['preview'];
    $one = collect($preview['classes'])->firstWhere('class', 'Class I');

    expect($preview['creates'])->toBe(4)
        ->and($one['amounts'])->toBe([$this->admission->id => 4500.0, $this->tuition->id => 27600.0])
        ->and($one['continuing'])->toBe(27600.0)
        ->and($one['new'])->toBe(32100.0)
        ->and($one['groups'][0])->toMatchArray(['name' => 'Class I Fee', 'action' => 'create']);

    $saved = $this->sheets->apply($preview, $this->session);

    expect($saved)->toMatchArray(['created' => 4, 'updated' => 0, 'changed' => 7]);

    $group = FeeGroup::where('name', 'Class I Fee')->firstOrFail();
    expect(fsGroupAmounts($group))->toBe(['Admission Fee' => 4500.0, 'Tuition Fee' => 27600.0])
        ->and($group->classes->pluck('name')->all())->toBe(['Class I'])
        // P.Group pays no admission fee: the head is not in its group.
        ->and(fsGroupAmounts(FeeGroup::where('name', 'P.Group Fee')->firstOrFail()))->toBe(['Tuition Fee' => 14400.0])
        ->and(ActivityLog::where('action', 'fee.sheet_imported')->count())->toBe(1);
});

it('forgives letter case and extra spaces, nothing else', function () {
    $result = fsCheck(fsSheet(
        ['  class ', 'ADMISSION  FEE', 'tuition fee-april-june', 'Tuition Fee  -  July-Sept', 'Tuition Fee - Oct-Dec', 'Tuition Fee - Jan-Mar'],
        [['  class i ', 4500, 6900, 6900, 6900, 6900]],
    ));

    expect($result['errors'])->toBe([])
        ->and($result['preview']['classes'][0]['class'])->toBe('Class I');
});

it('stops on a class the ERP does not have, and creates nothing', function () {
    $result = fsCheck(fsStJoseph(['Class I' => ['Class 1', 4500, 6900, 6900, 6900, 6900]]));

    expect($result['preview'])->toBeNull()
        ->and($result['errors'][0])->toMatchArray(['row' => 3, 'column' => 'A', 'message' => 'There is no class called "Class 1" in the ERP.'])
        ->and($result['errors'][0]['fix'])->toContain('P.Group, Class I, Class III, Class IV')
        ->and(SchoolClass::count())->toBe(4)
        ->and(FeeGroup::count())->toBe(0);
});

it('stops on a head the ERP does not have', function () {
    $headings = FS_HEADINGS;
    $headings[2] = 'Tution Fee - April-June';

    $result = fsCheck(fsSheet($headings, [['Class I', 4500, 6900, 6900, 6900, 6900]]));

    expect(fsMessages($result))->toContain('There is no fee head called "Tution Fee - April-June" in the ERP.')
        ->and(fsMessages($result))->toContain('The column "Tuition Fee - April-June" is missing.')
        ->and(FeeHead::count())->toBe(2);
});

it('stops on an instalment the head\'s plan does not have', function () {
    $headings = FS_HEADINGS;
    $headings[5] = 'Tuition Fee - January-March';

    $result = fsCheck(fsSheet($headings, [['Class I', 4500, 6900, 6900, 6900, 6900]]));

    expect($result['errors'][0])->toMatchArray([
        'row' => 1, 'column' => 'F',
        'message' => 'Tuition Fee has no instalment called "January-March".',
    ])->and($result['errors'][0]['fix'])->toContain('"April-June", "July-Sept", "Oct-Dec", "Jan-Mar"');
});

it('stops on an extra column, a repeated column and a repeated class', function () {
    $result = fsCheck(fsSheet(
        [...FS_HEADINGS, 'fees (2025)', 'Admission Fee'],
        [['Class I', 4500, 6900, 6900, 6900, 6900, 2300, 4500], ['class i', 4500, 6900, 6900, 6900, 6900, 2300, 4500]],
    ));

    expect(fsMessages($result))->toContain('There is no fee head called "fees (2025)" in the ERP.')
        ->and(fsMessages($result))->toContain('The column "Admission Fee" is there twice (also column B).');

    $dup = fsCheck(fsSheet(FS_HEADINGS, [['Class I', 4500, 6900, 6900, 6900, 6900], ['CLASS I', 4500, 6900, 6900, 6900, 6900]]));
    expect(fsMessages($dup))->toBe(['Class I is in the sheet twice (also row 2).']);
});

it('stops on a negative amount and on text in an amount', function () {
    $result = fsCheck(fsStJoseph([
        'Class I' => ['Class I', -4500, 6900, 6900, 6900, 6900],
        'Class III' => ['Class III', 4500, 'seven thousand', 7500, 7500, 7500],
    ]));

    expect($result['errors'])->toHaveCount(2)
        ->and($result['errors'][0])->toMatchArray(['row' => 3, 'column' => 'B', 'message' => 'Admission Fee for Class I: the amount cannot be below 0.'])
        ->and($result['errors'][1])->toMatchArray(['row' => 4, 'column' => 'C', 'message' => 'Tuition Fee - April-June for Class III: "seven thousand" is not an amount.']);
});

it('stops when one head\'s instalments are not the even split of the year', function () {
    $result = fsCheck(fsStJoseph(['Class I' => ['Class I', 4500, 6900, 6900, 7000, 6900]]));

    expect($result['errors'][0])->toMatchArray([
        'row' => 3, 'column' => 'Tuition Fee',
        'message' => 'Tuition Fee for Class I: every instalment must be the same amount (the ERP splits the year evenly).',
    ]);

    // The ERP's own split - the odd paise on the first - is accepted.
    expect(fsCheck(fsStJoseph(['Class I' => ['Class I', 4500, 2500.01, 2500, 2500, 2500]]))['errors'])->toBe([]);
});

it('stops when classes sharing a group carry different amounts', function () {
    $senior = fsLinkedGroup('CLASS (III-IV) FEE', [$this->three, $this->four], [$this->admission->id => 4500, $this->tuition->id => 28000]);

    $result = fsCheck(fsStJoseph(['Class IV' => ['Class IV', 4500, 8000, 8000, 8000, 8000]]));

    expect(fsMessages($result))->toBe([
        'Class III and Class IV share the fee group "CLASS (III-IV) FEE", so their Tuition Fee must be the same. Class III has ₹30,000.00, Class IV has ₹32,000.00.',
    ]);

    // The same amounts: one change to the shared group, both classes show it.
    $ok = fsCheck(fsStJoseph());
    $three = collect($ok['preview']['classes'])->firstWhere('class', 'Class III');

    expect($ok['errors'])->toBe([])
        ->and($three['groups'][0])->toMatchArray(['name' => 'CLASS (III-IV) FEE', 'action' => 'update', 'also_for' => ['Class IV']]);

    $this->sheets->apply($ok['preview'], $this->session);
    expect(fsGroupAmounts($senior))->toBe(['Admission Fee' => 4500.0, 'Tuition Fee' => 30000.0]);
});

// ================================================================= apply

it('takes a head out of the group on 0, and off the students billed on it who paid nothing (owner 2026-11-18)', function () {
    $group = fsLinkedGroup('Class I Fee', [$this->one], [$this->admission->id => 4500, $this->tuition->id => 27600]);

    $result = fsCheck(fsStJoseph(['Class I' => ['Class I', 0, 6900, 6900, 6900, 6900]]));
    expect($result['errors'])->toBe([]);

    $this->sheets->apply($result['preview'], $this->session);
    expect(fsGroupAmounts($group))->toBe(['Tuition Fee' => 27600.0]);

    // Billed through the group: a 0 now takes it off the student too.
    $student = fsEnrol($this->one);
    $this->groups->syncGroup($this->session, $group->id, [$student->id], [$student->id]);

    $result = fsCheck(fsStJoseph(['Class I' => ['Class I', 0, 0, 0, 0, 0]]));
    expect($result['errors'])->toBe([])
        ->and($result['preview']['spread'])->toBe(['changed' => 1, 'kept' => 0]);

    $saved = $this->sheets->apply($result['preview'], $this->session);
    expect($saved['spread'])->toMatchArray(['changed' => 1, 'kept' => 0])
        ->and((float) FeeDemand::where('student_id', $student->id)->where('fee_head_id', $this->tuition->id)->where('status', '!=', FeeDemand::CANCELLED)->sum('gross_amount'))->toBe(0.0);
});

it('re-bills students already billed who paid nothing at the new amount, as students given the group later (owner 2026-11-18)', function () {
    $group = fsLinkedGroup('Class I Fee', [$this->one], [$this->tuition->id => 24000]);
    $student = fsEnrol($this->one);
    $this->groups->syncGroup($this->session, $group->id, [$student->id], [$student->id]);

    $before = FeeDemand::where('student_id', $student->id)->orderBy('id')->pluck('gross_amount')->map(fn ($a) => (float) $a)->all();

    $result = fsCheck(fsStJoseph());
    $one = collect($result['preview']['classes'])->firstWhere('class', 'Class I');
    expect($one['billed'])->toBe(1)
        ->and($result['preview']['billed'])->toBe(1);

    $this->sheets->apply($result['preview'], $this->session);

    // The old lines are cancelled (reversed, not deleted) and the new amount billed.
    expect(fsGroupAmounts($group))->toBe(['Tuition Fee' => 27600.0, 'Admission Fee' => 4500.0])
        ->and($before)->toBe([6000.0, 6000.0, 6000.0, 6000.0])
        ->and(FeeDemand::where('student_id', $student->id)->where('status', FeeDemand::CANCELLED)->count())->toBe(4)
        ->and(FeeDemand::where('student_id', $student->id)->where('status', '!=', FeeDemand::CANCELLED)->orderBy('id')->pluck('gross_amount')->map(fn ($a) => (float) $a)->all())->toBe([6900.0, 6900.0, 6900.0, 6900.0]);

    // A student given the group now is billed the new amount.
    $late = fsEnrol($this->one, 'Ravi');
    $this->groups->syncGroup($this->session, $group->id, [$late->id], [$late->id]);
    expect((float) FeeDemand::where('student_id', $late->id)->where('fee_head_id', $this->tuition->id)->sum('gross_amount'))->toBeGreaterThan(24000.0);
});

it('changes nothing when the same sheet is imported a second time', function () {
    $path = fsStJoseph();
    $this->sheets->apply(fsCheck($path)['preview'], $this->session);

    $again = fsCheck($path);

    expect($again['errors'])->toBe([])
        ->and($again['preview']['changes'])->toBe(0)
        ->and(collect($again['preview']['classes'])->pluck('groups.0.action')->unique()->all())->toBe(['same'])
        ->and($this->sheets->apply($again['preview'], $this->session))->toMatchArray(['created' => 0, 'updated' => 0, 'changed' => 0])
        ->and(FeeGroup::count())->toBe(4)
        ->and(FeeGroupClass::count())->toBe(4)
        ->and(ActivityLog::where('action', 'fee.sheet_imported')->count())->toBe(1);
});

it('does not see another school\'s classes, heads or groups', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherClass = SchoolClass::create(['school_id' => $other->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    FeeHead::create([
        'school_id' => $other->id, 'code' => 'CMP', 'name' => 'Computer Fee', 'kind_id' => $this->tuition->kind_id,
        'applies_to_id' => $this->tuition->applies_to_id, 'amount' => 100, 'fee_plan_id' => null, 'is_active' => true,
    ]);

    expect(array_column($this->sheets->columns($this->session), 'label'))->not->toContain('Computer Fee');

    $result = fsCheck(fsSheet([...FS_HEADINGS, 'Computer Fee'], [['Class IX', 0, 0, 0, 0, 0, 100]]));

    expect(fsMessages($result))->toContain('There is no class called "Class IX" in the ERP.')
        ->and(fsMessages($result))->toContain('There is no fee head called "Computer Fee" in the ERP.')
        ->and(FeeGroupClass::query()->withoutGlobalScopes()->where('school_class_id', $otherClass->id)->exists())->toBeFalse(); // scope-exempt: proving the other school is untouched
});

// ================================================================ screen

it('runs on the screen: upload, the list of problems, a clean sheet, Save', function () {
    $bad = UploadedFile::fake()->createWithContent('fees.xlsx', (string) file_get_contents(fsStJoseph(['Class I' => ['Class 1', 4500, 6900, 6900, 6900, 6900]])));

    Livewire::test(FeeSheetImport::class)
        ->set('file', $bad)
        ->call('check')
        ->assertSet('preview', null)
        ->assertSee('There is no class called')
        ->assertSee('Nothing was imported.')
        ->call('startOver')
        ->set('file', UploadedFile::fake()->createWithContent('fees.xlsx', (string) file_get_contents(fsStJoseph())))
        ->call('check')
        ->assertSee('Check before saving')
        ->assertSee('32,100')
        ->set('confirmingSave', true)
        ->assertSee('Save these fees?')
        ->call('save')
        ->assertSee('Fees saved')
        ->assertDispatched('toast');

    expect(FeeGroup::count())->toBe(4);
});

it('is read only in a closed session', function () {
    $this->session->update(['is_locked' => true]);
    app(SchoolContext::class)->forget();

    Livewire::test(FeeSheetImport::class)->assertSee('session is closed');

    $preview = fsCheck(fsStJoseph())['preview'];
    expect(fn () => $this->sheets->apply($preview, $this->session->fresh()))->toThrow(DomainRefusal::class);
});

it('shows Check and Save step by step on the busy cover, with real counts', function () {
    $progress = RecordingProgressStream::bind();

    $page = Livewire::test(FeeSheetImport::class)
        ->set('file', UploadedFile::fake()->createWithContent('fees.xlsx', (string) file_get_contents(fsStJoseph())))
        ->call('check')
        ->assertSee('Check before saving');

    $check = $progress->messages();
    expect($check[0]['steps'])->toBe(['Reading the file', 'Checking each class', 'Working out the fee groups'])
        ->and($progress->stepsSeen())->toBe([1, 2, 3])
        ->and(collect($progress->counts())->contains(fn ($c) => preg_match('/^(\d+) of \1 rows$/', $c) === 1))->toBeTrue()
        ->and(end($check))->toMatchArray(['finished' => true, 'percent' => 100]);

    $progress->forget();
    $page->set('confirmingSave', true)->call('save')->assertSee('Fees saved');

    $save = $progress->messages();
    expect($save[0]['steps'])->toBe(['Saving the fees'])
        ->and(collect($progress->counts())->contains(fn ($c) => preg_match('/^(\d+) of \1 changes$/', $c) === 1))->toBeTrue()
        ->and(end($save)['finished'])->toBeTrue();
});

it('gives back the whole sheet with why on each row, and takes that file back fixed (owner 2026-11-13)', function () {
    Storage::fake('local');

    $page = Livewire::test(FeeSheetImport::class)
        ->set('file', UploadedFile::fake()->createWithContent('fees.xlsx', (string) file_get_contents(fsStJoseph([
            'Class I' => ['Class 1', 4500, 6900, 6900, 6900, 6900],
            'Class III' => ['Class III', 4500, 'abc', 7500, 7500, 7500],
        ]))))
        ->call('check')
        ->assertSet('preview', null)
        // All or nothing: every class row comes back, not only the wrong ones.
        ->assertSee('Download 4 rows not imported (Excel)');

    $file = downloadedWorkbook($page->call('downloadNotImported'));
    $sheets = workbookSheets($file);
    $rows = $sheets['Class fees'];

    expect(array_keys($sheets))->toBe(['Class fees'])
        ->and($rows[0])->toBe([...FS_HEADINGS, 'Why not imported'])
        ->and($rows)->toHaveCount(5)
        ->and(array_slice($rows[2], 0, 6))->toBe(['Class 1', 4500, 6900, 6900, 6900, 6900])
        ->and($rows[2][6])->toStartWith('Row 3: Column A: There is no class called "Class 1" in the ERP.')
        ->and($rows[3][6])->toStartWith('Row 4: ')
        ->and($rows[1][6])->toBe('Row 2: This row has no mistake. It was not saved because other rows have mistakes - nothing is saved until the whole sheet is right.');

    // Fixed, and uploaded as it is: the "Why not imported" column is not a
    // fee column, so it is not refused.
    Livewire::test(FeeSheetImport::class)
        ->set('file', fixedWorkbook($file, function (array $rows) {
            $rows[2][0] = 'Class I';
            $rows[3][2] = 7500;

            return $rows;
        }))
        ->call('check')
        ->assertSet('problems', [])
        ->assertSet('notImported', null)
        ->assertSee('Check before saving')
        ->set('confirmingSave', true)
        ->call('save');

    expect(FeeGroup::count())->toBe(4);
});
