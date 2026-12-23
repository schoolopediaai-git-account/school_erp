<?php

use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\StudentLedger;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Show me how" on the fee counter (Collect fees) and on a student's fee
| statement. The counter has three walk-throughs: the page (finding a
| student), and one for each view of the side panel - taking a payment, and
| the dues report. The panel's own guides answer only their own button.
| Every balloon points at something really on the page, and steps about a
| button the role does not have (Collect, write off, refund...) are left out.
*/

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

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 45496]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Yashvi', 'last_name' => 'Lalwani',
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id,
        'school_class_id' => $this->five->id,
        'status' => 'ACTIVE',
    ]);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assignByScope($this->student, '2026-04-01'), '2026-04-01');

    // The accountant starts at View on the counter: no Collect, no write-off,
    // no refund - but waive, adjust, split and cancel a receipt.
    $this->accountant = User::factory()->create(['role_id' => Role::where('code', 'accountant')->value('id')]);
});

// ---------------------------------------------------------- collect fees

describe('Collect fees', function () {
    it('walks through finding a student, Details and Collect', function () {
        $page = Livewire::test(CollectFees::class);

        expect(guideTargetsOnPage($page, 'collect-fees', conditional: ['student-list', 'open-details', 'open-collect']))
            ->toBe(['find-student', 'class-section', 'student-list', 'open-details', 'open-collect']);

        // Only the first row carries the markers.
        expect(substr_count($page->html(), 'data-guide="open-details"'))->toBe(1)
            ->and(substr_count($page->html(), 'data-guide="open-collect"'))->toBe(1);

        // The page's guide is not the panel's: no panel is open yet.
        expect($page->viewData('drawerGuides'))->toBeNull();
        $page->assertDontSeeHtml('guide:collect-fees-take-payment');
    });

    it('leaves Collect out for somebody who may only look', function () {
        $this->actingAs($this->accountant);

        $page = Livewire::test(CollectFees::class);

        expect(guideTargetsOnPage($page, 'collect-fees', conditional: ['student-list', 'open-details']))
            ->toBe(['find-student', 'class-section', 'student-list', 'open-details']);
        $page->assertDontSeeHtml('data-guide="open-collect"');
        expect(collect($page->viewData('guide'))->last()['body'])->toContain('cannot take a payment');
    });

    it('walks through taking a payment in the side panel', function () {
        $page = Livewire::test(CollectFees::class)->call('collectFor', $this->student->id);

        $guide = $page->viewData('drawerGuides')['collect'];
        $targets = guideTargetsOnPage($page, 'collect-fees-take-payment', conditional: ['paid-into', 'reference', 'pay-monthly', 'print-receipt'], guide: $guide);

        // Tick the months, type the amount, Collect (as on the live counter,
        // owner 2026-11-18): the amount, mode and Collect are on the panel.
        expect($targets)->toContain('tick-months', 'pay-amount', 'pay-mode', 'collect-button', 'print-receipt')
            ->and($targets[0])->toBe('tick-months');

        // Its own button, and a guide that answers only that button.
        $page->assertSeeHtml('dusk="show-me-how-drawer"')
            ->assertSeeHtml('collect-fees-take-payment')
            ->assertDontSeeHtml('guide:collect-fees-details');

    });

    it('points at the receipt once one is issued', function () {
        $page = Livewire::test(CollectFees::class)
            ->set('payDate', '2026-04-20')
            ->call('collectFor', $this->student->id);

        $page->call('selectAll', true)
            ->set('amount', '5000')
            ->call('collect')->call('confirmCollect')
            ->assertHasNoErrors();

        guideTargetsOnPage($page, 'collect-fees-take-payment', conditional: ['paid-into', 'reference', 'pay-monthly'], guide: $page->viewData('drawerGuides')['collect']);
        $page->assertSeeHtml('data-guide="print-receipt"');
    });

    it('walks through the figures, the dues and the receipts on Details', function () {
        app(FeeCollectionService::class)->collect($this->student, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-20']);

        $page = Livewire::test(CollectFees::class)->call('choose', $this->student->id);

        expect(guideTargetsOnPage($page, 'collect-fees-details', conditional: ['concessions-line'], guide: $page->viewData('drawerGuides')['details']))
            ->toBe(['fee-figures', 'concessions-line', 'dues', 'receipts', 'panel-tabs', 'full-record']);

        $page->assertSeeHtml('dusk="show-me-how-drawer"')
            ->assertDontSeeHtml('guide:collect-fees-take-payment');
    });

    it('skips the receipts before any, and the Collect tab for somebody who may only look', function () {
        $this->actingAs($this->accountant);

        $page = Livewire::test(CollectFees::class)->call('choose', $this->student->id);

        expect(guideTargetsOnPage($page, 'collect-fees-details', conditional: ['concessions-line', 'receipts'], guide: $page->viewData('drawerGuides')['details']))
            ->toBe(['fee-figures', 'concessions-line', 'dues', 'receipts', 'full-record']);
        $page->assertDontSeeHtml('data-guide="panel-tabs"')->assertDontSeeHtml('data-guide="receipts"');
    });
});

// -------------------------------------------------- student fee statement

describe('Student fee statement', function () {
    it('walks through the summary, what is owed, every action and the statement', function () {
        app(FeeCollectionService::class)->collect($this->student, 5000, ['mode_code' => 'CASH', 'on' => '2026-04-20']);

        $page = Livewire::test(StudentLedger::class, ['student' => $this->student]);

        // Pay monthly is there only when an instalment can still be split.
        $targets = guideTargetsOnPage($page, 'student-fee-statement', conditional: ['pay-monthly', 'action-box', 'refund-instalments']);
        expect(array_values(array_diff($targets, ['pay-monthly', 'refund-instalments'])))
            ->toBe(['fee-summary', 'collect-button', 'outstanding', 'row-actions', 'write-off', 'action-box', 'receipts', 'statement']);
        expect(substr_count($page->html(), 'data-guide="row-actions"'))->toBe(1);

        // The action box is pointed at once one is open.
        $page->call('start', 'writeoff')->assertSeeHtml('data-guide="action-box"');
    });

    it('leaves out write off and refund for a role without them', function () {
        $this->actingAs($this->accountant);

        $page = Livewire::test(StudentLedger::class, ['student' => $this->student]);

        $targets = guideTargetsOnPage($page, 'student-fee-statement', conditional: ['pay-monthly', 'action-box', 'receipts', 'refund-instalments']);
        expect($targets)->not->toContain('write-off')->not->toContain('refund-instalments')
            ->and($targets)->toContain('row-actions');
        $page->assertDontSeeHtml('data-guide="write-off"')->assertDontSeeHtml('data-guide="refund-instalments"');
    });
});
