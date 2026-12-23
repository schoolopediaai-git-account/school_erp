<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Dashboard;
use App\Livewire\Payroll\PayrollReports;
use App\Models\AcademicSession;
use App\Models\Lookup;
use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollReportService;
use App\Services\Payroll\PayrollRunService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Payroll reports, the NEFT file and the dashboard tile (payroll design §10,
| M16-14).
|
| Basic 30,000 in a 30-day September and a 31-day October, no cuts:
|   Asha   teaching, PF (1,800), bank complete              net 28,200 a month
|   Bharat non-teaching, no PF, bank complete               net 30,000 / 30,000
|   Chitra teaching, no PF, no IFSC on her record           net 30,000 / 30,000
| September is paid, October approved, August a draft.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 10:00'));
    $this->setUpPayroll();

    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->chart->install();

    $this->runs = app(PayrollRunService::class);
    $this->reports = app(PayrollReportService::class);

    $bank = ['bank_code' => 'SBI', 'bank_ifsc' => 'SBIN0001234'];
    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'employee_code' => 'E01', 'is_teaching' => true, 'bank_account_no' => '001234567890', ...$bank]);
    $this->bharat = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh', 'employee_code' => 'E02', 'is_teaching' => false, 'bank_account_no' => '99887766', ...$bank]);
    $this->chitra = $this->payrollStaff(['first_name' => 'Chitra', 'last_name' => 'Das', 'employee_code' => 'E03', 'is_teaching' => true, 'bank_account_no' => '55554444', 'bank_code' => 'HDFC', 'bank_ifsc' => null]);

    $this->salaryFor($this->asha, ['BASIC' => '30000'], ['pf_applicable' => true]);
    $this->salaryFor($this->bharat, ['BASIC' => '30000']);
    $this->salaryFor($this->chitra, ['BASIC' => '30000']);

    $this->september = $this->runs->pay($this->runs->approve($this->runs->generate(2026, 9)), $this->chart->ledgerId('bank'), '2026-10-01');
    $this->october = $this->runs->approve($this->runs->generate(2026, 10));
    $this->august = $this->runs->generate(2026, 8);
});

/** The rows of a downloaded workbook or CSV, heading first. */
function downloadedRows($response, string $ext): array
{
    $file = tempnam(sys_get_temp_dir(), 'pay').'.'.$ext;
    file_put_contents($file, $response->streamedContent());

    try {
        return iterator_to_array(Sheet::rows($file), false);
    } finally {
        @unlink($file);
    }
}

/** A teacher who has been given Payroll (payroll.view) and nothing more of it. */
function viewOnlyPayrollUser(): User
{
    $user = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);
    UserAbility::create(['user_id' => $user->id, 'ability' => 'payroll.view', 'granted' => true]);
    // Payroll reports is a tick of its own since 2026-12-12 (SplitPages).
    UserAbility::create(['user_id' => $user->id, 'ability' => 'payroll.reports', 'granted' => true]);
    app(RoleAbilities::class)->forget();

    return $user;
}

// ------------------------------------------------------------------ service --

it('lists only approved and paid months, newest first', function () {
    expect($this->reports->months())->toBe(['2026-10' => 'October 2026', '2026-09' => 'September 2026'])
        ->and($this->reports->financialYears())->toBe([2026 => '2026-27'])
        ->and($this->reports->reportedRun(2026, 8))->toBeNull()
        ->and($this->reports->reportedRun(2026, 10)?->id)->toBe($this->october->id);

    // A reversed month is gone from the reports.
    $this->runs->reverse($this->october, 'Wrong month');
    expect($this->reports->months())->toBe(['2026-09' => 'September 2026'])
        ->and($this->reports->reportedRun(2026, 10))->toBeNull();
});

it('refuses to report a draft sheet', function () {
    expect(fn () => $this->reports->register($this->august))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->reports->bankList($this->august))->toThrow(DomainRefusal::class);
});

it('builds the salary register from the sheet, a column per component, totals adding up', function () {
    $r = $this->reports->register($this->october);

    expect(array_column($r['earnings'], 'label'))->toBe(['Basic'])
        ->and(array_column($r['deductions'], 'label'))->toBe(['PF'])
        ->and(array_column($r['rows'], 'name'))->toBe(['Asha Rao', 'Bharat Singh', 'Chitra Das']);

    $asha = $r['rows'][0];
    $basic = $this->payComponent('BASIC')->id;
    $pf = $this->payComponent('PF')->id;

    expect($asha['amounts'])->toBe([$basic => '30000.00', $pf => '1800.00'])
        ->and($asha['gross'])->toBe('30000.00')
        ->and($asha['deductions'])->toBe('1800.00')
        ->and($asha['net'])->toBe('28200.00')
        ->and($asha['payable_days'])->toBe('31')
        ->and($asha['employer_pf'])->toBe('1800.00')
        ->and($r['rows'][1]['amounts'])->toBe([$basic => '30000.00']);

    expect($r['totals'])->toMatchArray([
        'gross' => '90000.00', 'deductions' => '1800.00', 'net' => '88200.00', 'staff' => 3,
        'amounts' => [$basic => '90000.00', $pf => '1800.00'],
    ])
        ->and($r['totals']['net'])->toBe((string) $this->october->fresh()->total_net)
        ->and($r['totals']['gross'])->toBe((string) $this->october->fresh()->total_gross);
});

it('reads the snapshots, never today\'s records', function () {
    // A name and a salary changed after the sheet was approved change nothing on it.
    $this->asha->update(['first_name' => 'Ashalata']);
    $this->salaryFor($this->asha, ['BASIC' => '50000'], ['effective_from' => '2026-10-01', 'pf_applicable' => true]);

    $r = $this->reports->register($this->october);
    expect($r['rows'][0]['name'])->toBe('Asha Rao')->and($r['rows'][0]['net'])->toBe('28200.00');
});

it('adds up each person\'s financial year month by month', function () {
    $a = $this->reports->annual(2026);

    expect($a['label'])->toBe('2026-27')
        ->and(array_column($a['staff'], 'name'))->toBe(['Asha Rao', 'Bharat Singh', 'Chitra Das'])
        ->and($a['totals'])->toMatchArray(['gross' => '180000.00', 'total_deductions' => '3600.00', 'net' => '176400.00', 'staff' => 3]);

    $asha = $a['staff'][0];
    expect(array_column($asha['months'], 'label'))->toBe(['Sep 2026', 'Oct 2026'])
        ->and(array_column($asha['months'], 'net'))->toBe(['28200.00', '28200.00'])
        ->and(array_column($asha['months'], 'days'))->toBe(['30', '31'])
        ->and($asha['totals'])->toMatchArray(['gross' => '60000.00', 'total_deductions' => '3600.00', 'net' => '56400.00', 'months' => 2])
        ->and($asha['totals']['deductions'])->toBe([$this->payComponent('PF')->id => '3600.00']);

    // One person; another year; the draft August is never counted.
    $one = $this->reports->annual(2026, $this->bharat->id);
    expect($one['staff'])->toHaveCount(1)->and($one['totals']['net'])->toBe('60000.00')
        ->and($this->reports->annual(2025)['staff'])->toBe([]);
});

it('puts a March in the year that began the April before', function () {
    expect(PayrollReportService::financialYearOf(2027, 3))->toBe(2026)
        ->and(PayrollReportService::financialYearOf(2026, 4))->toBe(2026)
        ->and(PayrollReportService::financialYearOf(2026, 1))->toBe(2025)
        ->and(PayrollReportService::financialYearLabel(2026))->toBe('2026-27')
        ->and(PayrollReportService::financialYearLabel(2099))->toBe('2099-00');
});

it('lists the bank transfers and names whoever the bank would reject', function () {
    $b = $this->reports->bankList($this->october);

    expect(array_column($b['rows'], 'name'))->toBe(['Asha Rao', 'Bharat Singh', 'Chitra Das'])
        ->and($b['rows'][0])->toMatchArray(['account_no' => '001234567890', 'ifsc' => 'SBIN0001234', 'net' => '28200.00', 'bank_name' => 'State Bank of India'])
        ->and($b['total'])->toBe('88200.00')
        ->and($b['missing'])->toHaveCount(1)
        ->and($b['missing'][0])->toMatchArray(['name' => 'Chitra Das', 'code' => 'E03', 'reason' => 'No IFSC'])
        ->and(PayrollReportService::narration($this->october))->toBe('Salary Oct 2026');
});

it('keeps the bank by its id on the line and shows the name from the list, so a rename shows everywhere', function () {
    $sbi = Lookup::query()->where('type', 'bank')->where('code', 'SBI')->where('school_id', 0)->firstOrFail();
    $line = PayrollLine::query()->where('run_id', $this->october->id)->where('staff_id', $this->asha->id)->firstOrFail();

    expect((int) $line->getAttribute('bank_id'))->toBe($sbi->id);

    // The person moves bank after the sheet: the month keeps the bank it was paid into.
    $this->asha->update(['bank_code' => 'HDFC']);
    expect($this->reports->bankList($this->october)['rows'][0]['bank_name'])->toBe('State Bank of India');

    // Renamed once on Settings -> Lists: the report, its Excel and the screen all follow.
    $sbi->update(['name' => 'SBI Main Branch']);
    app(LookupCatalogue::class)->forget();

    expect($this->reports->bankList($this->october)['rows'][0]['bank_name'])->toBe('SBI Main Branch');

    $rows = downloadedRows($this->get(route('payroll.export', ['report' => 'bank', 'month' => '2026-10']))->assertOk(), 'xlsx');
    expect($rows[1][2])->toBe('SBI Main Branch')->and($rows[3][2])->toBe('HDFC Bank');

    Livewire::withQueryParams(['tab' => 'bank', 'month' => '2026-10'])->test(PayrollReports::class)
        ->assertSee('SBI Main Branch')
        ->assertDontSee('State Bank of India');
});

it('flags an IFSC that is not one, and takes spaces out of an account number', function () {
    // A line built before the bank snapshot existed reads the staff record.
    PayrollLine::query()->where('run_id', $this->october->id)->where('staff_id', $this->bharat->id)->toBase()
        ->update(['bank_account_no' => null, 'bank_ifsc' => null]);
    $this->bharat->update(['bank_account_no' => '9988 7766', 'bank_ifsc' => 'sbin000123']);

    $b = $this->reports->bankList($this->october);
    $bharat = collect($b['rows'])->firstWhere('name', 'Bharat Singh');

    expect($bharat['account_no'])->toBe('99887766')
        ->and($bharat['ifsc'])->toBe('SBIN000123')
        ->and(collect($b['missing'])->firstWhere('name', 'Bharat Singh')['reason'])->toBe('IFSC is not valid');
});

it('leaves a salary on hold out of the bank list, or only the part paid now', function () {
    if (! Schema::hasColumn('payroll_lines', 'held')) {
        $this->markTestSkipped('payroll_lines.held does not exist yet (Phase 2 hold).');
    }

    // Held on the draft, before it is approved: the row may change only then.
    $run = $this->runs->generate(2026, 7);
    $q = fn (Staff $s) => PayrollLine::query()->where('run_id', $run->id)->where('staff_id', $s->id)->toBase();
    $q($this->bharat)->update(['held' => true, 'pay_now' => null]);
    if (Schema::hasColumn('payroll_lines', 'pay_now')) {
        $q($this->asha)->update(['held' => true, 'pay_now' => '10000.00']);
    }
    $run = $this->runs->approve($run);

    $b = app(PayrollReportService::class)->bankList($run);
    $names = array_column($b['rows'], 'name');

    expect($names)->not->toContain('Bharat Singh')
        ->and($b['held'])->toBeGreaterThanOrEqual(1);

    if (Schema::hasColumn('payroll_lines', 'pay_now')) {
        $asha = collect($b['rows'])->firstWhere('name', 'Asha Rao');
        expect($asha['net'])->toBe('10000.00')->and($asha['part'])->toBeTrue()
            ->and($b['total'])->toBe('40000.00');
    }
});

it('shows the latest month on the dashboard tile, a draft included', function () {
    $latest = $this->reports->latestMonth();

    expect($latest)->toMatchArray(['label' => 'October 2026', 'status' => PayrollRun::STATUS_APPROVED, 'net' => '88200.00', 'staff' => 3, 'run_id' => $this->october->id]);

    $this->runs->generate(2026, 11);
    expect($this->reports->latestMonth())->toMatchArray(['label' => 'November 2026', 'status' => PayrollRun::STATUS_DRAFT]);
});

// ------------------------------------------------------------------ exports --

it('downloads the salary register as Excel', function () {
    $response = $this->get(route('payroll.export', ['report' => 'register', 'month' => '2026-10']))->assertOk();

    expect($response->headers->get('content-type'))->toBe(Sheet::MIME)
        ->and($response->headers->get('content-disposition'))->toContain('salary-register-october-2026.xlsx');

    $rows = downloadedRows($response, 'xlsx');
    expect($rows[0])->toBe(['Name', 'Employee code', 'Designation', 'Department', 'Days in month', 'Payable days', 'LOP days', 'Basic', 'Gross', 'PF', 'Deductions', 'Net pay', 'Employer PF', 'Employer ESI'])
        ->and($rows[1][0])->toBe('Asha Rao')
        ->and((float) $rows[1][11])->toBe(28200.0)
        ->and($rows[4][0])->toBe('Total (3 staff)')
        ->and((float) $rows[4][11])->toBe(88200.0);
});

it('downloads the staff-wise annual and the bank list as Excel', function () {
    $rows = downloadedRows($this->get(route('payroll.export', ['report' => 'annual', 'fy' => 2026, 'staff' => $this->asha->id]))->assertOk(), 'xlsx');
    expect($rows[0])->toBe(['Name', 'Employee code', 'PF UAN', 'Month', 'Payable days', 'Gross earned', 'PF', 'Total deductions', 'Net pay'])
        ->and(array_column(array_slice($rows, 1, 3), 3))->toBe(['Sep 2026', 'Oct 2026', '2 months'])
        ->and((float) $rows[3][8])->toBe(56400.0);

    // The admin pays salaries: account numbers in full, as text.
    $rows = downloadedRows($this->get(route('payroll.export', ['report' => 'bank', 'month' => '2026-10']))->assertOk(), 'xlsx');
    expect($rows[1][3])->toBe('001234567890')->and($rows[3][6])->toBe('No IFSC');

    // Payroll without paying: masked.
    $this->actingAs(viewOnlyPayrollUser());
    $rows = downloadedRows($this->get(route('payroll.export', ['report' => 'bank', 'month' => '2026-10']))->assertOk(), 'xlsx');
    expect($rows[1][3])->toBe('XXXXXXXX7890');
});

it('refuses a month with no approved sheet, a bad filter, an unknown report', function () {
    $this->get(route('payroll.export', ['report' => 'register', 'month' => '2026-08']))->assertNotFound();
    $this->get(route('payroll.export', ['report' => 'register', 'month' => 'October']))->assertSessionHasErrors('month');
    $this->get(route('payroll.export', ['report' => 'annual']))->assertSessionHasErrors('fy');
    $this->get(route('payroll.export', ['report' => 'payslips', 'month' => '2026-10']))->assertNotFound();
});

it('refuses the NEFT file while anybody lacks an account number or IFSC, naming them', function () {
    $response = $this->get(route('payroll.bank-file', ['run' => $this->october, 'format' => 'csv']));

    $response->assertStatus(422);
    expect($response->exception?->getMessage())->toContain('Chitra Das [E03] (no ifsc)');
});

it('writes the NEFT file as CSV and Excel once the details are complete', function () {
    PayrollLine::query()->where('run_id', $this->october->id)->where('staff_id', $this->chitra->id)->toBase()->update(['bank_ifsc' => null]);
    $this->chitra->update(['bank_ifsc' => 'HDFC0000001']);

    $csv = $this->get(route('payroll.bank-file', ['run' => $this->october, 'format' => 'csv']))->assertOk();
    expect($csv->headers->get('content-disposition'))->toContain('neft-salary-october-2026.csv');

    $lines = array_map('str_getcsv', array_filter(explode("\n", $csv->streamedContent())));
    expect($lines[0])->toBe(['Beneficiary name', 'Account number', 'IFSC', 'Amount', 'Narration'])
        ->and($lines[1])->toBe(['Asha Rao', '001234567890', 'SBIN0001234', '28200.00', 'Salary Oct 2026'])
        ->and($lines[3])->toBe(['Chitra Das', '55554444', 'HDFC0000001', '30000.00', 'Salary Oct 2026'])
        ->and($lines)->toHaveCount(4);

    $rows = downloadedRows($this->get(route('payroll.bank-file', ['run' => $this->october]))->assertOk(), 'xlsx');
    expect($rows[1][1])->toBe('001234567890')->and((float) $rows[1][3])->toBe(28200.0)->and($rows[1][4])->toBe('Salary Oct 2026');

    // A paid month downloads again; a draft never.
    // September's line had no IFSC copied, so it reads the record, mended now.
    $this->get(route('payroll.bank-file', ['run' => $this->september, 'format' => 'csv']))->assertOk();
    $this->get(route('payroll.bank-file', ['run' => $this->august]))->assertStatus(422);
    $this->get(route('payroll.bank-file', ['run' => $this->october, 'format' => 'pdf']))->assertStatus(422);
});

it('keeps the NEFT file to payroll.pay and the reports to payroll.view', function () {
    $this->actingAs(viewOnlyPayrollUser());
    $this->get(route('payroll.bank-file', ['run' => $this->october]))->assertForbidden();
    $this->get(route('payroll.export', ['report' => 'register', 'month' => '2026-10']))->assertOk();
    $this->get(route('payroll.reports'))->assertOk();

    $this->actingAs($this->payrollUser('teacher'));
    $this->get(route('payroll.export', ['report' => 'register', 'month' => '2026-10']))->assertForbidden();
    $this->get(route('payroll.reports'))->assertForbidden();
    Livewire::test(PayrollReports::class)->assertForbidden();

    $this->actingAs($this->payrollUser('accountant'));
    $this->get(route('payroll.bank-file', ['run' => $this->september, 'format' => 'xlsx']))->assertStatus(422);
});

it('never gives out another school\'s sheet or staff', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherStaff = Staff::factory()->create(['school_id' => $other->id, 'status' => 'ACTIVE']);
    $structure = StaffSalaryStructure::factory()->create(['school_id' => $other->id, 'staff_id' => $otherStaff->id]);
    $run = PayrollRun::factory()->month(2026, 6)->create(['school_id' => $other->id, 'status' => PayrollRun::STATUS_APPROVED]);
    PayrollLine::factory()->create(['school_id' => $other->id, 'run_id' => $run->id, 'structure_id' => $structure->id, 'staff_id' => $otherStaff->id]);

    $this->get(route('payroll.bank-file', ['run' => $run->id]))->assertNotFound();
    $this->get(route('payroll.export', ['report' => 'register', 'month' => '2026-06']))->assertNotFound();
    $this->get(route('payroll.export', ['report' => 'annual', 'fy' => 2026, 'staff' => $otherStaff->id]))->assertSessionHasErrors('staff');

    expect($this->reports->months())->not->toHaveKey('2026-06')
        ->and($this->reports->staffOptions())->not->toHaveKey($otherStaff->id)
        ->and($this->reports->annual(2026, $otherStaff->id)['staff'])->toBe([]);
});

// ------------------------------------------------------------------- screen --

it('previews the register, the annual and the bank list, with their downloads', function () {
    Livewire::test(PayrollReports::class)
        ->assertSet('tab', 'register')
        ->assertSet('month', '2026-10')
        ->assertSee('Asha Rao')->assertSee('Total (3 staff)')
        ->assertSee(route('payroll.export', ['report' => 'register', 'month' => '2026-10']), false)
        ->set('month', '2026-09')
        ->assertSee('Paid')
        ->call('showTab', 'annual')
        ->assertSet('fy', '2026')
        ->assertSee('Month by month')
        ->call('pickStaff', $this->asha->id)
        ->assertSet('staff', (string) $this->asha->id)
        ->assertSee('Sep 2026')->assertSee('Total for the year')
        ->call('showTab', 'bank')
        ->set('month', '2026-10')
        ->assertSee('001234567890')
        ->assertSee('Bank details missing')
        ->assertSee('Chitra Das [E03] (no ifsc)')
        // Not offered while the bank would refuse it.
        ->assertDontSee(route('payroll.bank-file', ['run' => $this->october, 'format' => 'csv']), false);
});

it('offers the NEFT file once the bank details are complete', function () {
    PayrollLine::query()->where('run_id', $this->october->id)->where('staff_id', $this->chitra->id)->toBase()->update(['bank_ifsc' => 'HDFC0000001']);

    Livewire::withQueryParams(['tab' => 'bank', 'month' => '2026-10'])->test(PayrollReports::class)
        ->assertDontSee('Bank details missing')
        ->assertSee(route('payroll.bank-file', ['run' => $this->october, 'format' => 'csv']), false)
        ->assertSee(route('payroll.bank-file', ['run' => $this->october, 'format' => 'xlsx']), false);
});

it('masks account numbers on screen without payroll.pay, and offers no NEFT file', function () {
    PayrollLine::query()->where('run_id', $this->october->id)->where('staff_id', $this->chitra->id)->toBase()->update(['bank_ifsc' => 'HDFC0000001']);

    Livewire::actingAs(viewOnlyPayrollUser())->withQueryParams(['tab' => 'bank', 'month' => '2026-10'])->test(PayrollReports::class)
        ->assertSee('XXXXXXXX7890')
        ->assertDontSee('001234567890')
        ->assertDontSee(route('payroll.bank-file', ['run' => $this->october, 'format' => 'csv']), false);
});

it('falls back from a month, year, tab or staff it cannot offer, and says when there is nothing', function () {
    Livewire::withQueryParams(['tab' => 'payslips', 'month' => '2026-08', 'fy' => '1999', 'staff' => '999999'])->test(PayrollReports::class)
        ->assertSet('tab', 'register')
        ->assertSet('month', '2026-10')
        ->assertSet('fy', '2026')
        ->assertSet('staff', '');

    PayrollRun::query()->whereKey([$this->october->id, $this->september->id])->toBase()->update(['status' => PayrollRun::STATUS_DRAFT]);

    Livewire::test(PayrollReports::class)
        ->assertSee('Nothing to report yet')
        ->assertSee(route('payroll.index'), false);
});

it('pages a long register', function () {
    for ($i = 0; $i < 30; $i++) {
        $s = $this->payrollStaff(['first_name' => 'Zed'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'last_name' => 'Extra']);
        $this->salaryFor($s, ['BASIC' => '10000']);
    }
    $run = $this->runs->approve($this->runs->generate(2026, 7));

    Livewire::withQueryParams(['month' => '2026-07'])->test(PayrollReports::class)
        ->assertSee('Asha Rao')
        ->assertDontSee('Zed29 Extra')
        ->assertDontSee('Total (33 staff)')
        ->call('gotoPage', 2)
        ->assertSee('Zed29 Extra')
        ->assertSee('Total (33 staff)');

    expect($this->reports->register($run)['totals']['staff'])->toBe(33);
});

// ---------------------------------------------------------------- dashboard --

it('puts this month\'s salary on the dashboard of whoever holds Payroll', function () {
    $html = Livewire::test(Dashboard::class)->html();

    expect($html)->toContain('data-section="dashboard.payroll"')
        ->toContain('This month’s salary')
        ->toContain('October 2026')
        ->toContain(e(route('payroll.run', $this->october->id)));

    $accountant = $this->payrollUser('accountant');
    app(RoleAbilities::class)->forget();
    expect(Livewire::actingAs($accountant)->test(Dashboard::class)->html())->toContain('data-section="dashboard.payroll"');

    $teacher = $this->payrollUser('teacher');
    expect(Livewire::actingAs($teacher)->test(Dashboard::class)->html())->not->toContain('data-section="dashboard.payroll"');
});

it('says so on the tile when no sheet has been built', function () {
    PayrollRun::query()->whereKey([$this->august->id])->delete();
    foreach ([$this->october, $this->september] as $run) {
        $this->runs->reverse($run->fresh(), 'Test');
    }

    expect($this->reports->latestMonth())->toBeNull()
        ->and(Livewire::test(Dashboard::class)->html())->toContain('No salary sheet has been built yet.');
});

it('shows on the dashboard tile only a pay month inside the session picked in the top bar', function () {
    // Payroll has no session column: the session's dates decide.
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect($this->reports->latestMonth())->toBeNull();

    $this->admin->forceFill(['academic_session_id' => $this->session->id])->save();
    app(SchoolContext::class)->forget();

    expect($this->reports->latestMonth())->toMatchArray(['label' => 'October 2026']);
});
