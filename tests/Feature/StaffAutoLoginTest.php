<?php

use App\Livewire\Staff\StaffLogins;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\StaffImport;
use App\Models\User;
use App\Services\StaffImportService;
use App\Services\StaffService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
| Adding or importing a member of staff gives them a login: the email on their
| record, their role, the shared first password, and "choose a new one" on
| the first sign-in. Somebody with no email is still added - only without a
| login - and an import counts both.
*/

/** What the staff form sends for a new teacher, with these changes. */
function staffLoginsAppointData(array $changes = []): array
{
    return $changes + [
        'role_id' => Role::query()->where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT', 'department_code' => 'MATHS', 'employment_type_code' => 'PERMANENT',
        'joined_on' => '2024-06-01', 'status_code' => 'ACTIVE', 'is_teaching' => true,
        'first_name' => 'Neha', 'last_name' => 'Kulkarni', 'dob' => '1990-03-14', 'gender' => 'F',
        'nationality' => 'IN', 'mobile' => '9820011223', 'current_state_code' => 'MH',
        'is_tet_qualified' => false, 'is_cwsn' => false,
    ];
}

/** An Excel sheet with these headings and rows, as the office would upload it. */
function staffLoginsSheet(array $headings, array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues($headings));
    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues($row));
    }
    $writer->close();

    return new UploadedFile($path, 'staff.xlsx', null, null, true);
}

beforeEach(function () {
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);
});

it('gives a newly added member of staff a login with the first password and their role', function () {
    $neha = app(StaffService::class)->appoint(staffLoginsAppointData(['email' => 'Neha.K@school.test']), $this->admin->id);

    $user = $neha->fresh()->user;

    expect($user)->not->toBeNull()
        ->and($user->email)->toBe('neha.k@school.test')
        ->and($user->name)->toBe('Neha Kulkarni')
        ->and($user->role_id)->toBe(Role::where('code', 'teacher')->value('id'))
        ->and(Hash::check('Password@123', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeTrue();
});

it('still adds somebody with no email, without a login, and shows why on Staff logins', function () {
    $users = User::count();

    $neha = app(StaffService::class)->appoint(staffLoginsAppointData(), $this->admin->id);

    expect($neha->exists)->toBeTrue()
        ->and($neha->fresh()->user_id)->toBeNull()
        ->and(User::count())->toBe($users);

    Livewire::actingAs($this->admin)->test(StaffLogins::class)
        ->assertSee('Neha Kulkarni')
        ->assertSee('Needs an email. Add one on their staff record.');
});

it('still adds somebody whose email another login already uses, without a login', function () {
    User::factory()->create(['email' => 'taken@school.test']);

    $neha = app(StaffService::class)->appoint(staffLoginsAppointData(['email' => 'taken@school.test']), $this->admin->id);

    expect($neha->exists)->toBeTrue()->and($neha->fresh()->user_id)->toBeNull();
});

it('takes the first password from one setting', function () {
    config(['erp.default_staff_password' => 'Welcome@2026']);

    $neha = app(StaffService::class)->appoint(staffLoginsAppointData(['email' => 'neha@school.test']), $this->admin->id);

    expect(Hash::check('Welcome@2026', $neha->fresh()->user->password))->toBeTrue();
});

it('gives each newly imported person a login, and counts the ones it could not', function () {
    $existing = app(StaffService::class)->appoint(staffLoginsAppointData(['employee_code' => 'SPH-MEM-00001']), $this->admin->id);

    $import = app(StaffImportService::class)->start(staffLoginsSheet(
        ['Employee code', 'First name', 'Last name', 'Email', 'Role in the system'],
        [
            // New, with an email and a role: a login.
            ['', 'Ravi', 'Sen', 'ravi.sen@school.test', 'teacher'],
            // New, no email: added, no login.
            ['', 'Anu', 'Roy', '', 'teacher'],
            // New, an email but no role: added, no login.
            ['', 'Gita', 'Pal', 'gita@school.test', ''],
            // Already here: an update never makes a login.
            ['SPH-MEM-00001', 'Neha', 'Kulkarni', 'neha.new@school.test', ''],
        ],
    ), $this->admin)->fresh();

    expect($import)->toBeInstanceOf(StaffImport::class)
        ->and($import->status)->toBe('DONE')
        ->and($import->created_count)->toBe(3)
        ->and($import->updated_count)->toBe(1)
        ->and($import->logins_made_count)->toBe(1)
        ->and($import->logins_skipped_count)->toBe(2);

    $ravi = Staff::where('first_name', 'Ravi')->firstOrFail();
    expect($ravi->user)->not->toBeNull()
        ->and($ravi->user->email)->toBe('ravi.sen@school.test')
        ->and(Hash::check('Password@123', $ravi->user->password))->toBeTrue()
        ->and($ravi->user->must_change_password)->toBeTrue()
        ->and(Staff::where('first_name', 'Anu')->firstOrFail()->user_id)->toBeNull()
        ->and(Staff::where('first_name', 'Gita')->firstOrFail()->user_id)->toBeNull()
        ->and($existing->fresh()->user_id)->toBeNull();
});
