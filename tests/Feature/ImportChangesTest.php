<?php

use App\Livewire\ImportChanges;
use App\Livewire\StaffImports;
use App\Livewire\StudentImports;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SheetImportChange;
use App\Models\Staff;
use App\Models\StaffImport;
use App\Models\Student;
use App\Models\StudentImport;
use App\Models\User;
use App\Services\PermissionService;
use App\Support\Access\PageActions;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| "Changes made by imports": whose record each student or staff import added
| or changed, and what changed. A register shows only to somebody who may
| open it; an update that changed nothing stays out unless asked for.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->staffImport = StaffImport::create([
        'user_id' => $this->admin->id, 'original_name' => 'staff-october.xlsx', 'disk' => 'local',
        'path' => 'imports/staff-october.xlsx', 'status' => 'DONE', 'total_rows' => 3, 'processed_rows' => 3,
        'created_count' => 1, 'updated_count' => 2,
    ]);
    $this->oldStaffImport = StaffImport::create([
        'user_id' => $this->admin->id, 'original_name' => 'staff-april.xlsx', 'disk' => 'local',
        'path' => 'imports/staff-april.xlsx', 'status' => 'DONE', 'total_rows' => 1, 'processed_rows' => 1,
        'updated_count' => 1,
    ]);
    $this->studentImport = StudentImport::create([
        'academic_session_id' => $this->session->id, 'user_id' => $this->admin->id,
        'original_name' => 'class-5.xlsx', 'disk' => 'local', 'path' => 'imports/class-5.xlsx',
        'status' => 'DONE', 'total_rows' => 1, 'processed_rows' => 1, 'updated_count' => 1,
    ]);

    $this->neha = Staff::factory()->create(['first_name' => 'Neha', 'last_name' => 'Kulkarni', 'employee_code' => 'EMP-0001']);
    $this->ravi = Staff::factory()->create(['first_name' => 'Ravi', 'last_name' => 'Kumar', 'employee_code' => 'EMP-0002']);
    $this->aarav = Student::factory()->create(['first_name' => 'Aarav', 'last_name' => 'Shah', 'is_rte' => true]);

    $line = fn (array $attributes) => SheetImportChange::create($attributes + ['school_id' => $this->school->id]);

    // Neha's mobile changed; Ravi was added; Meera's row changed nothing.
    $line(['register' => 'staff', 'import_id' => $this->staffImport->id, 'row_number' => 1, 'record_id' => $this->neha->id,
        'who' => 'Neha Kulkarni (EMP-0001)', 'outcome' => 'updated',
        'changes' => [['column' => 'Mobile', 'old' => '9820011223', 'new' => '9820099999'], ['column' => 'Email', 'old' => null, 'new' => 'neha@school.test']]]);
    $line(['register' => 'staff', 'import_id' => $this->staffImport->id, 'row_number' => 2, 'record_id' => $this->ravi->id,
        'who' => 'Ravi Kumar (EMP-0002)', 'outcome' => 'created',
        'changes' => [['column' => 'First name', 'old' => null, 'new' => 'Ravi'], ['column' => 'Designation', 'old' => null, 'new' => 'PGT']]]);
    $line(['register' => 'staff', 'import_id' => $this->staffImport->id, 'row_number' => 3, 'record_id' => 999999,
        'who' => 'Meera Iyer (EMP-0003)', 'outcome' => 'updated', 'changes' => []]);
    // An older import changed Neha's department.
    $line(['register' => 'staff', 'import_id' => $this->oldStaffImport->id, 'row_number' => 1, 'record_id' => $this->neha->id,
        'who' => 'Neha Kulkarni (EMP-0001)', 'outcome' => 'updated',
        'changes' => [['column' => 'Department', 'old' => 'Science', 'new' => 'Maths']]]);
    $line(['register' => 'students', 'import_id' => $this->studentImport->id, 'row_number' => 4, 'record_id' => $this->aarav->id,
        'who' => 'Aarav Shah (SPH/0001)', 'outcome' => 'updated',
        'changes' => [['column' => 'Father mobile', 'old' => '', 'new' => '9876543210']]]);
});

/** A user whose role may open only the given pages. */
function importChangesUser(array $allowed): User
{
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['students.view', 'staff.view', ...PageActions::EVERYDAY], false);
    if ($allowed !== []) {
        $permissions->setMany($role, $allowed, true);
    }
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

it('opens at its address for somebody who may see students or staff', function () {
    $this->get(route('imports.changes'))->assertOk()->assertSee('Changes made by imports');
    $this->get(route('imports.changes', ['register' => 'staff', 'import' => $this->staffImport->id]))
        ->assertOk()->assertSee('Neha Kulkarni (EMP-0001)')->assertSee('9820099999');
});

it('refuses somebody who may see neither students nor staff', function () {
    $this->actingAs(importChangesUser([]))->get(route('imports.changes'))->assertForbidden();
});

it('shows only the staff register to somebody without students.view', function () {
    $user = importChangesUser(['staff.view']);

    $this->actingAs($user)->get(route('imports.changes', ['register' => 'students']))
        ->assertOk()
        ->assertSee('Neha Kulkarni (EMP-0001)')
        ->assertDontSee('Aarav Shah')
        ->assertDontSeeHtml('data-register="students"')
        ->assertDontSee('Back to Import students')
        ->assertSee('Back to Import staff');

    // Asking for students by hand still reads staff.
    Livewire::actingAs($user)->test(ImportChanges::class)
        ->set('register', 'students')
        ->assertSet('register', 'staff')
        ->assertDontSee('Aarav Shah');
});

it('hides the staff tab from somebody without staff.view', function () {
    $this->actingAs(importChangesUser(['students.view']))->get(route('imports.changes'))
        ->assertOk()
        ->assertSee('Aarav Shah (SPH/0001)')
        ->assertDontSeeHtml('data-register="staff"')
        ->assertDontSee('Neha Kulkarni');
});

it('shows each change as before and after, with a dash for a blank', function () {
    Livewire::test(ImportChanges::class)
        ->assertSee('Aarav Shah (SPH/0001)')
        ->assertSee('Father mobile')
        ->assertSee('9876543210')
        ->assertSee('Sheet row 5')
        ->assertSeeHtml('—')
        ->assertSeeHtml('data-rte')
        ->assertSeeHtml(route('students.edit', $this->aarav));
});

it('leaves out rows that changed nothing unless Everything is picked', function () {
    $page = Livewire::withQueryParams(['register' => 'staff'])->test(ImportChanges::class)
        ->assertSee('Neha Kulkarni (EMP-0001)')
        ->assertSee('Ravi Kumar (EMP-0002)')
        ->assertDontSee('Meera Iyer');

    $page->set('show', 'all')
        ->assertSee('Meera Iyer (EMP-0003)')
        ->assertSee('No change')
        ->assertSee('removed since');
});

it('filters by import, by search and by what happened', function () {
    $page = Livewire::withQueryParams(['register' => 'staff'])->test(ImportChanges::class)
        ->assertSee('Maths');

    $page->set('import', (string) $this->staffImport->id)
        ->assertDontSee('Maths')
        ->assertSee('9820099999')
        ->assertSee('staff-october.xlsx');

    $page->set('search', 'EMP-0002')
        ->assertSee('Ravi Kumar (EMP-0002)')
        ->assertDontSee('Neha Kulkarni (EMP-0001)')
        ->assertSee('Show details');

    $page->set('search', '')->set('show', 'added')
        ->assertSee('Ravi Kumar (EMP-0002)')
        ->assertDontSee('Neha Kulkarni (EMP-0001)');

    $page->set('show', 'updated')
        ->assertSee('Neha Kulkarni (EMP-0001)')
        ->assertDontSee('Ravi Kumar (EMP-0002)')
        ->assertDontSee('Meera Iyer');

    // Switching register forgets the other register's import.
    $page->call('switchTo', 'students')
        ->assertSet('import', '')
        ->assertSee('Aarav Shah (SPH/0001)');
});

it('says plainly when nothing matches', function () {
    Livewire::withQueryParams(['register' => 'staff'])->test(ImportChanges::class)
        ->set('search', 'Nobody at all')
        ->assertSee('Nothing matches')
        ->assertSee('Clear filters');
});

it('links each finished import, and the import pages, to the changes', function () {
    Livewire::test(StaffImports::class)
        ->assertSee('See changes')
        ->assertSee('See all changes')
        ->assertSeeHtml(e(route('imports.changes', ['register' => 'staff', 'import' => $this->staffImport->id])));

    Livewire::test(StudentImports::class)
        ->assertSee('See all changes')
        ->assertSeeHtml(e(route('imports.changes', ['register' => 'students', 'import' => $this->studentImport->id])));
});

it('has a walk-through whose balloons point at the page', function () {
    $page = Livewire::test(ImportChanges::class);

    $page->assertSee('Show me how')->assertSeeHtml('guide:import-changes');

    foreach ($page->viewData('guide') as $step) {
        preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m);
        $page->assertSeeHtml('data-guide="'.$m[1].'"');
    }
});
