<?php

use App\Livewire\Payroll\PayrollRuns;
use App\Livewire\Payroll\PayrollRunSheet;
use App\Models\Accounts\Voucher;
use App\Models\Payroll\PayrollDeduction;
use App\Models\Payroll\PayrollRun;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Payroll -> Salary sheets and one month's sheet (M16-04, M16-06): the
| screens call PayrollRunService and show what it says, with the right
| ability behind every button.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 10:00'));
    $this->setUpPayroll();

    $chart = app(ChartOfAccountsService::class);
    $chart->forget();
    $chart->install();
    $this->bank = $chart->ledgerId('bank');

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao']);
    $this->salaryFor($this->asha, ['BASIC' => '31000']);
    $this->esha = $this->payrollStaff(['first_name' => 'Esha', 'last_name' => 'Jain']);
});

it('lists the months, warns what stands in the way, and generates the chosen one', function () {
    PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);

    Livewire::test(PayrollRuns::class)
        ->set('month', '2026-10')
        ->assertSee('Generate October 2026')
        ->assertSee('Esha Jain')
        ->assertSee(__('Awaiting approval'))
        ->assertSee(route('payroll.deductions'))
        ->call('generate')
        ->assertRedirect(route('payroll.run', PayrollRun::query()->firstOrFail()));

    Livewire::test(PayrollRuns::class)
        ->set('month', '2026-10')
        ->assertSee('Build October 2026 again')
        ->assertSee('October 2026')
        ->assertSee(__('Draft'));
});

it('shows the accountant no link to deduction approval and no generate button to a viewer', function () {
    PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);

    $this->actingAs($this->payrollUser('accountant'));
    Livewire::test(PayrollRuns::class)->set('month', '2026-10')
        ->assertSee(__('Awaiting approval'))
        ->assertDontSee(route('payroll.deductions'));

    $this->actingAs($this->payrollUser('teacher'));
    Livewire::test(PayrollRuns::class)->assertForbidden();
});

it('walks a sheet through details, a typed amount, approve, pay and reverse', function () {
    $run = app(PayrollRunService::class)->generate(2026, 10);
    $line = $run->lines()->firstOrFail();
    $tds = $this->payComponent('TDS');

    $page = Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->assertSee('Asha Rao')
        ->assertSee('31,000')
        ->assertSee(route('payroll.payslip', $line))
        ->assertSee(route('payroll.payslips', $run))
        ->call('toggle', $line->id)
        ->assertSee(__('Typed on the sheet'))
        ->set("amounts.{$tds->id}", 'abc')
        ->call('saveAmounts')
        ->assertHasErrors("amounts.{$tds->id}")
        ->set("amounts.{$tds->id}", '1,500')
        ->call('saveAmounts')
        ->assertHasNoErrors()
        ->assertDispatched('toast');

    expect($line->fresh()->net)->toBe('29500.00');

    $page->call('askApprove')
        ->assertSee(__('This will lock the sheet for :count staff, net pay :net, and give each a payslip number. Nothing on it can change afterwards; a mistake means reversing it.', ['count' => 1, 'net' => '₹29,500.00']), false)
        ->call('approve')
        ->assertSet('approving', false);

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_APPROVED)->and($line->fresh()->payslip_no)->toBe('PS/2026-27/0001');

    $page->call('startPay')
        ->assertSet('paying', true)
        ->assertSee(__('Paid from'))
        ->set('payment.ledger_id', (string) $this->bank)
        ->set('payment.paid_on', '2026-09-01')
        ->call('pay')
        ->assertHasErrors('payment.paid_on')
        ->set('payment.paid_on', '2026-11-02')
        ->call('pay')
        ->assertSet('paying', false)
        ->assertSee(__('Accounts voucher'));

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_PAID)->and(Voucher::query()->count())->toBe(1);

    $page->call('askReverse')
        ->call('reverse')
        ->assertHasErrors('reason')
        ->set('reason', 'Wrong month')
        ->call('reverse')
        ->assertSet('reversing', false);

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_REVERSED)
        ->and(Voucher::query()->where('status', Voucher::CANCELLED)->count())->toBe(1);
});

it('says why approval is refused, in a toast, and keeps the sheet a draft', function () {
    PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);
    $run = app(PayrollRunService::class)->generate(2026, 10);

    Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->assertSee(__('1 awaiting', []), false)
        ->call('askApprove')
        ->call('approve')
        ->assertDispatched('toast', fn ($name, $params) => $params['variant'] === 'error' && str_contains($params['message'], 'Deduction approval'));

    expect($run->fresh()->status)->toBe(PayrollRun::STATUS_DRAFT);
});

it('keeps each step behind its ability on the sheet', function () {
    $run = app(PayrollRunService::class)->generate(2026, 10);

    $this->actingAs($this->payrollUser('accountant'));
    Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->assertDontSee(__('Approve'))
        ->call('askApprove')
        ->assertForbidden();

    $this->actingAs($this->payrollUser('teacher'));
    Livewire::test(PayrollRunSheet::class, ['run' => $run])->assertForbidden();
    $this->get(route('payroll.run', $run))->assertForbidden();
});

it('renders the pages over HTTP, with an empty list and a sheet', function () {
    $this->get(route('payroll.index'))->assertOk()->assertSee(__('No salary sheet has been built. Choose a month above and generate it: everybody on the roll with a salary structure gets a line.'));

    $run = app(PayrollRunService::class)->generate(2026, 10);
    $this->get(route('payroll.index'))->assertOk()->assertSee('October 2026');
    $this->get(route('payroll.run', $run))->assertOk()->assertSee('Asha Rao')->assertSee(__('Payslips'));
});

it('offers the bank file on an approved or paid sheet to payroll.pay only', function () {
    $runs = app(PayrollRunService::class);
    $run = $runs->generate(2026, 10);
    $link = route('payroll.bank-file', ['run' => $run, 'format' => 'xlsx']);

    // A draft has no bank file yet.
    Livewire::test(PayrollRunSheet::class, ['run' => $run])->assertDontSee(__('Bank file'))->assertDontSeeHtml($link);

    $runs->approve($run->fresh());
    $run = $run->fresh();

    $accountant = $this->payrollUser('accountant');
    $this->actingAs($accountant);
    Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->assertSee(__('Bank file'))
        ->assertSeeHtml(e($link));

    // The same accountant with payroll.pay taken away.
    DB::table('user_abilities')->insert(['user_id' => $accountant->id, 'ability' => 'payroll.pay', 'granted' => false, 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();
    $this->actingAs($accountant->fresh());

    Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->assertSee(__('Payslips'))
        ->assertDontSee(__('Bank file'))
        ->assertDontSeeHtml($link);
});
