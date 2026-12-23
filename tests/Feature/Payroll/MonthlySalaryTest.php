<?php

use App\Exceptions\DomainRefusal;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\Staff;
use App\Models\StaffImport;
use App\Models\User;
use App\Services\Payroll\SalarySetupService;
use App\Services\StaffExportService;
use App\Services\StaffImportService;
use App\Services\StaffService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Concerns\SetsUpPayroll;

/*
| The one-amount salary (owner, 2026-10-29): a monthly figure typed once - on
| the staff form or on Salary setup - is what payroll pays straight away.
| Without a template it is all Basic; with one it is split through it. The
| staff record's gross is kept equal to payroll's.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-06 10:00'));
    $this->setUpPayroll();
    $this->setup = app(SalarySetupService::class);
});

it('gives a new person a Basic-only salary from the day they joined, PF only with a UAN', function () {
    $withUan = $this->payrollStaff(['joined_on' => '2026-07-15', 'pf_uan' => '100200300400', 'gross_salary' => null]);
    $without = $this->payrollStaff(['joined_on' => '2026-07-15', 'gross_salary' => null]);

    $s = $this->setup->saveMonthlySalary($withUan, '₹ 25,000');

    expect($s)->toBeInstanceOf(StaffSalaryStructure::class)
        ->and($s->effective_from->toDateString())->toBe('2026-07-15')
        ->and($s->gross)->toBe('25000.00')
        ->and($s->template_id)->toBeNull()
        ->and($s->pf_applicable)->toBeTrue()
        ->and($s->esi_applicable)->toBeFalse()
        ->and($s->pt_applicable)->toBeFalse()
        ->and($s->attendance_deduction)->toBeTrue()
        ->and($s->lines)->toHaveCount(1)
        ->and($s->lines->first()->component_id)->toBe($this->payComponent('BASIC')->id)
        ->and($this->setup->hasBreakup($s))->toBeFalse()
        ->and($withUan->fresh()->gross_salary)->toBe('25000.00');

    $t = $this->setup->saveMonthlySalary($without, '18000');
    expect($t->pf_applicable)->toBeFalse()
        ->and($this->setup->monthlySalaryOf($without))->toBe('18000.00')
        ->and($this->setup->monthlySalaries([$withUan->id, $without->id]))->toEqualCanonicalizing([$withUan->id => '25000.00', $without->id => '18000.00'])
        ->and($this->setup->monthlySalaries([$withUan->id, $without->id]))->toHaveKeys([$withUan->id, $without->id]);
});

it('starts a long-serving person at the session start, and after an approved sheet', function () {
    $old = $this->payrollStaff(['joined_on' => '2015-06-01']);
    expect($this->setup->defaultSalaryFrom($old)->toDateString())->toBe('2026-04-01');

    PayrollRun::factory()->month(2026, 9)->create(['status' => PayrollRun::STATUS_APPROVED]);
    expect($this->setup->defaultSalaryFrom($old)->toDateString())->toBe('2026-10-01');
});

it('saves a changed salary as a new version from the suggested date, keeping PT and the cut', function () {
    $person = $this->payrollStaff(['joined_on' => '2020-06-01']);
    $first = $this->setup->saveMonthlySalary($person, '20000');
    $first->update(['pt_applicable' => true, 'attendance_deduction' => false]);

    $second = $this->setup->saveMonthlySalary($person, '22000');

    expect($second->id)->not->toBe($first->id)
        ->and($second->effective_from->toDateString())->toBe('2026-10-01')
        ->and($second->gross)->toBe('22000.00')
        ->and($second->pt_applicable)->toBeTrue()
        ->and($second->attendance_deduction)->toBeFalse()
        ->and($first->fresh()->gross)->toBe('20000.00')
        ->and($this->setup->monthlySalaryOf($person, '2026-09-30'))->toBe('20000.00')
        ->and($this->setup->monthlySalaryOf($person))->toBe('22000.00')
        ->and($person->fresh()->gross_salary)->toBe('22000.00');
});

it('writes nothing when the amount is what is already paid', function () {
    $person = $this->payrollStaff();
    $this->setup->saveMonthlySalary($person, '20000');

    expect($this->setup->saveMonthlySalary($person, '20,000.00'))->toBeNull()
        ->and(StaffSalaryStructure::query()->where('staff_id', $person->id)->count())->toBe(1);
});

it('corrects a first salary saved this month in place, not before it', function () {
    $person = $this->payrollStaff(['joined_on' => '2026-10-20']);
    $first = $this->setup->saveMonthlySalary($person, '15000');

    $again = $this->setup->saveMonthlySalary($person, '16000');

    expect($again->id)->toBe($first->id)
        ->and($again->effective_from->toDateString())->toBe('2026-10-20')
        ->and(StaffSalaryStructure::query()->where('staff_id', $person->id)->count())->toBe(1);
});

it('splits the amount through a template when one is chosen', function () {
    $basic = $this->payComponent('BASIC')->id;
    $t = $this->setup->saveTemplate(['name' => 'TGT', 'lines' => [
        $basic => '0', $this->payComponent('DA')->id => '20', $this->payComponent('HRA')->id => '10',
    ]]);
    $person = $this->payrollStaff(['esi_number' => '1234567890']);

    $s = $this->setup->saveMonthlySalary($person, '26000', null, $t->id);

    expect($s->template_id)->toBe($t->id)
        ->and($s->gross)->toBe('26000.00')
        ->and($s->esi_applicable)->toBeTrue()
        ->and($s->lines->firstWhere('component_id', $basic)->value)->toBe('20000.000')
        ->and($s->lines)->toHaveCount(3)
        ->and($this->setup->hasBreakup($s))->toBeTrue()
        ->and($person->fresh()->gross_salary)->toBe('26000.00');
});

it('refuses an amount that is not above zero', function (string $typed) {
    $person = $this->payrollStaff();

    expect(fn () => $this->setup->saveMonthlySalary($person, $typed))->toThrow(DomainRefusal::class, 'monthly salary');
})->with(['', '0', '-500', 'twenty thousand']);

it('refuses a salary from a date an approved sheet has paid on', function () {
    $person = $this->payrollStaff();
    $s = $this->setup->saveMonthlySalary($person, '20000', '2026-09-01');
    $run = PayrollRun::factory()->month(2026, 9)->create(['status' => PayrollRun::STATUS_APPROVED]);
    PayrollLine::factory()->create(['run_id' => $run->id, 'staff_id' => $person->id, 'structure_id' => $s->id]);

    expect(fn () => $this->setup->saveMonthlySalary($person, '21000', '2026-09-01'))->toThrow(DomainRefusal::class, 'already been paid');
});

it('keeps the staff record in step when the full salary is saved on Salary setup', function () {
    $person = $this->payrollStaff(['gross_salary' => '10000']);

    $this->setup->saveStructure($person, ['lines' => [$this->payComponent('BASIC')->id => '30000']], '2026-10-01');

    expect($person->fresh()->gross_salary)->toBe('30000.00');
});

it('never writes the gross salary from the staff form data', function () {
    $person = app(StaffService::class)->appoint([
        'first_name' => 'Asha', 'last_name' => 'Rao', 'mobile' => '9820000001', 'joined_on' => '2026-06-01',
        'status' => 'ACTIVE', 'gross_salary' => '40000',
    ], $this->admin->id);

    expect($person->gross_salary)->toBeNull();

    $this->setup->saveMonthlySalary($person, '40000');
    app(StaffService::class)->update($person->fresh(), ['first_name' => 'Asha K.', 'gross_salary' => '1'], $this->admin->id);
    app(StaffService::class)->update($person->fresh(), ['last_name' => 'Rao'], $this->admin->id);

    expect($person->fresh()->gross_salary)->toBe('40000.00');
});

it('puts the salary in the staff export only for Payroll, from payroll', function () {
    $person = $this->payrollStaff(['gross_salary' => '5000']);
    $this->setup->saveMonthlySalary($person, '27500');
    Staff::query()->whereKey($person->id)->toBase()->update(['gross_salary' => '5000']);

    $export = app(StaffExportService::class);
    $row = array_combine($export->headings(), iterator_to_array($export->rows(Staff::query()->whereKey($person->id)), false)[0]);
    expect($row['Gross monthly salary'])->toBe(27500.0);

    $this->actingAs(User::factory()->create(['role_id' => Role::query()->where('code', 'clerk')->value('id')]));
    expect(auth()->user()->can('payroll.view'))->toBeFalse();

    $export = app(StaffExportService::class);
    $headings = $export->headings();
    $row = iterator_to_array($export->rows(Staff::query()->whereKey($person->id)), false)[0];

    expect($headings)->not->toContain('Gross monthly salary')
        ->and($row)->toHaveCount(count($headings))
        ->and(array_map('strval', $row))->not->toContain('27500');
});

it('saves an imported salary for Payroll, and only on the record for anybody else', function () {
    Storage::fake('local');
    $upload = function (User $by, array $rows): StaffImport {
        $path = tempnam(sys_get_temp_dir(), 'sheet').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Employee code', 'First name', 'Date of joining', 'Gross monthly salary']));
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return app(StaffImportService::class)
            ->start(new UploadedFile($path, 'staff.xlsx', null, null, true), $by)->fresh();
    };

    // Payroll: the new person's salary from the day they joined.
    $import = $upload($this->admin, [['P-1', 'Kiran', '01/08/2026', '21,000']]);
    $kiran = Staff::query()->where('employee_code', 'P-1')->firstOrFail();
    expect($import->created_count)->toBe(1)
        ->and($this->setup->structureOn($kiran, '2026-10-06')?->effective_from->toDateString())->toBe('2026-08-01')
        ->and($kiran->gross_salary)->toBe('21000.00');

    // Somebody without payroll.structure: on the record only, never over a salary.
    $clerk = User::factory()->create(['role_id' => Role::query()->where('code', 'clerk')->value('id')]);
    $upload($clerk, [['P-2', 'Mohan', '01/08/2026', '15000'], ['P-1', '', '', '99000']]);
    $mohan = Staff::query()->where('employee_code', 'P-2')->firstOrFail();
    expect($mohan->gross_salary)->toBe('15000.00')
        ->and($mohan->salaryStructures()->exists())->toBeFalse()
        ->and($kiran->fresh()->gross_salary)->toBe('21000.00')
        ->and($this->setup->monthlySalaryOf($kiran))->toBe('21000.00');

    // A hand-made break-up is never flattened from a sheet.
    $this->setup->saveStructure($kiran, ['lines' => [$this->payComponent('BASIC')->id => '15000', $this->payComponent('Conveyance allowance')->id => '1000']], '2026-10-01');
    $import = $upload($this->admin, [['P-1', '', '', '30000']]);
    expect($import->rejected_count)->toBe(1)
        ->and($this->setup->monthlySalaryOf($kiran))->toBe('16000.00');
});
