<?php

use App\Models\Lookup;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\School;
use App\Models\Staff;
use App\Services\Payroll\PayslipService;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Tests\Concerns\SetsUpPayroll;

/*
| The numbered payslip PDF (M16-05, payroll design §9, §16): one staff
| member's, or the whole month's one a page, printed from the sheet's
| snapshots only.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-02 10:00'));
    $this->setUpPayroll();

    $this->ids = collect(['BASIC', 'HRA', 'PF', 'PT', 'TDS'])->mapWithKeys(fn ($c) => [$c => $this->payComponent($c)->id])->all();
    $this->structureOf = fn (Staff $staff) => $this->salaryFor($staff, ['BASIC' => '20000', 'HRA' => '40']);
    $this->staff = $this->payrollStaff([
        'first_name' => 'Asha', 'last_name' => 'Verma', 'employee_code' => 'EMP/0042',
        'pf_uan' => '100200300400', 'esi_number' => '3100123456',
        'bank_code' => 'SBI', 'bank_account_no' => '30012345678901', 'bank_ifsc' => 'SBIN0001234',
    ]);
});

/**
 * A run in the given status with one line for $staff, its components written
 * as the run service would have written them.
 */
function payslipLine(StaffSalaryStructure $structure, PayrollRun $run, ?string $payslipNo, array $ids, array $overrides = []): PayrollLine
{
    $staff = Staff::query()->findOrFail($structure->staff_id);

    $line = PayrollLine::factory()->for($run, 'run')->for($structure, 'structure')->create([
        'school_id' => $run->school_id,
        'staff_name' => $staff->fullName(),
        'employee_code' => $staff->employee_code ?? 'EMP/0001',
        'days_in_month' => '31.0',
        'eligible_days' => '31.0',
        'lop_days' => '1.5',
        'payable_days' => '29.5',
        'gross_full' => '28000.00',
        'gross_earned' => '26645.16',
        'total_deductions' => '2600.00',
        'net' => '24045.16',
        'employer_pf' => '1800.00',
        'employer_esi' => '0.00',
        'payslip_no' => $payslipNo,
        ...$overrides,
    ]);

    $rows = [
        ['BASIC', 'Basic salary', 'BASIC', 'earning', '20000.00', '19032.26', 10],
        ['HRA', 'House rent allowance', 'HRA', 'earning', '8000.00', '7612.90', 20],
        ['PF', 'Provident fund', 'PF', 'deduction', '1800.00', '1800.00', 100],
        ['PT', 'Professional tax', 'PT', 'deduction', '200.00', '200.00', 110],
        ['TDS', 'Income tax (TDS)', 'TDS', 'deduction', '600.00', '600.00', 120],
    ];

    foreach ($rows as [$code, $name, $short, $kind, $full, $amount, $sort]) {
        PayrollLineComponent::create([
            'school_id' => $run->school_id,
            'line_id' => $line->id,
            'component_id' => $ids[$code],
            'name' => $name,
            'short_name' => $short,
            'kind' => $kind,
            'system_code' => $code,
            'full_amount' => $full,
            'amount' => $amount,
            'is_manual' => $code === 'TDS',
            'sort_order' => $sort,
        ]);
    }

    return $line;
}

function approvedRun(string $status = PayrollRun::STATUS_APPROVED): PayrollRun
{
    return PayrollRun::factory()->month(2026, 10)->create([
        'status' => $status,
        'total_gross' => '26645.16',
        'total_deductions' => '2600.00',
        'total_net' => '24045.16',
        'approved_at' => now(),
    ]);
}

/** Renders what the PDF is drawn from, so its text can be read. */
function payslipHtml(PayrollLine $line): string
{
    $service = app(PayslipService::class);
    $run = $line->run()->first();

    return view('pdf.payroll.payslips', [
        'slips' => [$service->slip($line->fresh(), $run)],
        'letterhead' => $service->letterhead($run),
        'title' => 'Payslip',
    ])->render();
}

function pdfPageCount(string $pdf): int
{
    return preg_match_all('#/Type\s*/Page[^s]#', $pdf);
}

it('prints an approved payslip as a numbered PDF read from the sheet', function () {
    $line = payslipLine(($this->structureOf)($this->staff), approvedRun(), 'PS/2026-27/0001', $this->ids);

    $response = $this->get(route('payroll.payslip', $line))->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and(pdfPageCount($response->getContent()))->toBe(1);

    $html = payslipHtml($line);
    expect($html)
        ->toContain('PS/2026-27/0001')
        ->toContain('Payslip for October 2026')
        ->toContain('Asha Verma')->toContain('EMP/0042')
        ->toContain('100200300400')->toContain('3100123456')
        ->toContain('Basic salary')->toContain('20,000.00')->toContain('19,032.26')
        ->toContain('Professional tax')->toContain('Income tax (TDS)')
        ->toContain('26,645.16')->toContain('2,600.00')->toContain('24,045.16')
        ->toContain('Rupees Twenty Four Thousand Forty Five and Sixteen Paise only')
        ->toContain('employer PF ₹ 1,800.00')
        ->not->toContain('employer ESI')
        ->toContain('29.5')->toContain('1.5')
        ->toContain('computer-generated payslip')
        ->not->toContain('DRAFT')
        ->not->toContain('REVERSED');
});

it('masks the bank account to its last four digits', function () {
    $line = payslipLine(($this->structureOf)($this->staff), approvedRun(), 'PS/2026-27/0001', $this->ids);

    expect(payslipHtml($line))
        ->toContain('XXXXXXXXXX8901')
        ->not->toContain('30012345678901');

    expect(PayslipService::maskAccount('1234'))->toBe('1234')
        ->and(PayslipService::maskAccount(' 98 7654 321 '))->toBe('XXXXX4321')
        ->and(PayslipService::maskAccount(null))->toBeNull()
        ->and(PayslipService::maskAccount(''))->toBeNull();
});

it('names the bank on the payslip from the bank list, so a rename shows there too', function () {
    $sbi = Lookup::query()->where('type', 'bank')->where('code', 'SBI')->where('school_id', 0)->firstOrFail();
    $line = payslipLine(($this->structureOf)($this->staff), approvedRun(), 'PS/2026-27/0001', $this->ids, ['bank_id' => $sbi->id]);

    expect(payslipHtml($line))->toContain('State Bank of India');

    $sbi->update(['name' => 'SBI Main Branch']);
    app(LookupCatalogue::class)->forget();

    expect(payslipHtml($line))->toContain('SBI Main Branch')->not->toContain('State Bank of India');

    // A line from before the snapshot reads the person's own bank, by id too.
    PayrollLine::query()->whereKey($line->id)->toBase()->update(['bank_id' => null]);
    expect(app(PayslipService::class)->slip($line->fresh())['staff']['bank_name'])->toBe('SBI Main Branch');
});

it('prints a draft without a number and marked not final', function () {
    // A number on a draft line is never printed - only approval numbers a payslip.
    $line = payslipLine(($this->structureOf)($this->staff), approvedRun(PayrollRun::STATUS_DRAFT), 'PS/2026-27/0099', $this->ids);

    $this->get(route('payroll.payslip', $line))->assertOk();

    expect(payslipHtml($line))
        ->toContain('DRAFT – not final')
        ->toContain('Draft — no number')
        ->not->toContain('PS/2026-27/0099');
});

it('prints a reversed sheet with its number, marked reversed', function () {
    $line = payslipLine(($this->structureOf)($this->staff), approvedRun(PayrollRun::STATUS_REVERSED), 'PS/2026-27/0001', $this->ids);

    $this->get(route('payroll.payslip', $line))->assertOk();

    expect(payslipHtml($line))->toContain('REVERSED')->toContain('PS/2026-27/0001');
});

it('prints the amounts that were paid even after the structure and component change', function () {
    $line = payslipLine(($this->structureOf)($this->staff), approvedRun(), 'PS/2026-27/0001', $this->ids);

    // A raise from November and a renamed component: neither touches October's payslip.
    $this->salaryFor($this->staff, ['BASIC' => '35000', 'HRA' => '50'], ['effective_from' => '2026-11-01']);
    SalaryComponent::query()->whereKey($this->payComponent('BASIC')->id)->update(['name' => 'Basic pay (revised)']);

    expect(payslipHtml($line))
        ->toContain('Basic salary')->toContain('19,032.26')->toContain('24,045.16')
        ->not->toContain('Basic pay (revised)')
        ->not->toContain('35,000');

    $this->get(route('payroll.payslip', $line))->assertOk();
});

it('prints every payslip of a month in one PDF, one a page', function () {
    $run = approvedRun();
    $second = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh', 'employee_code' => 'EMP/0043']);
    $third = $this->payrollStaff(['first_name' => 'Chitra', 'last_name' => 'Rao', 'employee_code' => 'EMP/0044', 'bank_account_no' => null]);

    payslipLine(($this->structureOf)($this->staff), $run, 'PS/2026-27/0001', $this->ids);
    payslipLine(($this->structureOf)($second), $run, 'PS/2026-27/0002', $this->ids);
    payslipLine(($this->structureOf)($third), $run, 'PS/2026-27/0003', $this->ids);

    $response = $this->get(route('payroll.payslips', $run))->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and(pdfPageCount($response->getContent()))->toBe(3);

    $service = app(PayslipService::class);
    $slips = $service->slips($run);
    expect(collect($slips)->pluck('staff.name')->all())->toBe(['Asha Verma', 'Bharat Singh', 'Chitra Rao'])
        ->and(collect($slips)->pluck('payslip_no')->all())->toBe(['PS/2026-27/0001', 'PS/2026-27/0002', 'PS/2026-27/0003']);

    $html = view('pdf.payroll.payslips', ['slips' => $slips, 'letterhead' => $service->letterhead($run), 'title' => 'x'])->render();
    expect(substr_count($html, 'Payslip for October 2026'))->toBe(3)
        ->and($html)->toContain('Asha Verma')->toContain('Bharat Singh')->toContain('Chitra Rao');
});

it('is a 404 for a sheet with nobody on it', function () {
    $this->get(route('payroll.payslips', approvedRun()))->assertNotFound();
});

it('is 403 without payroll.view, on one payslip and the month', function () {
    $run = approvedRun();
    $line = payslipLine(($this->structureOf)($this->staff), $run, 'PS/2026-27/0001', $this->ids);

    $this->actingAs($this->payrollUser('teacher'));
    $this->get(route('payroll.payslip', $line))->assertForbidden();
    $this->get(route('payroll.payslips', $run))->assertForbidden();

    $this->actingAs($this->payrollUser('accountant'));
    $this->get(route('payroll.payslip', $line))->assertOk();
});

it('never prints another school\'s payslip', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherStaff = Staff::factory()->create(['school_id' => $other->id, 'status' => 'ACTIVE']);
    $structure = StaffSalaryStructure::factory()->create(['school_id' => $other->id, 'staff_id' => $otherStaff->id]);
    $run = PayrollRun::factory()->create(['school_id' => $other->id, 'status' => PayrollRun::STATUS_APPROVED]);
    $line = PayrollLine::factory()->create([
        'school_id' => $other->id, 'run_id' => $run->id, 'structure_id' => $structure->id, 'staff_id' => $otherStaff->id,
    ]);

    $this->get(route('payroll.payslip', $line->id))->assertNotFound();
    $this->get(route('payroll.payslips', $run->id))->assertNotFound();
});

it('says rupees in the Indian way and groups in lakhs', function () {
    expect(PayslipService::group('1234567.5'))->toBe('12,34,567.50')
        ->and(PayslipService::group('999'))->toBe('999.00')
        ->and(PayslipService::group('0'))->toBe('0.00')
        ->and(PayslipService::words('150000'))->toBe('Rupees One Lakh Fifty Thousand only')
        ->and(PayslipService::words('0'))->toBe('Rupees Zero only')
        ->and(PayslipService::days('31.0'))->toBe('31')
        ->and(PayslipService::days('0.0'))->toBe('0')
        ->and(PayslipService::days('29.5'))->toBe('29.5');
});
