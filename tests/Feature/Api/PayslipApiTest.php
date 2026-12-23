<?php

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollLineComponent;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\License\LicenseModules;
use Illuminate\Support\Carbon;
use Insidedigit\ErpLicence\License;
use Insidedigit\ErpLicence\LicenseState;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SetsUpPayroll;

/*
| /api/v1/payslips (M16-15, payroll design §9, §11): a staff member's own
| payslips in the app - approved and paid sheets only, the figures the
| printed payslip carries, and nobody else's, whoever asks.
|
| Monday 2 November 2026.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-02 10:00'));
    $this->setUpPayroll();

    $this->ids = collect(['BASIC', 'HRA', 'PF', 'TDS'])->mapWithKeys(fn ($c) => [$c => $this->payComponent($c)->id])->all();

    $this->teacher = $this->payrollUser('teacher');
    $this->asha = $this->payrollStaff([
        'first_name' => 'Asha', 'last_name' => 'Verma', 'employee_code' => 'EMP/0042', 'user_id' => $this->teacher->id,
        'bank_code' => 'SBI', 'bank_account_no' => '30012345678901', 'bank_ifsc' => 'SBIN0001234',
    ]);

    $this->colleagueUser = $this->payrollUser('teacher');
    $this->bharat = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh', 'user_id' => $this->colleagueUser->id]);

    // August reversed (and made again, paid), September paid, October approved, November a draft.
    $this->augWrong = payslipApiRun(2026, 8, PayrollRun::STATUS_REVERSED);
    $this->aug = payslipApiRun(2026, 8, PayrollRun::STATUS_PAID);
    $this->sep = payslipApiRun(2026, 9, PayrollRun::STATUS_PAID);
    $this->oct = payslipApiRun(2026, 10, PayrollRun::STATUS_APPROVED);
    $this->nov = payslipApiRun(2026, 11, PayrollRun::STATUS_DRAFT);

    $structure = $this->salaryFor($this->asha, ['BASIC' => '20000', 'HRA' => '40']);
    $this->ashaAugWrong = payslipApiLine($structure, $this->augWrong, 'PS/2026-27/0001', $this->ids, ['net' => '99999.00']);
    $this->ashaAug = payslipApiLine($structure, $this->aug, 'PS/2026-27/0003', $this->ids);
    $this->ashaSep = payslipApiLine($structure, $this->sep, 'PS/2026-27/0005', $this->ids);
    $this->ashaOct = payslipApiLine($structure, $this->oct, 'PS/2026-27/0007', $this->ids);
    $this->ashaNov = payslipApiLine($structure, $this->nov, null, $this->ids);

    $this->bharatOct = payslipApiLine($this->salaryFor($this->bharat, ['BASIC' => '15000']), $this->oct, 'PS/2026-27/0008', $this->ids);

    $this->asTeacher = fn (?User $user = null) => Sanctum::actingAs($user ?? $this->teacher, Abilities::for($user ?? $this->teacher));
});

function payslipApiRun(int $year, int $month, string $status): PayrollRun
{
    return PayrollRun::factory()->month($year, $month)->create([
        'status' => $status,
        'total_gross' => '26645.16',
        'total_deductions' => '2600.00',
        'total_net' => '24045.16',
        'approved_at' => $status === PayrollRun::STATUS_DRAFT ? null : now(),
        'paid_on' => $status === PayrollRun::STATUS_PAID ? Carbon::create($year, $month)->endOfMonth()->toDateString() : null,
    ]);
}

/** A line on $run for the structure's staff member, with its components as the run service writes them. */
function payslipApiLine(StaffSalaryStructure $structure, PayrollRun $run, ?string $payslipNo, array $ids, array $overrides = []): PayrollLine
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
        'total_deductions' => '2400.00',
        'net' => '24245.16',
        'employer_pf' => '1800.00',
        'employer_esi' => '0.00',
        'payslip_no' => $payslipNo,
        ...$overrides,
    ]);

    $rows = [
        ['BASIC', 'Basic salary', 'earning', '20000.00', '19032.26', 10],
        ['HRA', 'House rent allowance', 'earning', '8000.00', '7612.90', 20],
        ['PF', 'Provident fund', 'deduction', '1800.00', '1800.00', 100],
        ['TDS', 'Income tax (TDS)', 'deduction', '600.00', '600.00', 120],
    ];

    foreach ($rows as [$code, $name, $kind, $full, $amount, $sort]) {
        PayrollLineComponent::create([
            'school_id' => $run->school_id, 'line_id' => $line->id, 'component_id' => $ids[$code],
            'name' => $name, 'short_name' => $code, 'kind' => $kind, 'system_code' => $code,
            'full_amount' => $full, 'amount' => $amount, 'is_manual' => $code === 'TDS', 'sort_order' => $sort,
        ]);
    }

    return $line;
}

// ------------------------------------------------------------------- list

it('lists only their own payslips from approved and paid sheets, newest first', function () {
    ($this->asTeacher)();

    $this->getJson('/api/v1/payslips')
        ->assertOk()
        // No November draft, no reversed August, nothing of Bharat's.
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.id', $this->ashaOct->id)
        ->assertJsonPath('data.0.payslip_no', 'PS/2026-27/0007')
        ->assertJsonPath('data.0.label', 'October 2026')
        ->assertJsonPath('data.0.year', 2026)
        ->assertJsonPath('data.0.month', 10)
        ->assertJsonPath('data.0.period.start', '2026-10-01')
        ->assertJsonPath('data.0.status', 'approved')
        ->assertJsonPath('data.0.paid_on', null)
        ->assertJsonPath('data.0.net', '24245.16')
        ->assertJsonPath('data.0.gross_earned', '26645.16')
        ->assertJsonPath('data.0.total_deductions', '2400.00')
        ->assertJsonPath('data.1.id', $this->ashaSep->id)
        ->assertJsonPath('data.1.status', 'paid')
        ->assertJsonPath('data.1.paid_on', '2026-09-30')
        ->assertJsonPath('data.2.id', $this->ashaAug->id)
        ->assertJsonPath('meta.total', 3);

    $body = $this->getJson('/api/v1/payslips')->getContent();
    expect($body)->not->toContain('99999.00')
        ->and($body)->not->toContain('PS/2026-27/0008')
        ->and($body)->not->toContain('PS\/2026-27\/0008');

    expect($this->getJson('/api/v1/payslips')->json('data.0.pdf_url'))->toEndWith('/api/v1/payslips/'.$this->ashaOct->id.'/pdf');
});

it('pages the list', function () {
    ($this->asTeacher)();

    $this->getJson('/api/v1/payslips?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 2);
    $this->getJson('/api/v1/payslips?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->ashaAug->id);
});

it('gives an empty list to staff who have never been paid', function () {
    $newUser = $this->payrollUser('teacher');
    $this->payrollStaff(['user_id' => $newUser->id]);
    ($this->asTeacher)($newUser);

    $this->getJson('/api/v1/payslips')->assertOk()->assertJsonCount(0, 'data');
});

// ----------------------------------------------------------------- detail

it('shows one payslip with the figures the printed payslip carries, account masked', function () {
    ($this->asTeacher)();

    $response = $this->getJson("/api/v1/payslips/{$this->ashaOct->id}")
        ->assertOk()
        ->assertJsonPath('data.payslip_no', 'PS/2026-27/0007')
        ->assertJsonPath('data.label', 'October 2026')
        ->assertJsonPath('data.staff.name', 'Asha Verma')
        ->assertJsonPath('data.staff.employee_code', 'EMP/0042')
        ->assertJsonPath('data.staff.bank_name', 'State Bank of India')
        ->assertJsonPath('data.staff.bank_account', 'XXXXXXXXXX8901')
        ->assertJsonPath('data.staff.bank_ifsc', 'SBIN0001234')
        ->assertJsonPath('data.days.in_month', '31')
        ->assertJsonPath('data.days.lop', '1.5')
        ->assertJsonPath('data.days.payable', '29.5')
        ->assertJsonPath('data.earnings.0.name', 'Basic salary')
        ->assertJsonPath('data.earnings.0.full', '20000.00')
        ->assertJsonPath('data.earnings.0.amount', '19032.26')
        ->assertJsonPath('data.earnings.1.name', 'House rent allowance')
        ->assertJsonPath('data.deductions.0.name', 'Provident fund')
        ->assertJsonPath('data.deductions.0.amount', '1800.00')
        ->assertJsonPath('data.deductions.1.name', 'Income tax (TDS)')
        ->assertJsonPath('data.gross_full', '28000.00')
        ->assertJsonPath('data.gross_earned', '26645.16')
        ->assertJsonPath('data.total_deductions', '2400.00')
        ->assertJsonPath('data.net', '24245.16')
        ->assertJsonPath('data.net_in_words', 'Rupees Twenty Four Thousand Two Hundred Forty Five and Sixteen Paise only')
        ->assertJsonPath('data.employer_pf', '1800.00')
        ->assertJsonPath('data.employer_esi', '0.00');

    // The full account number never leaves the server.
    expect($response->getContent())->not->toContain('30012345678901');
});

it('serves their own payslip as a PDF', function () {
    ($this->asTeacher)();

    $response = $this->get("/api/v1/payslips/{$this->ashaSep->id}/pdf")->assertOk();

    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain('payslip-2026-09-PS-2026-27-0005.pdf')
        ->and($response->headers->get('cache-control'))->toContain('no-store')
        ->and(substr($response->getContent(), 0, 4))->toBe('%PDF');
});

// ----------------------------------------------------------------- refusal

it('treats a colleague’s payslip, a draft and a reversed one as not there', function () {
    ($this->asTeacher)();

    foreach ([$this->bharatOct, $this->ashaNov, $this->ashaAugWrong] as $line) {
        $this->getJson("/api/v1/payslips/{$line->id}")->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->getJson("/api/v1/payslips/{$line->id}/pdf")->assertNotFound();
    }

    $this->getJson('/api/v1/payslips/999999')->assertNotFound();
});

it('shows an admin only their own payslips here, never everybody’s', function () {
    // The super admin holds payroll.view, and still sees nothing of Asha's here.
    $adminStaff = $this->payrollStaff(['user_id' => $this->admin->id]);
    Sanctum::actingAs($this->admin, Abilities::for($this->admin));

    $this->getJson('/api/v1/payslips')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/payslips/{$this->ashaOct->id}")->assertNotFound();
    $this->getJson("/api/v1/payslips/{$this->ashaOct->id}/pdf")->assertNotFound();

    expect($adminStaff->id)->not->toBe($this->asha->id);
});

it('refuses an account with no staff record, a parent’s included', function () {
    foreach (['parent', 'accountant'] as $role) {
        $user = $this->payrollUser($role);
        Sanctum::actingAs($user, Abilities::for($user));

        $this->getJson('/api/v1/payslips')
            ->assertForbidden()
            ->assertJsonPath('code', 'forbidden')
            ->assertJsonPath('message', 'This account is not linked to a staff record.');
        $this->getJson("/api/v1/payslips/{$this->ashaOct->id}")->assertForbidden();
        $this->getJson("/api/v1/payslips/{$this->ashaOct->id}/pdf")->assertForbidden();
    }
});

it('turns down anybody without a token', function () {
    $this->getJson('/api/v1/payslips')->assertUnauthorized();
    $this->getJson("/api/v1/payslips/{$this->ashaOct->id}")->assertUnauthorized();
});

it('shows nothing of another school', function () {
    // A line of another school carrying Asha's staff id must not reach her.
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherStaff = Staff::factory()->create(['school_id' => $other->id, 'status' => 'ACTIVE']);
    $structure = StaffSalaryStructure::factory()->create(['school_id' => $other->id, 'staff_id' => $otherStaff->id]);
    $run = PayrollRun::factory()->month(2026, 7)->create(['school_id' => $other->id, 'status' => PayrollRun::STATUS_PAID]);
    $theirs = PayrollLine::factory()->create([
        'school_id' => $other->id, 'run_id' => $run->id, 'structure_id' => $structure->id, 'staff_id' => $this->asha->id,
    ]);

    ($this->asTeacher)();

    $this->getJson('/api/v1/payslips')->assertOk()->assertJsonCount(3, 'data');
    $this->getJson("/api/v1/payslips/{$theirs->id}")->assertNotFound();
});

it('has no payslips while the licence leaves out the staff module', function () {
    License::fake(new LicenseState(reason: null, modules: array_values(array_diff(LicenseModules::CODES, ['staff']))));
    app(RoleAbilities::class)->forget();
    ($this->asTeacher)();

    $this->getJson('/api/v1/payslips')->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('keeps payroll out of the profile', function () {
    ($this->asTeacher)();

    expect($this->getJson('/api/v1/auth/profile')->assertOk()->getContent())
        ->not->toContain('payslip')
        ->not->toContain('30012345678901');
});
