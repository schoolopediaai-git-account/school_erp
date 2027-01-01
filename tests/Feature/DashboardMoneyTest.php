<?php

use App\Livewire\Dashboard;
use App\Livewire\Settings\Permissions;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Models\UserAbility;
use App\Services\Accounts\AccountReportService;
use App\Services\Accounts\DashboardMoneyService;
use App\Services\Accounts\VendorService;
use App\Services\AttendanceService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Dashboard\DashboardCompany;
use App\Support\Dashboard\DashboardSections;
use App\Support\Fees\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "Collection and expenses" on the dashboard and the app's home, a card at a
| time; the fee panel and receipts read from the school's own records; and
| every card of the dashboard a permission of its own.
|
| Every income and expense figure must be the Income & Expenditure report's
| own (closing journals left out), and "fee collected" the report's lines
| for the fee income ledgers - which the fee receipts credit, net of
| cancellations.
|
| Friday 2 October 2026.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $feeLedger = app(FeeLedgerService::class);
    $this->counter = app(FeeCollectionService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Yashvi', 'last_name' => 'Lalwani', 'category_code' => 'GEN',
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $this->five->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
    ]);
    $feeLedger->raiseDemands($feeLedger->assign($this->student, $version), '2026-04-01');

    $this->reports = app(AccountReportService::class);
    $this->money = app(DashboardMoneyService::class);

    // The books for the tests below: fees through the counter, the rest by hand.
    $this->postTheMonth = function () {
        $id = fn (string $key) => $this->ledger($key)->id;

        // Earlier months, for the chart.
        $this->posting->income($id('donation'), '4000', $id('bank'), '2026-06-10', 'Donation');
        $this->posting->expense($id('salary_teaching'), '9000', $id('bank'), '2026-08-31', 'August salary');

        // This month: a fee receipt yesterday, two today, one of them cancelled.
        $this->travelTo(Carbon::parse('2026-10-01 11:00:00'));
        $this->counter->collect($this->student, 6000, ['mode_code' => 'CASH']);
        $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
        $this->counter->collect($this->student, 5000, ['mode_code' => 'UPI']);
        $wrong = $this->counter->collect($this->student, 700, ['mode_code' => 'CASH']);
        $this->counter->cancel($wrong, 'Wrong student');

        $this->posting->income($id('scrap_sale'), '1200', $id('cash'), '2026-10-02', 'Old desks');
        $this->posting->expense($id('electricity'), '3500', $id('bank'), '2026-10-01', 'September bill');
        $this->posting->expense($id('diesel'), '800', $id('cash'), '2026-10-02', 'Bus diesel');
    };
});

/** The fee income ledgers' lines of an I&E report, added up. */
function feeLinesOf(array $report): string
{
    $fee = '0.00';
    foreach ($report['income']['groups'] as $group) {
        foreach ($group['ledgers'] as $ledger) {
            $key = (string) test()->reports->ledgerInfo($ledger['id'])['system_key'];
            if (str_starts_with($key, 'fee_head:') || $key === 'rte_fee_income') {
                $fee = bcadd($fee, $ledger['amount'], 2);
            }
        }
    }

    return $fee;
}

function moneyUser(string $role): User
{
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
}

function moneyHtml(User $user): string
{
    app(RoleAbilities::class)->forget();

    return Livewire::actingAs($user)->test(Dashboard::class)->html();
}

function cardShown(string $html, string $section): bool
{
    return str_contains($html, 'data-section="'.$section.'"');
}

// ------------------------------------------------------------ the figures

it('reads every figure exactly as the Income & Expenditure report does', function () {
    ($this->postTheMonth)();

    $m = $this->money->summary(DashboardMoneyService::PARTS, CarbonImmutable::parse('2026-10-02'));
    $today = $this->reports->incomeExpenditure('2026-10-02', '2026-10-02');
    $month = $this->reports->incomeExpenditure('2026-10-01', '2026-10-02');

    expect($m['fee_today'])->toBe(feeLinesOf($today))
        ->and($m['fee_month'])->toBe(feeLinesOf($month))
        ->and(bcadd($m['fee_month'], $m['other_income_month'], 2))->toBe($month['income']['total'])
        ->and($m['income_month'])->toBe($month['income']['total'])
        ->and($m['expense_month'])->toBe($month['expense']['total'])
        ->and($m['surplus_month'])->toBe($month['surplus'])
        ->and($m['expense_month'])->toBe('4300.00')
        ->and($m['month'])->toBe('October 2026')
        ->and($m['empty'])->toBeFalse();

    // Six months, May to October, each the report's own totals.
    expect(array_column($m['trend'], 'month'))->toBe(['2026-05', '2026-06', '2026-07', '2026-08', '2026-09', '2026-10']);
    foreach ($m['trend'] as $row) {
        $from = $row['month'].'-01';
        $to = $row['month'] === '2026-10' ? '2026-10-02' : CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        $ie = $this->reports->incomeExpenditure($from, $to);
        expect($row['income'])->toBe($ie['income']['total'])->and($row['expense'])->toBe($ie['expense']['total']);
    }
    expect($m['trend'][1]['income'])->toBe('4000.00')->and($m['trend'][3]['expense'])->toBe('9000.00');

    // The month read on its own (no chart) is the same month.
    $alone = $this->money->summary([DashboardMoneyService::MONTH], CarbonImmutable::parse('2026-10-02'));
    expect($alone['fee_month'])->toBe($m['fee_month'])->and($alone['trend'])->toBeNull()->and($alone['fee_today'])->toBeNull();
});

it('counts fee collected net of a cancelled receipt, and equal to what the receipts cleared', function () {
    ($this->postTheMonth)();

    $m = $this->money->summary([DashboardMoneyService::TODAY, DashboardMoneyService::MONTH], CarbonImmutable::parse('2026-10-02'));

    // The fee side: issued receipts, fine excluded (a fine goes to
    // late_fine, other income). The cancelled one counts nowhere.
    $cleared = fn (string $from, string $to) => number_format((float) FeeReceipt::query()->issued()
        ->whereBetween('receipt_date', [$from, $to])->get()->sum(fn (FeeReceipt $r) => $r->principalAmount()), 2, '.', '');

    expect($m['fee_today'])->toBe($cleared('2026-10-02', '2026-10-02'))
        ->and($m['fee_month'])->toBe($cleared('2026-10-01', '2026-10-02'))
        ->and((float) $m['fee_today'])->toBeGreaterThan(0.0);
});

it('reads cash and bank now, and what waits on the books', function () {
    ($this->postTheMonth)();
    $id = fn (string $key) => $this->ledger($key)->id;

    $vendors = app(VendorService::class);
    $sharma = $vendors->createVendor(['name' => 'Sharma Stationers']);
    $vendors->recordBill($sharma->id, ['bill_no' => 'B-1', 'bill_date' => '2026-08-01', 'lines' => [['ledger_id' => $id('stationery'), 'amount' => '6000']]]);
    $vendors->recordBill($sharma->id, ['bill_no' => 'B-2', 'bill_date' => '2026-09-25', 'lines' => [['ledger_id' => $id('stationery'), 'amount' => '1500']]]);

    $m = $this->money->summary(DashboardMoneyService::PARTS, CarbonImmutable::parse('2026-10-02'));

    expect($m['cash'])->toBe($this->balances->balance($id('cash')))
        ->and($m['bank'])->toBe($this->balances->balance($id('bank')))
        ->and($m['cash_bank'])->toBe(bcadd($m['cash'], $m['bank'], 2))
        ->and($m['pending'])->toBe(0)
        ->and($m['vendors'])->toBe(['due' => '7500.00', 'overdue' => '6000.00']);

    // Asked for nothing extra: neither is worked out.
    $plain = $this->money->summary([DashboardMoneyService::MONEY], CarbonImmutable::parse('2026-10-02'));
    expect($plain['pending'])->toBeNull()->and($plain['vendors'])->toBeNull()->and($plain['fee_month'])->toBeNull();
});

it('reads empty books as zeros, not an error', function () {
    $m = $this->money->summary(DashboardMoneyService::PARTS, CarbonImmutable::parse('2026-10-02'));

    expect($m['empty'])->toBeTrue()
        ->and($m['fee_today'])->toBe('0.00')
        ->and($m['income_month'])->toBe('0.00')
        ->and($m['cash_bank'])->toBe('0.00')
        ->and($m['trend'])->toHaveCount(6)
        ->and($m['vendors'])->toBe(['due' => '0.00', 'overdue' => '0.00']);

    $html = moneyHtml(moneyUser('admin'));
    expect(cardShown($html, 'dashboard.money-fee-today'))->toBeTrue()
        ->and($html)->toContain('Nothing is in the books yet.')
        ->toContain('Nothing posted in these six months yet.');
});

// ------------------------------------------------------------- the screen

it('shows the admin every money card with the pages behind them', function () {
    ($this->postTheMonth)();
    $m = $this->money->summary(DashboardMoneyService::PARTS, CarbonImmutable::parse('2026-10-02'));

    $html = moneyHtml(moneyUser('admin'));

    foreach (DashboardSections::MONEY as $card) {
        expect(cardShown($html, $card))->toBeTrue($card.' should show');
    }

    expect($html)->toContain('Collection and expenses')
        ->toContain(e(Money::rupees((float) $m['fee_today'], false)))
        ->toContain(e(Money::rupees((float) $m['expense_month'], false)))
        ->toContain(e(Money::rupees((float) $m['cash_bank'], false)))
        ->toContain(e(route('accounts.daybook', ['from' => '2026-10-02', 'to' => '2026-10-02'])))
        ->toContain(e(route('accounts.reports', ['report' => 'income', 'from' => '2026-10-01', 'to' => '2026-10-02'])))
        ->toContain('href="'.route('accounts.gateway').'"')
        ->toContain('Income and expense, last six months')
        ->toContain('Vouchers waiting for approval')
        ->toContain('Vendor bills to pay');
});

it('shows the accountant only the finance cards', function () {
    ($this->postTheMonth)();

    $html = moneyHtml(moneyUser('accountant'));

    foreach (['dashboard.welcome', 'dashboard.fees', 'dashboard.receipts', ...DashboardSections::MONEY,
        'dashboard.notices', 'dashboard.events', 'dashboard.todos'] as $section) {
        expect(cardShown($html, $section))->toBeTrue($section.' should show');
    }

    foreach ([...DashboardSections::FIGURES, 'dashboard.attendance-chart', 'dashboard.to-mark', 'dashboard.admissions'] as $section) {
        expect(cardShown($html, $section))->toBeFalse($section.' should not show');
    }

    expect($html)->not->toContain('Attendance still to mark')
        ->not->toContain('Students enrolled')
        ->not->toContain('Recent admissions');
});

it('keeps the money cards off a teacher and an auditor by default, and never works them out', function () {
    ($this->postTheMonth)();

    $this->mock(DashboardMoneyService::class, fn ($mock) => $mock->shouldNotReceive('summary'));

    foreach (['teacher', 'auditor'] as $role) {
        $html = moneyHtml(moneyUser($role));
        expect($html)->not->toContain('Collection and expenses');
        foreach (DashboardSections::MONEY as $card) {
            expect(cardShown($html, $card))->toBeFalse($role.' '.$card);
        }
    }

    $teacher = moneyUser('teacher');
    Sanctum::actingAs($teacher, Abilities::for($teacher));
    expect($this->getJson('/api/v1/dashboard')->assertOk()->json('data'))->not->toHaveKey('money');
});

it('hides just the card unticked on Permissions, and does not read it', function () {
    ($this->postTheMonth)();
    $admin = moneyUser('admin');
    $role = Role::where('code', 'admin')->firstOrFail();

    // Unticked on the Permissions screen itself, as the office would.
    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', $role->id)
        ->call('toggle', 'dashboard.money-chart');
    app(RoleAbilities::class)->forget();

    expect(Abilities::allows($admin, 'dashboard.money-chart'))->toBeFalse();

    DB::enableQueryLog();
    $html = moneyHtml($admin);
    $months = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'voucher_lines') && in_array('2026-05-01', $q['bindings'], true));

    expect(cardShown($html, 'dashboard.money-chart'))->toBeFalse()
        ->and($html)->not->toContain('Income and expense, last six months')
        ->and(cardShown($html, 'dashboard.money-fee-month'))->toBeTrue()
        ->and(cardShown($html, 'dashboard.money-vendors'))->toBeTrue()
        // May is read only by the chart: with the chart off, never.
        ->and($months)->toBeEmpty();

    // One figure tile off, for one person: the others stay.
    UserAbility::create(['user_id' => $admin->id, 'ability' => 'dashboard.figure-staff-attendance', 'granted' => false]);
    $this->mock(AttendanceService::class, function ($mock) {
        $mock->shouldReceive('daySheet')->andReturn(collect());
        $mock->shouldReceive('closedReason')->andReturn(null);
        $mock->shouldReceive('pickerHolidays')->andReturn([]);
        $mock->shouldReceive('schoolDailyTotals')->andReturn([]);
        $mock->shouldNotReceive('staffDailyTotals');
    });
    $html = moneyHtml($admin);

    expect(cardShown($html, 'dashboard.figure-staff-attendance'))->toBeFalse()
        ->and(cardShown($html, 'dashboard.figure-attendance'))->toBeTrue()
        ->and(cardShown($html, 'dashboard.figure-students'))->toBeTrue();
});

it('shows a ticked finance card on its tick alone, its links only with the page', function () {
    ($this->postTheMonth)();
    $teacher = moneyUser('teacher');
    $role = Role::where('code', 'teacher')->firstOrFail();
    app(PermissionService::class)->setMany($role, DashboardSections::MONEY, true);

    // Cards ticked, no accounts or payroll page: every card, no link.
    $html = moneyHtml($teacher);
    foreach (DashboardSections::MONEY as $card) {
        expect(cardShown($html, $card))->toBeTrue($card);
    }
    expect($html)->not->toContain(route('accounts.vendors'))
        ->not->toContain(route('accounts.gateway'))
        ->not->toContain(route('payroll.index'));

    // The app reads the same cards.
    Sanctum::actingAs($teacher, Abilities::for($teacher));
    expect($this->getJson('/api/v1/dashboard')->assertOk()->json('data.money'))
        ->toHaveKeys(['fee_today', 'fee_month', 'cash_bank', 'trend', 'pending', 'vendors']);
});

it('gives one person the finance cards on Login access, not the rest of their role', function () {
    ($this->postTheMonth)();
    $one = moneyUser('teacher');
    $other = moneyUser('teacher');
    UserAbility::create(['user_id' => $one->id, 'ability' => 'dashboard.money-fee-today', 'granted' => true]);

    expect(cardShown(moneyHtml($one), 'dashboard.money-fee-today'))->toBeTrue()
        ->and(cardShown(moneyHtml($other), 'dashboard.money-fee-today'))->toBeFalse();
});

it('shows the director and the principal every finance card by default, web and app', function () {
    ($this->postTheMonth)();

    foreach (['director', 'principal'] as $code) {
        $user = moneyUser($code);
        $html = moneyHtml($user);
        foreach (DashboardSections::MONEY as $card) {
            expect(cardShown($html, $card))->toBeTrue($code.' '.$card);
        }

        // A phone signed in before the cards were given: read as the person is now.
        Sanctum::actingAs($user, ['dashboard.view', 'dashboard.welcome']);
        expect($this->getJson('/api/v1/dashboard')->assertOk()->json('data.money'))
            ->toHaveKeys(['fee_today', 'fee_month', 'other_income_month', 'expense_month', 'surplus_month', 'cash_bank']);
    }
});

// ------------------------------------------------- fee panel and receipts

it('fills the fee panel and the receipts from the fee records', function () {
    ($this->postTheMonth)();

    $html = moneyHtml(moneyUser('admin'));
    $latest = FeeReceipt::query()->issued()->orderByDesc('id')->firstOrFail();
    $cancelled = FeeReceipt::query()->where('status', FeeReceipt::CANCELLED)->firstOrFail();

    expect($html)->toContain('Fee collection, this session')
        ->toContain('of ₹40,000 billed')
        ->not->toContain('₹18.4 lakh')
        ->not->toContain('RCP/26/01842')
        ->toContain('Latest fee receipts')
        ->toContain($latest->receipt_no)
        ->not->toContain('>'.$cancelled->receipt_no.'<')
        ->toContain('Yashvi')
        ->toContain('V / A')
        ->toContain('₹5,000');
});

it('reads the receipts with everything eager-loaded', function () {
    foreach (range(1, 4) as $i) {
        $this->counter->collect($this->student, 1000, ['mode_code' => 'CASH']);
    }

    $receipts = app(FeeReportService::class)->latestReceipts(5);
    DB::enableQueryLog();
    $receipts->each(fn (FeeReceipt $r) => [$r->student->currentEnrollment?->schoolClass?->code, $r->student->currentEnrollment?->section?->name, $r->mode?->name]);

    expect($receipts)->toHaveCount(4)->and(DB::getQueryLog())->toBe([]);
});

it('says so plainly when no receipt has been made yet', function () {
    expect(moneyHtml(moneyUser('admin')))->toContain('No fee receipt yet this session.');
});

// --------------------------------------------------------------- the API

it('sends the money block to the app, a card at a time', function () {
    ($this->postTheMonth)();
    $m = $this->money->summary(DashboardMoneyService::PARTS, CarbonImmutable::parse('2026-10-02'));

    $admin = moneyUser('admin');
    Sanctum::actingAs($admin, Abilities::for($admin));
    $block = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.money');

    expect($block)->toHaveKeys(['as_of', 'month', 'empty', 'fee_today', 'fee_month', 'other_income_month', 'income_month',
        'expense_month', 'surplus_month', 'cash', 'bank', 'cash_bank', 'trend', 'pending', 'vendors'])
        ->and($block['fee_today'])->toBe($m['fee_today'])
        ->and($block['surplus_month'])->toBe($m['surplus_month'])
        ->and($block['trend'])->toHaveCount(6)
        ->and($block['trend'][5])->toHaveKeys(['month', 'label', 'income', 'expense']);

    // Two cards on the token, and only their fields come.
    Sanctum::actingAs($admin, ['dashboard.view', 'accounts.view', 'dashboard.money-fee-today', 'dashboard.money-cash-bank']);
    $block = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.money');
    expect(array_keys($block))->toEqualCanonicalizing(['as_of', 'month', 'empty', 'fee_today', 'cash', 'bank', 'cash_bank', 'company', 'companies']);

    // A card held with no accounts page on the token: the card alone is
    // enough since 2026-12-23.
    Sanctum::actingAs($admin, ['dashboard.view', 'dashboard.money-fee-today', 'dashboard.welcome']);
    expect(array_keys($this->getJson('/api/v1/dashboard')->assertOk()->json('data.money')))->toContain('fee_today')->not->toContain('cash_bank');
});

it('keeps an app token from before the split showing its figures', function () {
    $teacher = moneyUser('teacher');
    Sanctum::actingAs($teacher, ['dashboard.view', 'students.view', 'attendance.mark', 'dashboard.welcome', 'dashboard.figures']);
    $home = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');

    expect($home)->toHaveKeys(['roll', 'attendance'])
        ->and($home['sections'])->toContain('dashboard.figures', 'dashboard.figure-students');
});

// ------------------------------------------------- permissions and migration

it('lists every card on the Permissions screen', function () {
    $group = collect(Abilities::catalogue())->filter(fn ($rows, $heading) => str_starts_with($heading, 'Dashboard ·'))->flatten(1)->all();

    expect(collect(array_column($group, 'ability'))->sort()->values()->all())->toBe(collect(DashboardSections::abilities())->sort()->values()->all())
        ->toContain(...DashboardSections::FIGURES, ...DashboardSections::MONEY)
        ->not->toContain('dashboard.figures')
        ->and(collect($group)->every(fn (array $row) => $row['label'] !== '' && $row['hint'] !== ''))->toBeTrue();

    Livewire::actingAs($this->admin)->test(Permissions::class)
        ->set('roleId', Role::where('code', 'accountant')->value('id'))
        ->assertSee('collection and expenses')->assertSee('Collection of the day')
        ->assertSee('key figures')->assertSee('Staff attendance');
});

it('maps the old figures to every figure card, and gives the accountant the money', function () {
    $teacher = Role::where('code', 'teacher')->firstOrFail();
    $accountant = Role::where('code', 'accountant')->firstOrFail();
    $parent = Role::where('code', 'parent')->firstOrFail();
    $person = moneyUser('clerk');

    foreach ([$teacher, $accountant, $parent] as $role) {
        $role->forceFill(['abilities_configured_at' => now()])->save();
        foreach (['dashboard.welcome', 'dashboard.figures', 'dashboard.attendance-chart', 'dashboard.admissions', 'dashboard.notices'] as $ability) {
            RoleAbility::create(['role_id' => $role->id, 'ability' => $ability]);
        }
    }
    UserAbility::create(['user_id' => $person->id, 'ability' => 'dashboard.figures', 'granted' => false]);

    $migration = require database_path('migrations/2026_10_03_200000_split_dashboard_cards.php');
    $migration->up();
    $migration->up();
    // "This month's salary" joined the finance cards on 2026-10-06.
    $salary = require database_path('migrations/2026_10_06_420000_grant_payroll_dashboard_card.php');
    $salary->up();
    $salary->up();
    // "Waive off approvals" joined the accountant's cards on 2026-12-23.
    $relief = require database_path('migrations/2026_12_23_100000_grant_finance_and_relief_dashboard_cards.php');
    $relief->up();
    $relief->up();

    $of = fn (Role $role) => RoleAbility::where('role_id', $role->id)->where('ability', 'like', 'dashboard.%')->pluck('ability')->all();

    expect($of($teacher))->toEqualCanonicalizing(['dashboard.welcome', ...DashboardSections::FIGURES, 'dashboard.attendance-chart', 'dashboard.admissions', 'dashboard.notices'])
        ->and($of($parent))->toContain(...DashboardSections::FIGURES)->not->toContain(...DashboardSections::MONEY)
        ->and($of($accountant))->toEqualCanonicalizing(DashboardSections::ACCOUNTANT)
        ->and(RoleAbility::where('ability', 'dashboard.figures')->count())->toBe(0)
        ->and(UserAbility::where('user_id', $person->id)->where('ability', 'like', 'dashboard.figure-%')->where('granted', false)->count())->toBe(4)
        ->and(UserAbility::where('ability', 'dashboard.figures')->count())->toBe(0);

    // The shipped defaults say the same.
    expect(collect(Abilities::defaults('accountant'))->filter(fn ($a) => in_array($a, DashboardSections::abilities(), true))->values()->all())
        ->toEqualCanonicalizing(DashboardSections::ACCOUNTANT)
        ->and(Abilities::defaults('principal'))->toContain(...DashboardSections::MONEY)
        ->and(Abilities::defaults('teacher'))->not->toContain('dashboard.money-fee-today');
});

it('lists only the receipts of the session picked in the top bar', function () {
    $this->counter->collect($this->student, 1000, ['mode_code' => 'CASH']);

    $admin = moneyUser('admin');
    $this->actingAs($admin);
    app(SchoolContext::class)->forget();

    expect(app(FeeReportService::class)->latestReceipts(5))->toHaveCount(1)
        ->and(DashboardCompany::latestReceipts([$this->student->id], 5))->toHaveCount(1);

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2024-25',
        'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false,
    ]);
    $admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect(app(FeeReportService::class)->latestReceipts(5))->toHaveCount(0)
        ->and(DashboardCompany::latestReceipts([$this->student->id], 5))->toHaveCount(0);
});
