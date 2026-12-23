<?php

use App\Livewire\Payroll\PayrollRunSheet;
use App\Livewire\Payroll\StaffAdvances;
use App\Models\Payroll\StaffAdvance;
use App\Models\Payroll\StaffAdvanceSkip;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\User;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StaffAdvanceService;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Payroll -> Staff advances, and the hold / release / hours actions on a
| month's sheet (M16-11, M16-13; §17 Phase 2A). The screens call the
| services and show what they say, with the right ability behind each step.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-03 10:00'));
    $this->setUpPayroll();

    $chart = app(ChartOfAccountsService::class);
    $chart->forget();
    $chart->install();
    $this->bank = $chart->ledgerId('bank');
    $this->cash = $chart->ledgerId('cash');

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao']);
    $this->salaryFor($this->asha, ['BASIC' => '31000']);
});

// ------------------------------------------------------- staff advances --

it('gives an advance from the side panel, and says what is wrong first', function () {
    Livewire::test(StaffAdvances::class)
        ->assertSee(__('No advance is being recovered. When one is given, the salary sheet cuts its instalment every month until it is paid back.'))
        ->call('startGive')
        ->assertSet('giving', true)
        ->assertSee('Asha Rao')
        ->set('form.staff_id', (string) $this->asha->id)
        ->set('form.amount', '10000.50')
        ->set('form.instalment_amount', '')
        ->call('give')
        ->assertHasErrors(['form.amount', 'form.instalment_amount'])
        ->set('form.amount', '10000')
        ->set('form.instalment_amount', '12000')
        ->call('give')
        ->assertHasErrors(['form.instalment_amount'])
        ->set('form.instalment_amount', '2000')
        ->set('form.starts', '2026-11')
        ->call('give')
        ->assertHasNoErrors()
        ->assertSet('giving', false)
        ->assertSee('Asha Rao')
        ->assertSee('10,000');

    $advance = StaffAdvance::query()->sole();
    expect($advance->amount)->toBe('10000.00')->and($advance->starts_month)->toBe(11);
});

it('opens the schedule: skip a month, change the instalment, close it with cash', function () {
    $advance = app(StaffAdvanceService::class)->give($this->asha, ['given_on' => '2026-10-05', 'amount' => '6000', 'instalment_amount' => '2000', 'starts' => '2026-11', 'through_ledger_id' => $this->cash]);

    $page = Livewire::test(StaffAdvances::class)
        ->call('open', $advance->id)
        ->assertSee(__('Month by month'))
        ->assertSee('November 2026')
        ->assertSee('January 2027')
        ->set('skipMonth', '2026-11')
        ->call('skip')
        ->assertHasNoErrors()
        ->assertSee(__('Skipped'))
        ->assertSee(__('Cut it after all'));

    expect(StaffAdvanceSkip::query()->count())->toBe(1);

    $page->call('unskip', 2026, 11)->assertDontSee(__('Cut it after all'))
        ->set('newInstalment', '3000')
        ->call('changeInstalment')
        ->assertHasNoErrors();
    expect($advance->fresh()->instalment_amount)->toBe('3000.00');

    $page->set('repay.through_ledger_id', (string) $this->bank)
        ->set('repay.paid_on', '2026-11-02')
        ->call('askClose')
        ->assertSet('closing', true)
        ->assertSee(__('Close this advance?'))
        ->call('closeEarly')
        ->assertSet('closing', false);

    expect($advance->fresh()->status)->toBe(StaffAdvance::STATUS_CLOSED);
});

it('cancels a mistaken advance with a reason', function () {
    $advance = app(StaffAdvanceService::class)->give($this->asha, ['given_on' => '2026-10-05', 'amount' => '6000', 'instalment_amount' => '2000', 'starts' => '2026-11', 'through_ledger_id' => $this->cash]);

    Livewire::test(StaffAdvances::class)
        ->call('open', $advance->id)
        ->call('askCancel')
        ->call('cancel')
        ->assertHasErrors(['cancelReason'])
        ->set('cancelReason', 'Wrong person')
        ->call('cancel')
        ->assertHasNoErrors();

    expect($advance->fresh()->status)->toBe(StaffAdvance::STATUS_CANCELLED);
});

it('downloads the outstanding advances as Excel', function () {
    app(StaffAdvanceService::class)->give($this->asha, ['given_on' => '2026-10-05', 'amount' => '6000', 'instalment_amount' => '2000', 'starts' => '2026-11', 'through_ledger_id' => $this->cash]);

    Livewire::test(StaffAdvances::class)
        ->assertSee(__('Outstanding advances'))
        ->call('download')
        ->assertFileDownloaded('Outstanding staff advances 2026-11-03.xlsx');
});

it('shows the list to a viewer without the give button, and refuses a teacher', function () {
    $this->actingAs($this->payrollUser('accountant'));
    Livewire::test(StaffAdvances::class)->assertSee(__('Give an advance'));

    $this->actingAs($this->payrollUser('teacher'));
    Livewire::test(StaffAdvances::class)->assertForbidden();
    $this->get(route('payroll.advances'))->assertForbidden();
});

it('refuses giving to somebody without the pay ability, on the screen too', function () {
    $this->actingAs(viewOnlyPayroll($this->payrollUser('accountant')));

    Livewire::test(StaffAdvances::class)->assertDontSee(__('Give an advance'))->call('startGive')->assertForbidden();
});

// ------------------------------------------------------------ the sheet --

it('holds a line on the sheet, pays the rest later from the side panel', function () {
    $runs = app(PayrollRunService::class);
    $run = $runs->approve($runs->generate(2026, 10));
    $line = $run->lines()->firstOrFail();

    $page = Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->call('toggle', $line->id)
        ->assertSee(__('Hold or pay in part'))
        ->call('holdLine')
        ->assertHasErrors(['hold.reason'])
        ->set('hold.reason', 'Documents pending')
        ->set('hold.pay_now', '40000')
        ->call('holdLine')
        ->assertHasErrors(['hold.pay_now'])
        ->set('hold.pay_now', '11000')
        ->call('holdLine')
        ->assertHasNoErrors()
        ->assertSee(__('Part payment'));

    expect($line->fresh()->held)->toBeTrue()->and($line->fresh()->pay_now)->toBe('11000.00');

    $page->call('startPay')->assertSee('Record payment of ₹11,000')
        ->set('payment.ledger_id', (string) $this->bank)
        ->set('payment.paid_on', '2026-11-01')
        ->call('pay')
        ->assertHasNoErrors()
        ->assertSee(__('Pay rest'))
        ->call('startRelease', $line->id)
        ->assertSee(__('Pay held salary'))
        ->set('release.ledger_id', (string) $this->bank)
        ->set('release.paid_on', '2026-11-02')
        ->call('releaseLine')
        ->assertHasNoErrors()
        ->assertSet('releasingId', null)
        ->assertDontSee(__('Pay rest'));

    expect($line->fresh()->released_at)->not->toBeNull()->and($line->fresh()->release_voucher_id)->not->toBeNull();
});

it('takes hours for somebody paid by the hour on a draft sheet', function () {
    $guest = $this->payrollStaff(['first_name' => 'Gita', 'last_name' => 'Guest']);
    $this->salaryFor($guest, ['BASIC' => '0'], ['pay_basis' => StaffSalaryStructure::PAY_HOURLY, 'hourly_rate' => '300']);

    $run = app(PayrollRunService::class)->generate(2026, 10);
    $line = $run->lines()->where('staff_id', $guest->id)->firstOrFail();

    Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->call('toggle', $line->id)
        ->assertSee(__('Paid by the hour'))
        ->set('hours', 'many')
        ->call('saveHours')
        ->assertHasErrors(['hours'])
        ->set('hours', '20')
        ->call('saveHours')
        ->assertHasNoErrors()
        ->assertSee('6,000');

    expect($line->fresh()->gross_earned)->toBe('6000.00');
});

it('hides hold from somebody who may only view the sheet', function () {
    $run = app(PayrollRunService::class)->generate(2026, 10);
    $line = $run->lines()->firstOrFail();

    $this->actingAs(viewOnlyPayroll($this->payrollUser('accountant')));
    Livewire::test(PayrollRunSheet::class, ['run' => $run])
        ->call('toggle', $line->id)
        ->assertDontSee(__('Hold or pay in part'))
        ->set('hold.reason', 'x')
        ->call('holdLine')
        ->assertForbidden();

    $this->actingAs($this->payrollUser('teacher'));
    Livewire::test(PayrollRunSheet::class, ['run' => $run])->assertForbidden();
});

/** An accountant whose payroll.pay and payroll.prepare were taken away on Permissions. */
function viewOnlyPayroll(User $user): User
{
    foreach (['payroll.pay', 'payroll.prepare'] as $ability) {
        DB::table('user_abilities')->insert(['user_id' => $user->id, 'ability' => $ability, 'granted' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    app(RoleAbilities::class)->forget();

    return $user;
}
