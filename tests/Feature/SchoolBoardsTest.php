<?php

use App\Livewire\Settings\SchoolProfile;
use App\Livewire\StudentForm;
use App\Livewire\StudentList;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\PermissionService;
use App\Services\StudentExportService;
use App\Services\StudentService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| A school can teach more than one board (owner, 2026-10-05). School details
| ticks the boards on offer; a student's Board choice shows only those. The
| main board stays the one that decides report cards, TCs and rules.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->class->sections()->attach($this->section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    app(SchoolContext::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
});

function boardsStudent(array $overrides = []): array
{
    return array_merge([
        'admission_date' => now()->toDateString(), 'admission_type_code' => 'NEW',
        'school_class_id' => test()->class->id, 'section_id' => test()->section->id,
        'first_name' => 'Aarav', 'last_name' => 'Sharma', 'dob' => '2014-06-11', 'gender' => 'M',
        'category_code' => 'GEN', 'nationality' => 'IN',
        'father_name' => 'Rakesh Sharma', 'father_mobile' => '9810012345', 'mother_name' => 'Sunita Sharma',
        'permanent_address' => '14 Rajouri Garden', 'permanent_city' => 'New Delhi',
        'permanent_district_id' => builtInDistrictId('DL', 'West Delhi'),
        'permanent_state_code' => 'DL', 'permanent_pin' => '110027',
        'emergency_name' => 'Rakesh Sharma', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9810012345',
        'status' => 'ACTIVE',
    ], $overrides);
}

/** What the list calls ICSE in this database. */
function icse(): string
{
    return (string) app(LookupCatalogue::class)->labelFor('board', 'ICSE');
}

function offerBoards(array $codes): void
{
    app(AcademicStructureService::class)->syncBoards(test()->school->fresh(), $codes);
    app(SchoolContext::class)->forget();
}

it('offers the main board when nothing else is ticked', function () {
    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE']);

    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->assertSet('form.boards', ['CBSE'])
        ->assertSee('Boards this school offers')
        ->assertSee('tick the others this school also teaches');
});

it('saves several boards on School details', function () {
    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('form.boards', ['CBSE', 'ICSE', 'STATE'])
        ->call('save')
        ->assertHasNoErrors();

    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE', 'ICSE', 'STATE'])
        ->and(DB::table('school_boards')->where('school_id', $this->school->id)->count())->toBe(3)
        // The main board is untouched.
        ->and($this->school->fresh()->board_code)->toBe('CBSE');
});

it('keeps the main board on offer even when it is left unticked', function () {
    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('form.boards', ['ICSE'])
        ->call('save')
        ->assertHasNoErrors();

    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE', 'ICSE']);

    // The service holds the same line for any other caller.
    offerBoards([]);
    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE']);
});

it('ticks a newly chosen main board and keeps the old one', function () {
    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('form.board', 'ICSE')
        ->assertSet('form.boards', ['CBSE', 'ICSE'])
        ->call('save')
        ->assertHasNoErrors();

    $school = $this->school->fresh();
    expect($school->board_code)->toBe('ICSE')
        ->and($school->offeredBoardCodes())->toBe(['CBSE', 'ICSE']);
});

it('refuses to untick a board students are still on, and says how many', function () {
    offerBoards(['CBSE', 'ICSE']);
    $service = app(StudentService::class);
    $service->admit(boardsStudent(['board_code' => 'ICSE']), $this->admin->id);
    $service->admit(boardsStudent(['first_name' => 'Diya', 'board_code' => 'ICSE']), $this->admin->id);

    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('form.name', 'Renamed School')
        ->set('form.boards', ['CBSE'])
        ->call('save')
        ->assertHasErrors(['form.boards'])
        ->tap(fn ($c) => fwrite(STDERR, 'ERR:'.json_encode($c->errors()->get('form.boards')).PHP_EOL))
        ->assertSee('2 students are on '.icse().' — move them first.');

    // Nothing of that save went through, the rename included.
    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE', 'ICSE'])
        ->and($this->school->fresh()->name)->toBe('Test School');
});

it('lets a board go once no student is on it', function () {
    offerBoards(['CBSE', 'ICSE']);
    $student = app(StudentService::class)->admit(boardsStudent(['board_code' => 'ICSE']), $this->admin->id);
    $student->delete();

    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('form.boards', ['CBSE'])
        ->call('save')
        ->assertHasNoErrors();

    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE']);
});

it('rejects a board that is not on the list', function () {
    Livewire::actingAs($this->admin)
        ->test(SchoolProfile::class)
        ->set('form.boards', ['CBSE', 'NOPE'])
        ->call('save')
        ->assertHasErrors(['form.boards.1']);
});

it('does not change the boards for a role that may only view School details', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['settings.school'], true);
    $permissions->setMany($role, PageActions::forPages(['settings.school']), false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)
        ->test(SchoolProfile::class)
        ->assertSee('Boards this school offers')
        ->set('form.boards', ['CBSE', 'ICSE'])
        ->call('save');

    expect($this->school->fresh()->offeredBoardCodes())->toBe(['CBSE']);
});

it('shows only the offered boards on the student form, the main board chosen', function () {
    $form = Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->assertSet('form.board_code', 'CBSE');
    expect(array_keys($form->instance()->options()['school_boards']))->toBe(['CBSE']);

    offerBoards(['CBSE', 'ICSE']);

    $form = Livewire::actingAs($this->admin)->test(StudentForm::class);
    expect(array_keys($form->instance()->options()['school_boards']))->toBe(['CBSE', 'ICSE'])
        ->and($form->instance()->options()['school_boards'])->not->toHaveKey('STATE');
});

it('refuses a board the school does not offer', function () {
    offerBoards(['CBSE', 'ICSE']);

    Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->set('form.school_class_id', $this->class->id)
        ->set('form.board_code', 'STATE')
        ->call('next')
        ->assertHasErrors(['form.board_code']);

    Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->set('form.school_class_id', $this->class->id)
        ->set('form.board_code', 'ICSE')
        ->call('next')
        ->assertHasNoErrors(['form.board_code']);
});

it('saves the board chosen on the form, and puts a student on the main board by default', function () {
    offerBoards(['CBSE', 'ICSE']);

    Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->set('form', array_merge(boardsStudent(), ['board_code' => 'ICSE', 'emergency_source' => 'FATHER', 'sibling_ids' => []]))
        ->call('save')
        ->assertHasNoErrors();

    expect(Student::where('first_name', 'Aarav')->first()->board_code)->toBe('ICSE');

    // A caller that names no board (the API, an application) gets the main one.
    $plain = app(StudentService::class)->admit(boardsStudent(['first_name' => 'Kabir']), $this->admin->id);
    expect($plain->fresh()->board_code)->toBe('CBSE');
});

it('puts existing students on their school main board in the migration', function () {
    $student = app(StudentService::class)->admit(boardsStudent(), $this->admin->id);
    DB::table('students')->where('id', $student->id)->update(['board_id' => null]);
    DB::table('school_boards')->where('school_id', $this->school->id)->delete();

    // Resumable: the table and column exist, so only the data steps run.
    (require database_path('migrations/2026_10_05_140000_create_school_boards_table.php'))->up();

    expect($student->fresh()->board_id)->toBe($this->school->fresh()->board_id)
        ->and(DB::table('school_boards')->where('school_id', $this->school->id)->pluck('lookup_id')->all())
        ->toBe([$this->school->fresh()->board_id]);
});

it('keeps the board out of the drawer but puts it on the Excel export', function () {
    // Owner, 2026-11-10: the board is entered on the form, but no table,
    // report or document shows it. Owner, 2026-12-06: the Students Excel
    // export carries it.
    offerBoards(['CBSE', 'ICSE']);
    $student = app(StudentService::class)->admit(boardsStudent(['board_code' => 'ICSE']), $this->admin->id);

    Livewire::actingAs($this->admin)->test(StudentList::class)
        ->call('view', $student->id)
        ->assertSee('Board registration no')
        ->assertDontSee(icse());

    $export = app(StudentExportService::class);
    $rows = iterator_to_array($export->rows(Student::query()->orderBy('id')), false);
    $row = array_combine($export->headings(), $rows[0]);

    expect($row['Board'])->toBe(icse())
        ->and($row['Previous board'])->toBeNull();
    expect($student->fresh()->board_code)->toBe('ICSE');
});

it('gives the board on the API and refuses one not offered', function () {
    $student = app(StudentService::class)->admit(boardsStudent(), $this->admin->id);
    Sanctum::actingAs($this->admin, ['students.view', 'students.view:add']);

    $this->getJson("/api/v1/students/{$student->id}")
        ->assertOk()
        ->assertJsonPath('data.board', 'CBSE');

    $this->getJson('/api/v1/students/form')
        ->assertOk()
        ->assertJsonPath('data.lists.board', [['code' => 'CBSE', 'label' => (string) app(LookupCatalogue::class)->labelFor('board', 'CBSE')]])
        ->assertJsonPath('data.defaults.board_code', 'CBSE');

    $this->postJson('/api/v1/students', boardsStudent(['first_name' => 'Ira', 'board_code' => 'ICSE']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('board_code');
});

it('keeps the chosen board through the steps of the add form', function () {
    offerBoards(['CBSE', 'ICSE']);

    $form = Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->set('form.school_class_id', $this->class->id)
        ->set('form.board_code', 'ICSE')
        ->call('next')
        ->assertSet('step', 2)
        // Step 2 is empty: Continue fails there, and the board stays.
        ->call('next')
        ->assertHasErrors(['form.first_name'])
        ->call('previous')
        ->assertSet('step', 1)
        ->assertSet('form.board_code', 'ICSE')
        ->call('goToStep', 5)
        ->assertSet('form.board_code', 'ICSE');

    expect($form->get('form.board_code'))->toBe('ICSE');
});

it('opens the edit form on the student\'s board and saves a change', function () {
    offerBoards(['CBSE', 'ICSE']);
    $student = app(StudentService::class)->admit(boardsStudent(['board_code' => 'ICSE']), $this->admin->id);

    Livewire::actingAs($this->admin)->test(StudentForm::class, ['student' => $student])
        ->assertSet('form.board_code', 'ICSE')
        ->set('form.board_code', 'CBSE')
        ->call('save')
        ->assertHasNoErrors();

    expect($student->fresh()->board_code)->toBe('CBSE');
});

it('shows a board no longer offered on the edit form and keeps it unless changed', function () {
    offerBoards(['CBSE', 'ICSE']);
    $student = app(StudentService::class)->admit(boardsStudent(['board_code' => 'ICSE']), $this->admin->id);
    // Only possible from outside the screen (the screen refuses it): ICSE
    // is taken off while a student is still on it.
    DB::table('school_boards')->where('school_id', $this->school->id)
        ->where('lookup_id', app(LookupCatalogue::class)->id('board', 'ICSE'))->delete();
    app(SchoolContext::class)->forget();

    $form = Livewire::actingAs($this->admin)->test(StudentForm::class, ['student' => $student->fresh()])
        ->assertSet('form.board_code', 'ICSE');
    expect($form->instance()->options()['school_boards'])
        ->toBe(['CBSE' => 'CBSE', 'ICSE' => icse().' (not given any more)']);

    // Left alone, it saves as it is.
    $form->set('form.first_name', 'Aaravv')->call('save')->assertHasNoErrors();
    expect($student->fresh()->board_code)->toBe('ICSE');

    // Changed, it has to be a board on offer.
    Livewire::actingAs($this->admin)->test(StudentForm::class, ['student' => $student->fresh()])
        ->set('form.board_code', 'STATE')
        ->call('save')
        ->assertHasErrors(['form.board_code']);

    // A new student cannot be put on it.
    Livewire::actingAs($this->admin)->test(StudentForm::class)
        ->set('form.school_class_id', $this->class->id)
        ->set('form.board_code', 'ICSE')
        ->call('next')
        ->assertHasErrors(['form.board_code']);
});

it('leaves the board off the register, and its sort still works from the address', function () {
    // Owner, 2026-11-10: the board is entered, never listed.
    offerBoards(['CBSE', 'ICSE']);
    $service = app(StudentService::class);
    $service->admit(boardsStudent(['first_name' => 'Zoya', 'board_code' => 'CBSE']), $this->admin->id);
    $service->admit(boardsStudent(['first_name' => 'Arjun', 'board_code' => 'ICSE']), $this->admin->id);

    $list = Livewire::actingAs($this->admin)->test(StudentList::class)
        ->assertDontSeeHtml('data-board')
        ->assertDontSee(icse())
        ->assertDontSee('data-label="Status"', false);

    // Board order is the list's (CBSE before ICSE), then the name.
    $list->call('sortOn', 'board')->assertSet('sort', 'board')->assertSeeInOrder(['Zoya', 'Arjun']);
    $list->call('sortOn', 'board')->assertSet('dir', 'desc')->assertSeeInOrder(['Arjun', 'Zoya']);
});
