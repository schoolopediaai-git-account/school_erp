<?php

use App\Livewire\Payroll\PayrollReports;
use App\Livewire\Payroll\SalarySetup;
use App\Livewire\Payroll\StatutoryDues;
use App\Models\Payroll\SalaryComponent;
use App\Models\Payroll\SalaryComponentBase;
use App\Models\Role;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\SalarySetupService;
use App\Services\Payroll\StatutoryService;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| "Show me how" on Payroll's PF, ESI, PT and TDS, Payroll reports and Salary
| setup: every page hands its view a walk-through, shows the button, and
| every balloon points at something that is really on the page. Salary setup
| has a walk-through per tab (Staff salaries, Payroll settings) and per step
| of its Advanced tab.
|
| A step may point at something only some states show (the guide skips it
| when it is not there). Each test names those it leaves out, and another
| test opens the state that shows them where that is easy.
*/

uses(SetsUpPayroll::class);

if (! function_exists('guideTargetsOnPage')) {
    /**
     * Assert the page has a walk-through with the given id, the "Show me how"
     * button, and every step's `data-guide` target in its HTML - except the
     * ones listed as shown only in another state.
     *
     * @param  list<string>  $conditional
     * @param  ?list<array{target?: string, title: string, body: string}>  $guide  the page's own when null
     * @return list<string> the targets the guide names
     */
    function guideTargetsOnPage(Testable $page, string $id, array $conditional = [], ?array $guide = null): array
    {
        $guide ??= $page->viewData('guide');

        expect($guide)->toBeArray()->not->toBeEmpty()
            ->and(count($guide))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(10);

        $page->assertSee('Show me how')->assertSeeHtml('guide:'.$id);

        $targets = [];

        foreach ($guide as $step) {
            expect($step['title'] ?? '')->not->toBe('')
                ->and($step['body'] ?? '')->not->toBe('');

            if (! isset($step['target'])) {
                continue;
            }

            expect(preg_match('/\[data-guide="([^"]+)"\]/', $step['target'], $m))->toBe(1);
            $targets[] = $m[1];

            if (! in_array($m[1], $conditional, true)) {
                $page->assertSeeHtml('data-guide="'.$m[1].'"');
            }
        }

        // The first balloon is about the page, or at something always there.
        expect($guide[0]['target'] ?? null)->not->toBeIn(array_map(fn ($t) => '[data-guide="'.$t.'"]', $conditional));

        return $targets;
    }
}

/** A user holding a role, with one ability taken away. */
function payrollGuideUserWithout(string $role, string $ability): User
{
    $user = User::factory()->create(['role_id' => Role::query()->where('code', $role)->value('id')]);
    DB::table('user_abilities')->insert(['user_id' => $user->id, 'ability' => $ability, 'granted' => false, 'created_at' => now(), 'updated_at' => now()]);
    app(RoleAbilities::class)->forget();

    return $user;
}

// ------------------------------------------------------ PF, ESI, PT and TDS

describe('PF, ESI, PT and TDS', function () {
    beforeEach(function () {
        $this->travelTo(Carbon::parse('2026-11-10 10:00'));
        $this->setUpPayroll();

        $chart = app(ChartOfAccountsService::class);
        $chart->forget();
        $chart->install();
        $this->bank = $chart->ledgerId('bank');

        $asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'pf_uan' => '100200300400']);
        $this->salaryFor($asha, ['BASIC' => '31000'], ['pf_applicable' => true]);

        $this->paySheet = function (int $month): void {
            $runs = app(PayrollRunService::class);
            $runs->pay($runs->approve($runs->generate(2026, $month)), $this->bank, '2026-11-01');
        };
    });

    it('walks through a month with nothing paid yet', function () {
        // No sheet: no other months, no deposits to reverse, no return to download.
        $page = Livewire::test(StatutoryDues::class);

        // Nothing to download, so Download - and the ECR file - is not a step.
        expect(guideTargetsOnPage($page, 'payroll-statutory', conditional: ['statutory-other', 'statutory-reverse']))
            ->toBe(['statutory-month', 'statutory-dues', 'statutory-deposit', 'statutory-other', 'statutory-deposits', 'statutory-reverse', 'statutory-returns']);
        $page->assertDontSee('Download ECR file');
    });

    it('points at every step once a month is paid, deposited and another is open', function () {
        ($this->paySheet)(9);
        ($this->paySheet)(10);
        app(StatutoryService::class)->pay('PF', 2026, 10, '3600', $this->bank, '2026-11-05', 'TRRN-1', null);

        $page = Livewire::test(StatutoryDues::class)->assertSet('month', '2026-10');

        guideTargetsOnPage($page, 'payroll-statutory');
        // Only the first card's button and the first deposit carry the marker.
        expect(substr_count($page->html(), 'data-guide="statutory-deposit"'))->toBe(1);
    });

    it('does not tell somebody who cannot pay about deposits', function () {
        ($this->paySheet)(10);
        app(StatutoryService::class)->pay('PF', 2026, 10, '3600', $this->bank, '2026-11-05', 'TRRN-1', null);
        $this->actingAs(payrollGuideUserWithout('accountant', 'payroll.pay'));

        $page = Livewire::test(StatutoryDues::class);

        expect(guideTargetsOnPage($page, 'payroll-statutory', conditional: ['statutory-other']))
            ->toBe(['statutory-month', 'statutory-dues', 'statutory-other', 'statutory-deposits', 'statutory-returns', 'statutory-download']);
        $page->assertDontSeeHtml('data-guide="statutory-deposit"')->assertDontSeeHtml('data-guide="statutory-reverse"');
    });
});

// ---------------------------------------------------------- payroll reports

describe('Payroll reports', function () {
    beforeEach(function () {
        $this->travelTo(Carbon::parse('2026-11-03 10:00'));
        $this->setUpPayroll();

        $chart = app(ChartOfAccountsService::class);
        $chart->forget();
        $chart->install();
        $this->bank = $chart->ledgerId('bank');

        $bank = ['bank_code' => 'SBI', 'bank_ifsc' => 'SBIN0001234'];
        $asha = $this->payrollStaff(['first_name' => 'Asha', 'last_name' => 'Rao', 'bank_account_no' => '001234567890', ...$bank]);
        $this->salaryFor($asha, ['BASIC' => '30000'], ['pf_applicable' => true]);
    });

    it('points at the page itself before any sheet is approved', function () {
        $page = Livewire::test(PayrollReports::class);

        expect(guideTargetsOnPage($page, 'payroll-reports', conditional: ['report-tabs', 'report-filter', 'report-body', 'report-month-by-month', 'report-download', 'report-neft']))
            ->toBe(['reports', 'report-tabs', 'report-filter', 'report-body', 'report-month-by-month', 'report-download', 'report-neft']);
    });

    it('walks through each tab once a month is approved', function () {
        $runs = app(PayrollRunService::class);
        $runs->approve($runs->generate(2026, 10));

        $page = Livewire::test(PayrollReports::class);
        guideTargetsOnPage($page, 'payroll-reports', conditional: ['report-month-by-month', 'report-neft']);

        $page->call('showTab', 'annual');
        guideTargetsOnPage($page, 'payroll-reports', conditional: ['report-neft']);

        $page->call('showTab', 'bank');
        guideTargetsOnPage($page, 'payroll-reports', conditional: ['report-month-by-month']);
    });

    it('leaves the NEFT file out for somebody who does not pay salaries', function () {
        $runs = app(PayrollRunService::class);
        $runs->approve($runs->generate(2026, 10));

        $viewer = User::factory()->create(['role_id' => Role::query()->where('code', 'teacher')->value('id')]);
        UserAbility::create(['user_id' => $viewer->id, 'ability' => 'payroll.view', 'granted' => true]);
        app(RoleAbilities::class)->forget();
        $this->actingAs($viewer);

        $page = Livewire::withQueryParams(['tab' => 'bank'])->test(PayrollReports::class);

        expect(guideTargetsOnPage($page, 'payroll-reports', conditional: ['report-month-by-month']))
            ->toBe(['reports', 'report-tabs', 'report-filter', 'report-body', 'report-month-by-month', 'report-download']);
        $page->assertDontSeeHtml('data-guide="report-neft"');
    });
});

// ------------------------------------------------------------- salary setup

describe('Salary setup', function () {
    beforeEach(function () {
        $this->travelTo(Carbon::parse('2026-10-06 10:00'));
        $this->setUpPayroll();
        $this->setup = app(SalarySetupService::class);
    });

    it('opens on the staff salaries and walks through them', function () {
        // The gross-salary banner needs a gross on a staff record with no
        // salary here; a row's box and Edit need somebody on the staff.
        $page = Livewire::test(SalarySetup::class)->assertSet('tab', 'staff');

        expect(guideTargetsOnPage($page, 'payroll-setup-staff', conditional: ['start-from-gross', 'monthly-salary', 'edit-salary']))
            ->toBe(['setup-tabs', 'start-from-gross', 'salary-filters', 'monthly-salary', 'edit-salary', 'open-raise']);
    });

    it('points at the banner, the monthly box and Edit once there is staff', function () {
        $this->payrollStaff(['first_name' => 'Kiran', 'gross_salary' => '24000']);

        guideTargetsOnPage(Livewire::test(SalarySetup::class), 'payroll-setup-staff');
    });

    it('walks through the components under Advanced', function () {
        // "Add the usual components" shows on an empty list only.
        $page = Livewire::test(SalarySetup::class)->call('showTab', 'advanced');

        expect(guideTargetsOnPage($page, 'payroll-setup-1', conditional: ['seed-defaults']))
            ->toBe(['setup-tabs', 'setup-steps', 'components', 'seed-defaults', 'edit-component', 'new-component', 'next-step']);
    });

    it('points at "Add the usual components" when there is nothing yet', function () {
        SalaryComponentBase::query()->delete();
        SalaryComponent::query()->delete();

        $page = Livewire::test(SalarySetup::class)->call('showTab', 'advanced');

        guideTargetsOnPage($page, 'payroll-setup-1', conditional: ['edit-component', 'new-component']);
    });

    it('walks through the templates', function () {
        // Edit needs a template; "Add a template" shows either way.
        $page = Livewire::test(SalarySetup::class)->call('goToStep', 2);

        expect(guideTargetsOnPage($page, 'payroll-setup-2', conditional: ['edit-template']))
            ->toBe(['setup-steps', 'templates', 'new-template', 'edit-template', 'setup-tabs']);

        $this->setup->saveTemplate(['name' => 'Clerk', 'lines' => [$this->payComponent('BASIC')->id => '15000']]);
        guideTargetsOnPage(Livewire::test(SalarySetup::class)->call('goToStep', 2), 'payroll-setup-2');
    });

    it('walks through the payroll settings', function () {
        $page = Livewire::test(SalarySetup::class)->call('showTab', 'settings');

        expect(guideTargetsOnPage($page, 'payroll-setup-settings'))
            ->toBe(['setup-tabs', 'settings-from', 'settings-days', 'settings-cut', 'settings-rates', 'save-settings']);
    });
});
