<?php

use App\Livewire\Fees\FeeSettingsDrawer;
use App\Livewire\Reports\FeeDefaultersReport;
use App\Livewire\Reports\FeeDuesReport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeePlan;
use App\Models\Guardian;
use App\Models\Notice;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeDefaulterRuleService;
use App\Services\FeeDuesReportService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\NoticeService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Push\Push;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/* Reports -> Fee dues report and Fee defaulters report: agree with Fee dues, a permission each. */

beforeEach(function () {
    // Two of the four quarters (20 Apr, 20 Jul) are past.
    $this->travelTo(Carbon::parse('2026-08-10 10:00:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    foreach ([[$this->five, 'JUNIOR', 40000], [$this->six, 'MIDDLE', 48000]] as [$class, $code, $yearly]) {
        $structure = $fees->saveStructure(['code' => $code, 'name' => $code, 'fee_plan_id' => $plan->id]);
        $version = $fees->draftVersion($structure, '2026-04-01');
        $fees->setLines($version, [['head_code' => 'TUI', 'amount' => $yearly]]);
        $fees->setScopes($version, [['school_class_id' => $class->id]]);
        $fees->publish($version);
    }

    $bill = function (SchoolClass $class, string $first): Student {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Sharma', 'category_code' => 'GEN']);
        Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE']);
        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->late = $bill($this->five, 'Aarav');
    $this->paid = $bill($this->six, 'Bhavya');
    // Paid the two quarters that are past: dues, but no defaulter.
    app(FeeCollectionService::class)->collect($this->paid, 24000, ['on' => '2026-04-18']);

    $this->service = app(FeeDuesReportService::class);
});

it('agrees with Fee dues on the dues, the defaulters and how late they are', function () {
    $lines = $this->service->lines([]);
    $defaulters = $this->service->defaulters($lines);
    $summary = $this->service->summary($lines, $defaulters);
    $old = app(FeeReportService::class);

    expect($summary['balance'])->toBe((float) $old->dues()->sum('balance'))
        ->and($summary['students'])->toBe(2)
        ->and($summary['late'])->toBe((float) $old->defaulters()->sum('balance'))
        ->and($summary['late'])->toBeGreaterThanOrEqual(20000.0)
        ->and($defaulters->pluck('student_id')->all())->toBe([$this->late->id])
        ->and($summary['aging'])->toBe($old->aging($old->defaulters()))
        ->and($summary['fees'] + $summary['fine'])->toBe($summary['balance'])
        ->and($summary['upcoming'] + $summary['late'])->toBe($summary['balance'])
        // The student's board on every line and defaulter (owner, 2026-12-06).
        ->and($lines->pluck('board')->filter()->count())->toBe($lines->count())
        ->and($defaulters->first())->toHaveKey('board');
});

it('narrows by due date, class and search', function () {
    expect($this->service->lines(['from' => '2026-07-01', 'to' => '2026-07-31']))->toHaveCount(1)
        ->and($this->service->lines(['class_id' => $this->six->id])->pluck('student_id')->unique()->all())->toBe([$this->paid->id])
        ->and($this->service->lines(['search' => 'Aarav'])->pluck('student_id')->unique()->all())->toBe([$this->late->id]);
});

it('shows coming fees on the dues report and only late ones on the defaulters report', function () {
    Livewire::test(FeeDuesReport::class)
        ->assertSee('Fee dues report')->assertSee('Aarav Sharma')->assertSee('Bhavya Sharma')
        ->call('pickCard', 'upcoming')->assertSet('card', 'upcoming')->assertSee('Bhavya Sharma')
        ->call('pickCard', '90+')->assertSet('card', '');

    $late = Livewire::test(FeeDefaultersReport::class)
        ->assertSee('Fee defaulters report')->assertSee('Aarav Sharma')->assertDontSee('Bhavya Sharma');
    $summary = $late->viewData('summary');

    // 20 Apr and 20 Jul are late; the other two quarters are not.
    expect($late->viewData('rows')->total())->toBe(2)
        ->and($summary['balance'])->toBe((float) app(FeeReportService::class)->defaulters()->sum('balance'))
        ->and($summary['upcoming'])->toBe(0.0);

    $late->call('pickCard', '90+');
    expect($late->viewData('totals')['balance'])->toBe($summary['aging']['90+']['total']);

    $late->call('pickCard', '0-30')->assertSee('Nothing under')->assertSee('for these filters.')
        ->call('pickCard', '0-30')->assertSet('card', '')->assertSee('Aarav Sharma')
        ->call('pickCard', 'upcoming')->assertSet('card', '')
        ->set('to', '2027-03-31')->assertDontSee('Bhavya Sharma')
        ->set('class', $this->six->id)->assertSee('Nobody is late');
});

it('narrows each list to the fee head or class clicked, leaving the cards as they are', function (string $screen) {
    $page = Livewire::test($screen);
    $summary = $page->viewData('summary');

    foreach (['head' => 'by_head', 'class' => 'by_class'] as $kind => $key) {
        foreach ($summary[$key] as $line) {
            $page->call('pickCard', $kind.':'.$line['id']);
            expect($page->viewData('totals')['balance'])->toBe($line['total'])
                ->and($page->viewData('cardLabel'))->toBe($line['name'])
                ->and($page->viewData('summary'))->toEqual($summary);
            $page->call('pickCard', $kind.':'.$line['id'])->assertSet('card', '');
        }
    }

    $page->set('card', 'head:x')->assertSet('card', '');
})->with([[FeeDuesReport::class], [FeeDefaultersReport::class]]);

it('exports each report to its own Excel file', function () {
    Livewire::test(FeeDuesReport::class)->call('export')->assertFileDownloaded('fee-dues-2026-08-10.xlsx');
    Livewire::test(FeeDefaultersReport::class)->call('export')->assertFileDownloaded('fee-defaulters-2026-08-10.xlsx');

    $file = tempnam(sys_get_temp_dir(), 'dues').'.xlsx';
    $flat = fn (string $sheet) => json_encode(iterator_to_array(Sheet::rows($file, $sheet), false), JSON_UNESCAPED_UNICODE);

    $this->service->writeWorkbook($file, []);
    expect($flat('Fee dues'))->toContain('Aarav Sharma')->toContain('Bhavya Sharma')->and($flat('Summary'))->toContain('Total dues');

    $this->service->writeWorkbook($file, [], true);
    expect($flat('Defaulters'))->toContain('Aarav Sharma')->not->toContain('Bhavya Sharma')->not->toContain('Not due yet')
        ->and($flat('Summary'))->toContain('Late amount');

    unlink($file);
});

it('opens each report with its own permission, on the menu and on Permissions', function () {
    $role = Role::where('code', 'librarian')->firstOrFail();
    $pages = ['reports.fees.dues' => '/reports/fees/dues', 'reports.fees.defaulters' => '/reports/fees/defaulters'];

    expect(collect(Abilities::catalogue())->flatten(1)->pluck('ability')->all())->toContain(...array_keys($pages));

    foreach ($pages as $url) {
        $this->actingAs(User::factory()->create(['role_id' => $role->id]))->get($url)->assertForbidden();
    }

    foreach ($pages as $ability => $url) {
        $user = User::factory()->create(['role_id' => $role->id]);
        DB::table('user_abilities')->insert(['user_id' => $user->id, 'ability' => $ability, 'granted' => true]);
        app(RoleAbilities::class)->forget();

        $this->actingAs($user)->get($url)->assertOk()->assertSee('href="'.url($url).'"', false);
        $this->get(collect($pages)->first(fn ($other) => $other !== $url))->assertForbidden();
    }

    $accountant = User::factory()->create(['role_id' => Role::where('code', 'accountant')->value('id')]);
    expect($accountant->can('reports.fees.dues'))->toBeTrue()->and($accountant->can('reports.fees.defaulters'))->toBeTrue();
});

it('sends the ticked late dues to each student’s parents, with the amounts and the typed message', function () {
    $parents = [];
    foreach (['late' => $this->late, 'paid' => $this->paid] as $key => $student) {
        $family = Family::create(['school_id' => $this->school->id, 'code' => 'F-'.$key]);
        $student->update(['family_id' => $family->id]);
        $parents[$key] = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
        Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'Parent '.$key, 'user_id' => $parents[$key]->id]);
    }
    $line = $this->service->lines([], true)->first();
    // Every login has the app on a phone; Firebase itself is not called.
    $pushed = [];
    $this->partialMock(Push::class, function ($mock) use (&$pushed) {
        $mock->shouldReceive('reaches')->andReturnTrue();
        $mock->shouldReceive('queue')->andReturnUsing(function (array $messages) use (&$pushed) {
            array_push($pushed, ...$messages);
        });
    });
    $upcoming = $this->service->lines([])->firstWhere('student_id', $this->paid->id);

    Livewire::test(FeeDefaultersReport::class)
        ->call('openNotice')->assertSet('noticeOpen', false)
        // A due that is not late, sent from the console, is left out.
        ->set('picked', [(string) $line['id'], (string) $upcoming['id']])
        ->call('openNotice')->assertSet('noticeOpen', true)->assertSee('Fees due for Aarav Sharma')
        ->set('noticeTitle', '')->call('sendNotice')->assertHasErrors('noticeTitle')
        ->set('noticeTitle', 'Pay soon')->set('noticeMessage', 'Meet the office on Monday.')
        ->call('sendNotice')->assertHasNoErrors()->assertSet('noticeOpen', false)->assertSet('picked', [])
        ->call('sendNotice');

    $notice = Notice::sole();
    expect($pushed)->toHaveCount(1)->and($pushed[0]->userId)->toBe($parents['late']->id)->and($pushed[0]->body)->toBe('Pay soon');
    $board = fn (string $who) => app(NoticeService::class)->forUser($parents[$who]->fresh(), null)->pluck('id')->all();

    expect($notice->isPublished())->toBeTrue()->and($notice->title)->toBe('Pay soon')
        ->and($notice->body)->toContain('Meet the office on Monday.', 'Tuition', Money::rupees($line['balance']), 'Total due: '.Money::rupees($line['balance']))
        ->and($notice->body)->not->toContain('Bhavya')
        ->and($board('late'))->toBe([$notice->id])->and($board('paid'))->toBe([])
        ->and($parents['late']->notifications()->count())->toBe(1)->and($parents['paid']->notifications()->count())->toBe(0);
});

it('writes one notice a student, and drops the ticks when the list changes', function () {
    $this->travelTo(Carbon::parse('2026-11-10 10:00:00'));
    $ids = $this->service->lines([], true)->pluck('id')->map(fn ($id) => (string) $id)->all();

    Livewire::test(FeeDefaultersReport::class)->set('picked', $ids)
        ->set('class', $this->five->id)->assertSet('picked', [])
        ->set('class', null)->set('picked', $ids)
        ->call('openNotice')->assertSee('have no parent login')->call('sendNotice');

    expect(Notice::count())->toBe(2);
    foreach (Notice::with('recipients')->get() as $notice) {
        expect($notice->recipients)->toHaveCount(1);
        $other = $notice->recipients[0]->student_id === $this->late->id ? 'Bhavya' : 'Aarav';
        expect($notice->body)->not->toContain($other);
    }
});

it('needs its own permission to send', function () {
    $user = User::factory()->create(['role_id' => Role::where('code', 'librarian')->value('id')]);
    DB::table('user_abilities')->insert(['user_id' => $user->id, 'ability' => 'reports.fees.defaulters', 'granted' => true]);
    app(RoleAbilities::class)->forget();
    $id = (string) $this->service->lines([], true)->first()['id'];

    Livewire::actingAs($user)->test(FeeDefaultersReport::class)->assertDontSee('Tick all on this page')
        ->set('picked', [$id])->set('noticeOpen', true)->set('noticeTitle', 'x')
        ->call('openNotice')->call('sendNotice');
    expect(Notice::count())->toBe(0);

    // The dues report has no Send notice; its ticks are for the demand slip.
    Livewire::actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]))
        ->test(FeeDuesReport::class)->assertSee('Print demand slip')->assertDontSee('Send notice');
    expect(User::factory()->create(['role_id' => Role::where('code', 'accountant')->value('id')])->can('fees.defaulters.notify'))->toBeTrue();
});

// ------------------------------------------- when a student is a defaulter

it('waits the days the school sets after the due date before a fee is defaulted', function () {
    // 10 Aug, 25 days: due 20 Jul is not defaulted yet (from 15 Aug), 20 Apr is.
    app(FeeDefaulterRuleService::class)->save(FeeDefaulterRuleService::DAYS, 25, 20);

    $late = $this->service->lines([], lateOnly: true);
    $old = app(FeeReportService::class)->defaulters();

    expect($late->pluck('due_date')->map->format('Y-m-d')->all())->toBe(['2026-04-20'])
        ->and($this->service->defaulterIds())->toBe([$this->late->id])
        ->and((float) $old->sum('balance'))->toBe((float) $this->service->defaulters($this->service->lines([]))->sum('balance'))
        ->and($old->first()['lines'])->toBe(1);

    $this->travelTo(Carbon::parse('2026-08-15 09:00'));
    expect($this->service->lines([], lateOnly: true))->toHaveCount(2);
});

it('shows a fee as defaulted only after the set day of the month it is due', function () {
    app(FeeDefaulterRuleService::class)->save(FeeDefaulterRuleService::MONTH_DAY, 0, 20);
    $due = fn () => $this->service->lines([], lateOnly: true)->pluck('due_date')->map->format('Y-m-d')->all();

    // On the 20th itself the July fee is not defaulted; from the 21st it is.
    $this->travelTo(Carbon::parse('2026-07-20 18:00'));
    expect($due())->toBe(['2026-04-20']);

    $this->travelTo(Carbon::parse('2026-07-21 09:00'));
    expect($due())->toBe(['2026-04-20', '2026-07-20']);

    // A day after the due date: the due date still comes first.
    app(FeeDefaulterRuleService::class)->save(FeeDefaulterRuleService::MONTH_DAY, 0, 10);
    $this->travelTo(Carbon::parse('2026-07-20 18:00'));
    expect($due())->toBe(['2026-04-20']);
});

it('keeps the old rule until a school saves one: the day after the due date', function () {
    $rules = app(FeeDefaulterRuleService::class);

    expect($rules->current())->toBe(['rule' => 'DAYS', 'days' => 0, 'month_day' => 20])
        ->and($rules->lateBefore()->format('Y-m-d'))->toBe('2026-08-10')
        ->and($rules->describe())->toBe('The day after the due date');
});

it('saves the defaulter setting from Fee setup -> Settings', function () {
    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSee('When a student shows as a defaulter')
        ->set('defaulterRule', FeeDefaulterRuleService::MONTH_DAY)
        ->set('defaulterMonthDay', '20')
        ->assertSee('Fees due on 10 May show on the defaulter list from 21 May.')
        ->assertSee('Not saved yet')
        ->call('saveDefaulterRule')
        ->assertHasNoErrors()
        ->assertDontSee('Not saved yet');

    expect(app(FeeDefaulterRuleService::class)->current())->toBe(['rule' => 'MONTH_DAY', 'days' => 0, 'month_day' => 20])
        ->and(app(FeeDefaulterRuleService::class)->describe())->toBe('After the 20th of the month it is due');

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSet('defaulterRule', 'MONTH_DAY')
        ->set('defaulterMonthDay', '31')
        ->call('saveDefaulterRule')
        ->assertHasErrors('defaulterMonthDay')
        ->set('defaulterRule', FeeDefaulterRuleService::DAYS)
        ->set('defaulterDays', '7')
        ->call('saveDefaulterRule')
        ->assertHasNoErrors();

    expect(app(FeeDefaulterRuleService::class)->current()['days'])->toBe(7);
});
