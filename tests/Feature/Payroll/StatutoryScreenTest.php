<?php

use App\Livewire\Payroll\StatutoryDues;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StatutoryPayment;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StatutoryService;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| Payroll -> PF, ESI, PT and TDS (M16-12): the screen shows what
| StatutoryService says, records and reverses deposits through it, and
| downloads the returns - with payroll.pay behind every money button.
|
| October 2026: Asha, Basic 31,000 with PF -> PF due 1,800 + 1,800.
*/

uses(SetsUpPayroll::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-10 10:00'));
    $this->setUpPayroll();

    $chart = app(ChartOfAccountsService::class);
    $chart->forget();
    $chart->install();
    $this->bank = $chart->ledgerId('bank');

    $this->asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'pf_uan' => '100200300400']);
    $this->salaryFor($this->asha, ['BASIC' => '31000'], ['pf_applicable' => true]);
});

function paidOctober(): PayrollRun
{
    $runs = app(PayrollRunService::class);
    $run = $runs->approve($runs->generate(2026, 10));

    return $runs->pay($run, test()->bank, '2026-11-01')->fresh();
}

it('opens on the latest paid month with what is due, and the empty states', function () {
    paidOctober();

    Livewire::test(StatutoryDues::class)
        ->assertSet('month', '2026-10')
        ->assertSee(__('Provident fund (PF)'))
        ->assertSee('3,600.00')
        ->assertSee(__('To deposit'))
        ->assertSee(__('No deposits yet'))
        ->assertSee('Asha Rao')
        ->assertSee('100200300400')
        ->assertSee(__('Download ECR file'));

    Livewire::test(StatutoryDues::class)
        ->set('month', '2026-08')
        ->assertSee(__('No salary sheet for :month. Nothing is due until it is built, approved and paid.', ['month' => 'August 2026']))
        ->assertSee(__('Nothing to report'))
        ->assertSee(__('Other months not settled'))
        ->assertDontSee(__('Download ECR file'));
});

it('records a deposit from the side panel, and refuses more than due until it is ticked with a note', function () {
    paidOctober();

    $page = Livewire::test(StatutoryDues::class)
        ->call('startPay', 'PF')
        ->assertSet('payingKind', 'PF')
        ->assertSet('payment.amount', '3600')
        ->assertSet('payment.ledger_id', (string) $this->bank)
        ->assertSee(__('Record deposit'))
        ->set('payment.amount', '4000')
        ->set('payment.challan_no', 'TRRN-1')
        ->call('pay')
        ->assertHasErrors('payment.amount')
        ->assertSee(__('More than due: record it anyway'))
        ->set('payment.allow_excess', true)
        ->call('pay')
        ->assertHasErrors('payment.note');

    expect(StatutoryPayment::query()->count())->toBe(0);

    $page->set('payment.amount', '3600')->set('payment.allow_excess', false)->set('payment.note', '')
        ->call('pay')
        ->assertHasNoErrors()
        ->assertSet('payingKind', null)
        ->assertSee('TRRN-1')
        ->assertSee(__('Settled'));

    expect(app(StatutoryService::class)->dues(2026, 10)['PF']['balance'])->toBe('0.00');
});

it('validates the side panel before calling the service', function () {
    paidOctober();

    Livewire::test(StatutoryDues::class)
        ->call('startPay', 'PF')
        ->set('payment.amount', 'abc')
        ->set('payment.ledger_id', '')
        ->set('payment.paid_on', '')
        ->call('pay')
        ->assertHasErrors(['payment.amount', 'payment.ledger_id', 'payment.paid_on'])
        ->set('payment.amount', '100')
        ->set('payment.ledger_id', (string) $this->bank)
        ->set('payment.paid_on', '2026-12-01')
        ->call('pay')
        ->assertHasErrors('payment.paid_on');

    expect(StatutoryPayment::query()->count())->toBe(0);
});

it('reverses a deposit with a reason, in the app’s own dialog', function () {
    paidOctober();
    $paid = app(StatutoryService::class)->pay('PF', 2026, 10, '3600', $this->bank, '2026-11-05', 'CH-9');

    Livewire::test(StatutoryDues::class)
        ->call('askReverse', $paid->id)
        ->assertSee(__('Reverse deposit'))
        ->call('reverse')
        ->assertHasErrors('reason')
        ->set('reason', 'Recorded twice')
        ->call('reverse')
        ->assertSet('reversingId', null)
        ->assertSee(__('Reversed'))
        ->assertSee('Recorded twice');

    expect($paid->fresh()->status)->toBe(StatutoryPayment::STATUS_REVERSED);
});

it('shows a viewer the dues but no money buttons, refuses their actions, and keeps a teacher out', function () {
    paidOctober();
    $paid = app(StatutoryService::class)->pay('TDS', 2026, 10, '0.01', $this->bank, '2026-11-05', null, 'Test', true);

    // An accountant holds payroll.pay by default; this one has it taken away.
    $viewer = $this->payrollUser('accountant');
    DB::table('user_abilities')->insert(['user_id' => $viewer->id, 'ability' => 'payroll.pay', 'granted' => false, 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();
    $this->actingAs($viewer);

    Livewire::test(StatutoryDues::class)
        ->assertSee('3,600.00')
        ->assertDontSee(__('Record deposit'))
        ->assertDontSeeHtml('askReverse')
        ->call('startPay', 'PF')
        ->assertForbidden();

    Livewire::test(StatutoryDues::class)->call('askReverse', $paid->id)->assertForbidden();

    $this->actingAs($this->payrollUser('teacher'));
    Livewire::test(StatutoryDues::class)->assertForbidden();
    $this->get(route('payroll.statutory'))->assertForbidden();
});

it('switches returns and downloads the Excel and the ECR file', function () {
    paidOctober();

    $page = Livewire::test(StatutoryDues::class)
        ->call('showReport', 'ESI')
        ->assertSet('report', 'ESI')
        ->assertSee(__('Nothing to report'))
        ->call('showReport', 'NOPE')
        ->assertSet('report', 'PF');

    $page->call('download', 'PF')->assertFileDownloaded('pf-2026-10.xlsx');
    $page->call('downloadEcr')->assertFileDownloaded('ecr-2026-10.txt', "100200300400#~#ASHA RAO#~#31000#~#15000#~#15000#~#15000#~#1800#~#1250#~#550#~#0#~#0\n");
});

it('renders the page over HTTP for the admin', function () {
    paidOctober();

    $this->get(route('payroll.statutory', ['month' => '2026-10', 'report' => 'TDS']))
        ->assertOk()
        ->assertSee(__('PF, ESI, PT and TDS'))
        ->assertSee(__('Returns for :month', ['month' => 'October 2026']));
});
