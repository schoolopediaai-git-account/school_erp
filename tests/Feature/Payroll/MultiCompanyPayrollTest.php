<?php

use App\Events\PayrollPaid;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\PayrollPoster;
use App\Livewire\Payroll\PayrollRunSheet;
use App\Livewire\StaffForm;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Accounts\VoucherLine;
use App\Models\Payroll\PayrollCompanyPayment;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollLineCompanyShare;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffCompanyShare;
use App\Models\Role;
use App\Models\Staff;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StaffAdvanceService;
use App\Services\Payroll\StaffCompanyService;
use App\Services\Payroll\StatutoryService;
use App\Support\Context\AccountsContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Staff salary booked in accounts companies (multi-company plan §5.5).
|
| Two companies: A (the default, "Test School") and B ("City School").
| October 2026, paid 01/11/2026:
|   Asha    Basic 31,000, PF, 1 day cut, TDS 500 - split 60% A / 40% B
|   Bharat  Basic 18,000, ESI and PT             - wholly in B
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-10 10:00'));
    $this->setUpPayroll();

    $this->chart = app(ChartOfAccountsService::class);
    $this->chart->forget();
    $this->chart->install();

    $this->ctx = app(AccountsContext::class);
    $this->companyA = $this->ctx->defaultCompanyId();
    $this->companyB = app(AccountCompanyService::class)->create(['name' => 'City School', 'short_name' => 'CS'])->id;
    $this->ctx->forget();
    $this->chart->forget();

    $this->bankA = $this->chart->ledgerId('bank');
    $this->bankB = $this->ctx->forCompany($this->companyB, fn () => $this->chart->ledgerId('bank'));
    $this->cashB = $this->ctx->forCompany($this->companyB, fn () => $this->chart->ledgerId('cash'));

    $this->runs = app(PayrollRunService::class);
    $this->staffCompanies = app(StaffCompanyService::class);
    $this->tdsId = $this->payComponent('TDS')->id;

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'is_teaching' => true, 'pf_uan' => '100200300400']);
    $this->bharat = $this->payrollStaff(['first_name' => 'Bharat', 'last_name' => 'Singh', 'is_teaching' => false, 'esi_number' => '3100123456']);

    $this->salaryFor($this->asha, ['BASIC' => '31000'], ['pf_applicable' => true]);
    $this->salaryFor($this->bharat, ['BASIC' => '18000'], ['esi_applicable' => true, 'pt_applicable' => true]);
    $this->slabFor($this->payComponent('PT'), [[0, 10000, 0], [10001, null, 200]]);

    PayrollDeduction::factory()->decided(PayrollDeduction::STATUS_DEDUCT)->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-07']);

    $this->staffCompanies->save($this->asha, 'split', null, [
        ['company_id' => $this->companyA, 'percent' => '60'],
        ['company_id' => $this->companyB, 'percent' => '40'],
    ]);
    $this->staffCompanies->save($this->bharat, 'one', $this->companyB);
});

/** The October sheet, approved. */
function mcpApproved($test): PayrollRun
{
    $run = $test->runs->generate(2026, 10);
    $test->runs->setManual($run->lines()->where('staff_id', $test->asha->id)->firstOrFail(), $test->tdsId, '500');

    return $test->runs->approve($run->fresh());
}

function mcpPaid($test): PayrollRun
{
    return $test->runs->pay(mcpApproved($test), 0, '2026-11-01', [$test->companyA => $test->bankA, $test->companyB => $test->bankB])->fresh();
}

/** @return array<string, array{0: string, 1: string}> system key (or name) => [debit, credit] */
function mcpLines(Voucher $voucher): array
{
    $out = [];
    // scope-exempt: a voucher's lines in whichever company it is.
    foreach (VoucherLine::query()->withoutGlobalScope('company')->where('voucher_id', $voucher->id)->get() as $line) {
        // scope-exempt: the line's ledger is in the voucher's company.
        $ledger = Ledger::query()->withoutGlobalScope('company')->find($line->ledger_id);
        $key = $ledger->system_key ?? $ledger->name;
        $out[$key] = [bcadd($out[$key][0] ?? '0', (string) $line->debit_amount, 2), bcadd($out[$key][1] ?? '0', (string) $line->credit_amount, 2)];
    }

    return $out;
}

function mcpVoucher(string $key): ?Voucher
{
    // scope-exempt: across the school's companies.
    return Voucher::query()->withoutGlobalScope('company')->where('source_key', $key)->first();
}

// ------------------------------------------------------------ the split --

it('cuts an amount by percent to the paisa, the last company taking the rest', function () {
    expect(StaffCompanyService::split('10.01', [1 => '60.00', 2 => '40.00']))->toBe([1 => '6.01', 2 => '4.00'])
        ->and(StaffCompanyService::split('0.05', [1 => '60.00', 2 => '40.00']))->toBe([1 => '0.03', 2 => '0.02'])
        ->and(StaffCompanyService::split('100.00', [1 => '33.33', 2 => '33.33', 3 => '33.34']))->toBe([1 => '33.33', 2 => '33.33', 3 => '33.34'])
        ->and(StaffCompanyService::split('1.00', [1 => '33.33', 2 => '66.67']))->toBe([1 => '0.33', 2 => '0.67'])
        ->and(StaffCompanyService::split('500.00', [7 => '100.00']))->toBe([7 => '500.00']);
});

it('refuses a split that does not add up to exactly 100%', function () {
    expect(fn () => $this->staffCompanies->save($this->asha, 'split', null, [
        ['company_id' => $this->companyA, 'percent' => '60'],
        ['company_id' => $this->companyB, 'percent' => '30'],
    ]))->toThrow(DomainRefusal::class, '90.00%');

    expect(fn () => $this->staffCompanies->save($this->asha, 'split', null, [
        ['company_id' => $this->companyA, 'percent' => '100'],
        ['company_id' => $this->companyA, 'percent' => '0'],
    ]))->toThrow(DomainRefusal::class);

    expect(fn () => $this->staffCompanies->save($this->asha, 'split', null, [
        ['company_id' => $this->companyA, 'percent' => '100.5'],
        ['company_id' => $this->companyB, 'percent' => '-0.5'],
    ]))->toThrow(DomainRefusal::class);

    // Unchanged: still 60 / 40.
    expect($this->staffCompanies->sharesOf($this->asha->id))->toBe([$this->companyA => '60.00', $this->companyB => '40.00'])
        ->and($this->asha->fresh()->account_company_id)->toBeNull(); // the primary (60%) is the default company
});

it('has the database refuse a share outside 0-100', function () {
    expect(fn () => StaffCompanyShare::query()->create(['staff_id' => $this->asha->id, 'company_id' => $this->companyB, 'percent' => '0']))
        ->toThrow(QueryException::class);
});

// ------------------------------------------------------------- posting --

it('posts one voucher per company, each balanced, together the whole sheet', function () {
    $run = mcpPaid($this);

    $a = mcpVoucher(PayrollPoster::companyPaidKey($run->id, $this->companyA));
    $b = mcpVoucher(PayrollPoster::companyPaidKey($run->id, $this->companyB));

    expect($a)->not->toBeNull()->and($b)->not->toBeNull()
        ->and((int) $a->company_id)->toBe($this->companyA)
        ->and((int) $b->company_id)->toBe($this->companyB)
        ->and(mcpVoucher(PayrollPoster::paidKey($run->id)))->toBeNull()
        ->and($run->voucher_id)->toBe($a->id);

    $la = mcpLines($a);
    $lb = mcpLines($b);

    // Each voucher balances.
    foreach ([$la, $lb] as $lines) {
        $dr = array_reduce($lines, fn ($c, $l) => bcadd($c, $l[0], 2), '0');
        $cr = array_reduce($lines, fn ($c, $l) => bcadd($c, $l[1], 2), '0');
        expect($dr)->toBe($cr);
    }

    // Together: the gross, the net from the banks, PF/ESI/PT/TDS payable as one company would have.
    $sum = fn (string $key, int $side) => bcadd($la[$key][$side] ?? '0', $lb[$key][$side] ?? '0', 2);
    $gross = bcadd($sum('salary_teaching', 0), $sum('salary_non_teaching', 0), 2);

    expect($gross)->toBe((string) $run->total_gross)
        ->and(bcadd($la['bank'][1], $lb['bank'][1], 2))->toBe((string) $run->total_net)
        ->and($sum('employer_pf', 0))->toBe((string) $run->total_employer_pf)
        ->and($sum('employer_esi', 0))->toBe((string) $run->total_employer_esi);

    // Asha's 60/40: A has 60% of her teaching salary; Bharat (non-teaching) is wholly in B.
    $ashaGross = (string) $run->lines()->where('staff_id', $this->asha->id)->value('gross_earned');
    $cut = StaffCompanyService::split($ashaGross, [$this->companyA => '60.00', $this->companyB => '40.00']);
    expect($la['salary_teaching'][0])->toBe($cut[$this->companyA])
        ->and($lb['salary_teaching'][0])->toBe($cut[$this->companyB])
        ->and($la)->not->toHaveKey('salary_non_teaching')
        ->and($la)->not->toHaveKey('esi_payable');

    // The split is frozen on the sheet, and each company's bank is noted.
    expect(PayrollLineCompanyShare::query()->where('run_id', $run->id)->count())->toBe(3)
        ->and(PayrollCompanyPayment::ledgersFor(PayrollCompanyPayment::RUN, $run->id))->toBe([$this->companyA => $this->bankA, $this->companyB => $this->bankB]);
});

it('splits PF, ESI, PT and TDS payable in the same ratio, and deposits them per company', function () {
    $run = mcpPaid($this);
    $statutory = app(StatutoryService::class);

    $pf = $statutory->companyDues('PF', 2026, 10);
    expect(array_keys($pf))->toBe([$this->companyA, $this->companyB])
        ->and(bcadd($pf[$this->companyA]['due'], $pf[$this->companyB]['due'], 2))->toBe($statutory->dues(2026, 10)['PF']['due']);

    // PF is only Asha's: 60 / 40 of employee + employer PF.
    $ashaLine = $run->lines()->where('staff_id', $this->asha->id)->with('components')->first();
    $employeePf = (string) $ashaLine->components->firstWhere('system_code', 'PF')->amount;
    $expectA = bcadd(StaffCompanyService::split($employeePf, [$this->companyA => '60', $this->companyB => '40'])[$this->companyA],
        StaffCompanyService::split((string) $ashaLine->employer_pf, [$this->companyA => '60', $this->companyB => '40'])[$this->companyA], 2);
    expect($pf[$this->companyA]['due'])->toBe($expectA);

    // ESI and PT are Bharat's: wholly B.
    $esi = $statutory->companyDues('ESI', 2026, 10);
    expect($esi[$this->companyA]['due'])->toBe('0.00')->and($esi[$this->companyB]['due'])->toBe($statutory->dues(2026, 10)['ESI']['due']);

    // Deposit the whole PF: one voucher per company, each from its own bank.
    $due = $statutory->dues(2026, 10)['PF']['due'];
    $payment = $statutory->pay('PF', 2026, 10, $due, 0, '2026-11-05', 'CH-1', null, false, [$this->companyA => $this->bankA, $this->companyB => $this->bankB]);

    $va = mcpVoucher(StatutoryService::companySourceKey($payment->id, $this->companyA));
    $vb = mcpVoucher(StatutoryService::companySourceKey($payment->id, $this->companyB));
    expect(mcpLines($va))->toBe(['pf_payable' => [$pf[$this->companyA]['due'], '0.00'], 'bank' => ['0.00', $pf[$this->companyA]['due']]])
        ->and(mcpLines($vb))->toBe(['pf_payable' => [$pf[$this->companyB]['due'], '0.00'], 'bank' => ['0.00', $pf[$this->companyB]['due']]])
        ->and($statutory->companyDues('PF', 2026, 10)[$this->companyA]['balance'])->toBe('0.00')
        ->and($statutory->companyDues('PF', 2026, 10)[$this->companyB]['balance'])->toBe('0.00');

    // ESI is owed only by B: one voucher there, under the plain key, and A is not asked for a bank.
    expect($statutory->depositCompanies('ESI', 2026, 10))->toHaveCount(1)
        ->and($statutory->depositCompanies('ESI', 2026, 10)[0]['company_id'])->toBe($this->companyB);
    $esi = $statutory->pay('ESI', 2026, 10, $statutory->dues(2026, 10)['ESI']['due'], $this->bankB, '2026-11-05');
    expect((int) mcpVoucher(StatutoryService::sourceKey($esi->id))->company_id)->toBe($this->companyB);

    // Reversing the deposit cancels both.
    $statutory->reverse($payment, 'Wrong challan');
    expect($va->fresh()->status)->toBe(Voucher::CANCELLED)->and($vb->fresh()->status)->toBe(Voucher::CANCELLED);
});

it('asks for each company\'s bank and refuses a ledger of the other company', function () {
    $run = mcpApproved($this);

    expect(fn () => $this->runs->pay($run, 0, '2026-11-01', [$this->companyA => $this->bankA, $this->companyB => $this->bankA]))
        ->toThrow(DomainRefusal::class, 'City School');

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_APPROVED)
        ->and(PayrollLineCompanyShare::query()->where('run_id', $run->id)->count())->toBe(0);
});

it('cancels every company voucher when the sheet is reversed', function () {
    $run = mcpPaid($this);

    $this->runs->reverse($run, 'Wrong basic');

    foreach ([$this->companyA, $this->companyB] as $company) {
        $voucher = mcpVoucher(PayrollPoster::companyPaidKey($run->id, $company));
        expect($voucher->status)->toBe(Voucher::CANCELLED)
            // scope-exempt: the reversal is in the voucher's company.
            ->and((int) Voucher::query()->withoutGlobalScope('company')->where('reversal_of_id', $voucher->id)->value('company_id'))->toBe($company);
    }
});

it('pays a held salary per company, and reversal cancels those too', function () {
    $run = mcpApproved($this);
    $this->runs->hold($run->lines()->where('staff_id', $this->asha->id)->firstOrFail(), 'Documents pending');
    $run = $this->runs->pay($run->fresh(), 0, '2026-11-01', [$this->companyA => $this->bankA, $this->companyB => $this->bankB])->fresh();

    $line = $run->lines()->where('staff_id', $this->asha->id)->firstOrFail();
    $held = $this->runs->heldByCompany($run, $line);
    expect(array_keys($held))->toBe([$this->companyA, $this->companyB])
        ->and(bcadd($held[$this->companyA], $held[$this->companyB], 2))->toBe($line->owed());

    // The sheet's vouchers keep the held part in salary payable, per company.
    expect(mcpLines(mcpVoucher(PayrollPoster::companyPaidKey($run->id, $this->companyA)))['salary_payable'][1])->toBe($held[$this->companyA]);

    $this->runs->release($line, 0, '2026-11-08', [$this->companyA => $this->bankA, $this->companyB => $this->cashB]);

    $ra = mcpVoucher(PayrollRunService::companyReleasedKey($line->id, $this->companyA));
    $rb = mcpVoucher(PayrollRunService::companyReleasedKey($line->id, $this->companyB));
    expect(mcpLines($ra))->toBe(['salary_payable' => [$held[$this->companyA], '0.00'], 'bank' => ['0.00', $held[$this->companyA]]])
        ->and(mcpLines($rb))->toBe(['salary_payable' => [$held[$this->companyB], '0.00'], 'cash' => ['0.00', $held[$this->companyB]]]);

    $this->runs->reverse($run->fresh(), 'Wrong month');
    expect($ra->fresh()->status)->toBe(Voucher::CANCELLED)->and($rb->fresh()->status)->toBe(Voucher::CANCELLED);
});

it('gives an advance in the primary company and recovers it there', function () {
    $advances = app(StaffAdvanceService::class);

    // Asha: 60% A is her primary company; B's cash is refused.
    expect(fn () => $advances->give($this->asha, ['given_on' => '2026-10-05', 'amount' => '3000', 'instalment_amount' => '1000', 'starts' => '2026-10', 'through_ledger_id' => $this->cashB]))
        ->toThrow(DomainRefusal::class);

    $advance = $advances->give($this->asha, ['given_on' => '2026-10-05', 'amount' => '3000', 'instalment_amount' => '1000', 'starts' => '2026-10', 'through_ledger_id' => $this->bankA]);
    // scope-exempt: checking the company the voucher landed in.
    expect((int) Voucher::query()->withoutGlobalScope('company')->whereKey($advance->voucher_id)->value('company_id'))->toBe($this->companyA);

    $run = mcpPaid($this);
    $la = mcpLines(mcpVoucher(PayrollPoster::companyPaidKey($run->id, $this->companyA)));
    $lb = mcpLines(mcpVoucher(PayrollPoster::companyPaidKey($run->id, $this->companyB)));

    expect($la['staff_advance'][1])->toBe('1000.00')
        ->and($lb)->not->toHaveKey('staff_advance');

    // Bharat is wholly in B: his advance is given there.
    expect($advances->givingCompany($this->bharat->id)['company_id'])->toBe($this->companyB);
});

it('keeps a sheet of a one-company school exactly as before', function () {
    // Nobody split: both in the default company.
    $this->staffCompanies->save($this->asha, 'one', $this->companyA);
    $this->staffCompanies->save($this->bharat, 'one', $this->companyA);

    $run = $this->runs->pay(mcpApproved($this), $this->bankA, '2026-11-01')->fresh();

    $voucher = mcpVoucher(PayrollPoster::paidKey($run->id));
    expect($voucher)->not->toBeNull()
        ->and((int) $voucher->company_id)->toBe($this->companyA)
        ->and(PayrollLineCompanyShare::query()->where('run_id', $run->id)->exists())->toBeFalse()
        ->and(PayrollCompanyPayment::query()->exists())->toBeFalse()
        ->and(PayrollPaid::fromRun($run)->companies)->toBe([]);

    $this->runs->reverse($run, 'Wrong');
    expect($voucher->fresh()->status)->toBe(Voucher::CANCELLED);
});

it('posts a sheet wholly in another company there, under the old key', function () {
    $this->staffCompanies->save($this->asha, 'one', $this->companyB);

    expect(fn () => $this->runs->pay(mcpApproved($this), $this->bankA, '2026-11-01'))->toThrow(DomainRefusal::class);

    $run = $this->runs->pay(PayrollRun::query()->where('year', 2026)->where('month', 10)->firstOrFail(), $this->bankB, '2026-11-01')->fresh();

    $voucher = mcpVoucher(PayrollPoster::paidKey($run->id));
    expect((int) $voucher->company_id)->toBe($this->companyB)
        ->and(PayrollCompanyPayment::query()->exists())->toBeFalse();
});

// -------------------------------------------------------------- screens --

it('asks for a bank per company in the pay drawer of a split sheet', function () {
    $run = mcpApproved($this);

    $component = Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->call('startPay')
        ->assertSee('City School · paid from');

    expect(array_map('intval', array_keys($component->get('companyLedgers'))))->toBe([$this->companyA, $this->companyB]);

    $component->set('companyLedgers.'.$this->companyB, (string) $this->cashB)
        ->set('payment.paid_on', '2026-11-01')
        ->call('pay')
        ->assertHasNoErrors();

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_PAID)
        ->and(PayrollCompanyPayment::ledgersFor(PayrollCompanyPayment::RUN, $run->id)[$this->companyB])->toBe($this->cashB);
});

/** @return array<string, mixed> a complete, valid staff form */
function mcpStaffForm(array $overrides = []): array
{
    return array_merge([
        'role_id' => Role::where('code', 'teacher')->value('id'),
        'designation_code' => 'TGT',
        'department_code' => 'MATHS',
        'employment_type_code' => 'PERMANENT',
        'joined_on' => '2026-10-01',
        'status_code' => 'ACTIVE',
        'is_teaching' => true,
        'first_name' => 'Neha',
        'last_name' => 'Kulkarni',
        'dob' => '1990-03-14',
        'gender' => 'F',
        'nationality' => 'IN',
        'mobile' => '9820011223',
        'current_address' => '12 FC Road',
        'current_city' => 'Pune',
        'current_state_code' => 'MH',
        'current_district_id' => builtInDistrictId('MH', 'Pune'),
        'current_pin' => '411004',
        'highest_qualification_code' => 'POST_GRADUATE',
        'subjects_taught' => 'Mathematics',
        'is_tet_qualified' => false,
        'is_cwsn' => false,
        'monthly_salary' => '25000',
    ], $overrides);
}

it('saves "Salary booked in" from the staff form, and refuses a split that is not 100%', function () {
    Livewire::test(StaffForm::class)
        ->set('step', StaffForm::salaryStep())
        ->assertSee('Salary booked in')
        ->set('form', mcpStaffForm([
            'salary_company_mode' => 'split',
            'salary_company_id' => (string) $this->companyA,
            'salary_company_shares' => [
                ['company_id' => (string) $this->companyA, 'percent' => '70'],
                ['company_id' => (string) $this->companyB, 'percent' => '20'],
            ],
        ]))
        ->call('save')
        ->assertHasErrors('form.salary_company_shares');

    // Refused: nothing half saved - not the person, not the salary.
    expect(Staff::query()->where('first_name', 'Neha')->exists())->toBeFalse();

    Livewire::test(StaffForm::class)
        ->set('form', mcpStaffForm([
            'salary_company_mode' => 'split',
            'salary_company_id' => (string) $this->companyA,
            'salary_company_shares' => [
                ['company_id' => (string) $this->companyA, 'percent' => '25'],
                ['company_id' => (string) $this->companyB, 'percent' => '75'],
            ],
        ]))
        ->call('save')
        ->assertHasNoErrors();

    $neha = Staff::query()->where('first_name', 'Neha')->firstOrFail();
    expect($this->staffCompanies->sharesOf($neha->id))->toBe([$this->companyA => '25.00', $this->companyB => '75.00'])
        ->and((int) $neha->account_company_id)->toBe($this->companyB);

    // Back to one school: the shares go.
    $form = Livewire::test(StaffForm::class, ['staff' => $neha]);
    expect($form->get('form.salary_company_mode'))->toBe('split');
    $form->set('form.salary_company_mode', 'one')->set('form.salary_company_id', (string) $this->companyA)->call('save')->assertHasNoErrors();

    expect(StaffCompanyShare::query()->where('staff_id', $neha->id)->exists())->toBeFalse()
        ->and($neha->fresh()->account_company_id)->toBeNull();
});
it('hides "Salary booked in" while the school has one company', function () {
    AccountCompany::query()->whereKey($this->companyB)->update(['is_active' => false]);
    $this->ctx->forget();

    Livewire::test(StaffForm::class, ['staff' => $this->bharat])
        ->set('step', StaffForm::salaryStep())
        ->assertSee('Monthly salary')
        ->assertDontSee('Salary booked in');
});
