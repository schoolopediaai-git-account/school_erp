<?php

use App\Livewire\StaffList;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\StaffExportService;
use App\Services\StaffImportService;
use App\Services\StaffService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Staff -> Export to Excel: everybody the filters leave, every detail on the
| staff form; Aadhaar, PAN and the bank account masked.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'admission_prefix' => 'SPH']);
    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $appoint = fn (array $o) => app(StaffService::class)->appoint(array_merge([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT', 'department_code' => 'MATHS', 'employment_type_code' => 'PERMANENT',
        'joined_on' => '2020-06-01', 'status_code' => 'ACTIVE', 'is_teaching' => true,
        'first_name' => 'Neha', 'last_name' => 'Kulkarni', 'dob' => '1990-03-14', 'gender' => 'F',
        'nationality' => 'IN', 'mobile' => '9820011223', 'current_state_code' => 'MH',
        'aadhaar' => '123412341234', 'pan' => 'ABCDE1234F', 'bank_account_no' => '001234567890',
        'bank_ifsc' => 'SBIN0000001', 'gross_salary' => '45000.50', 'experience_years' => '7.5',
        'highest_qualification_code' => 'POST_GRADUATE', 'subjects_taught' => 'Mathematics',
    ], $o), $this->admin->id);

    $this->neha = $appoint([]);
    // The form no longer writes the gross salary (payroll keeps it): a record
    // from before, with a figure and no salary version yet.
    Staff::query()->whereKey($this->neha->id)->toBase()->update(['gross_salary' => '45000.50']);
    $this->ravi = $appoint([
        'first_name' => 'Ravi', 'last_name' => 'Sen', 'gender' => 'M', 'department_code' => 'ADMIN',
        'designation_code' => 'CLERK', 'is_teaching' => false, 'mobile' => '9820011224', 'reports_to_id' => $this->neha->id,
    ]);
});

it('writes every detail of a member of staff, one row each, with the sensitive numbers masked', function () {
    $export = app(StaffExportService::class);
    $headings = $export->headings();
    $rows = iterator_to_array($export->rows(Staff::query()->orderBy('id')), false);
    $neha = array_combine($headings, $rows[0]);
    $ravi = array_combine($headings, $rows[1]);

    expect($rows)->toHaveCount(2)
        ->and($neha['Employee code'])->toBe('SPH-MEM-00001')
        ->and($neha['Designation'])->toBe('TGT - Trained graduate teacher')
        ->and($neha['Department'])->toBe('Mathematics')
        ->and($neha['Role in the system'])->toBe('Teacher')
        ->and($neha['Date of joining'])->toBe('01/06/2020')
        ->and($neha['Date of birth'])->toBe('14/03/1990')
        ->and($neha['Status'])->toBe('Active')
        ->and($neha['Teaching staff'])->toBe('Yes')
        ->and($neha['Current state'])->toBe('Maharashtra')
        // A figure on the record with no salary version is not a salary yet.
        ->and($neha['Gross monthly salary'])->toBeNull()
        ->and($neha['Experience (years)'])->toBe(7.5)
        ->and($neha['IFSC'])->toBe('SBIN0000001')
        // Masked, as on every screen.
        ->and($neha['Aadhaar (masked)'])->toBe('XXXX XXXX 1234')
        ->and($neha['PAN (masked)'])->toBe('XXXXX1234F')
        ->and($neha['Bank account no (masked)'])->toBe('XXXXXX7890')
        ->and(implode('|', array_map('strval', $rows[0])))->not->toContain('123412341234')
        ->and(implode('|', array_map('strval', $rows[0])))->not->toContain('001234567890')
        ->and(implode('|', array_map('strval', $rows[0])))->not->toContain('ABCDE1234F')
        // Who they report to: the name, and the code the import reads.
        ->and($ravi['Reports to'])->toBe('Neha Kulkarni (SPH-MEM-00001)')
        ->and($ravi['Teaching staff'])->toBe('No');

    // No password, document or photograph column at all.
    expect(collect($headings)->filter(fn ($h) => preg_match('/password|photo|document/i', $h))->all())->toBe([]);
});

it('has a heading the import reads for every column, the read-only ones named', function () {
    $service = app(StaffImportService::class);
    $labels = app(StaffExportService::class)->labels();

    expect(count($service->columnsOf(app(StaffExportService::class)->headings())))->toBe(count($labels))
        ->and(StaffImportService::readOnlyLabels())->toBe([
            'Aadhaar (masked)', 'PAN (masked)', 'Bank account no (masked)',
            'Subjects on the timetable', 'Login email', 'Login role',
        ]);
});

it('exports the staff the filters leave, from every page', function () {
    $export = app(StaffExportService::class);
    $component = Livewire::actingAs($this->admin)->test(StaffList::class)->set('department', 'ADMIN');

    $component->call('export')->assertFileDownloaded('staff-'.now()->format('Y-m-d').'.xlsx');

    // The same query the list shows, all pages.
    $filtered = (fn () => $this->filtered())->call($component->instance());
    $rows = iterator_to_array($export->rows($filtered), false);
    expect($rows)->toHaveCount(1)->and($rows[0][0])->toBe('SPH-MEM-00002');

    $component->set('department', '')->set('perPage', 1);
    $filtered = (fn () => $this->filtered())->call($component->instance());
    expect(iterator_to_array($export->rows($filtered), false))->toHaveCount(2);
});

it('offers the export only to a role given it', function () {
    $role = Role::where('code', 'vice_principal')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, ['staff.view'], true);
    $permissions->setMany($role, ['staff.export'], false);
    app(RoleAbilities::class)->forget();
    $viewer = User::factory()->create(['role_id' => $role->id]);

    Livewire::actingAs($viewer)
        ->test(StaffList::class)
        ->assertDontSee('Export to Excel')
        ->call('export')
        ->assertForbidden();

    Livewire::actingAs($this->admin)
        ->test(StaffList::class)
        ->assertSee('Export to Excel');
});

it('gives the office the export by default, with the directory', function () {
    expect(Abilities::defaults('clerk'))->toContain('staff.view')->toContain('staff.export')
        ->and(Abilities::defaults('teacher'))->not->toContain('staff.export');
});

it('writes the bank\'s name from the bank list, and the new name after a rename', function () {
    $this->neha->update(['bank_code' => 'SBI']);
    $export = app(StaffExportService::class);
    $bankOf = fn () => array_combine($export->headings(), iterator_to_array($export->rows(Staff::query()->orderBy('id')), false)[0])['Bank'];

    expect($bankOf())->toBe('State Bank of India');

    Lookup::query()->where('type', 'bank')->where('code', 'SBI')->where('school_id', 0)->firstOrFail()->update(['name' => 'SBI Main Branch']);
    app(LookupCatalogue::class)->forget();

    expect($bankOf())->toBe('SBI Main Branch');
});
