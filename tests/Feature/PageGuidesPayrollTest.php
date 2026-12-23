<?php

use App\Livewire\Payroll\DeductionApprovals;
use App\Livewire\Payroll\PayrollRuns;
use App\Livewire\Payroll\PayrollRunSheet;
use App\Livewire\Payroll\StaffAdvances;
use App\Models\Payroll\PayrollDeduction;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Payroll\PayrollRunService;
use App\Services\Payroll\StaffAdvanceService;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpPayroll;

/*
| "Show me how" on the Payroll pages: Salary sheets, one month's sheet,
| Deduction approval and Staff advances. Every page hands its view a
| walk-through, shows the button, and every balloon points at something
| that is really on the page. Steps about a button the role does not hold
| (prepare, approve, pay are separate abilities) are left out.
|
| A step may point at something only some states show (the guide skips it
| when it is not there). Each test names those it leaves out, and another
| test opens the state that shows them where that is easy.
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

// --------------------------------------------------------- salary sheets

describe('Salary sheets', function () {
    it('walks through preparing a month and the list of months', function () {
        // Nothing stands in the way and nothing is built yet.
        $page = Livewire::test(PayrollRuns::class)->set('month', '2026-10');

        expect(guideTargetsOnPage($page, 'payroll-sheets', conditional: ['before-build', 'open-sheet']))
            ->toBe(['prepare', 'month', 'before-build', 'generate', 'open-sheet', 'months']);
    });

    it('points at what stands in the way and at the built sheet', function () {
        PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);
        $this->payrollStaff(['first_name' => 'Esha', 'last_name' => 'Jain']);
        app(PayrollRunService::class)->generate(2026, 10);

        $page = Livewire::test(PayrollRuns::class)->set('month', '2026-10');

        guideTargetsOnPage($page, 'payroll-sheets');
        expect(collect($page->viewData('guide'))->firstWhere('target', '[data-guide="before-build"]')['body'])
            ->toContain('Press Decide them');
    });

    it('tells the accountant to ask the principal, not to press Decide them', function () {
        PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);
        $this->actingAs($this->payrollUser('accountant'));

        $page = Livewire::test(PayrollRuns::class)->set('month', '2026-10');

        guideTargetsOnPage($page, 'payroll-sheets', conditional: ['open-sheet']);
        $body = collect($page->viewData('guide'))->firstWhere('target', '[data-guide="before-build"]')['body'];
        expect($body)->toContain('Ask the principal')->not->toContain('Decide them');
    });
});

// ---------------------------------------------------- one month's sheet

describe('One month’s sheet', function () {
    beforeEach(function () {
        $this->run = app(PayrollRunService::class)->generate(2026, 10);
    });

    it('walks through a draft sheet: check it, build it again, approve it', function () {
        // A draft: nothing to fix, nothing to pay or reverse yet.
        $page = Livewire::test(PayrollRunSheet::class, ['run' => $this->run]);

        // Pay salary and Reverse are not steps until the sheet is approved.
        expect(guideTargetsOnPage($page, 'payroll-run-sheet', conditional: ['sheet-attention']))
            ->toBe(['sheet-status', 'sheet-totals', 'sheet-attention', 'sheet-search', 'sheet-details', 'sheet-rebuild', 'sheet-approve', 'sheet-payslips']);
        $page->assertDontSee('Bank file')->assertDontSee('Reverse');

        // Only the first row's Details carries the marker.
        expect(substr_count($page->html(), 'data-guide="sheet-details"'))->toBe(1);
    });

    it('points at what needs attention on a draft', function () {
        PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);

        $page = Livewire::test(PayrollRunSheet::class, ['run' => $this->run]);

        guideTargetsOnPage($page, 'payroll-run-sheet');
    });

    it('points at Pay salary and Reverse once the sheet is approved', function () {
        $run = app(PayrollRunService::class)->approve($this->run);

        $page = Livewire::test(PayrollRunSheet::class, ['run' => $run]);

        // Building again and approving are a draft's steps, not this sheet's.
        expect(guideTargetsOnPage($page, 'payroll-run-sheet', conditional: ['sheet-attention']))
            ->toBe(['sheet-status', 'sheet-totals', 'sheet-attention', 'sheet-search', 'sheet-details', 'sheet-pay', 'sheet-payslips', 'sheet-reverse']);
    });

    it('does not tell the accountant about approving or reversing', function () {
        $this->actingAs($this->payrollUser('accountant'));

        $page = Livewire::test(PayrollRunSheet::class, ['run' => $this->run]);

        expect(guideTargetsOnPage($page, 'payroll-run-sheet', conditional: ['sheet-attention']))
            ->toBe(['sheet-status', 'sheet-totals', 'sheet-attention', 'sheet-search', 'sheet-details', 'sheet-rebuild', 'sheet-payslips']);
        $page->assertDontSeeHtml('data-guide="sheet-approve"');
    });
});

// ---------------------------------------------------- deduction approval

describe('Deduction approval', function () {
    beforeEach(function () {
        $this->actingAs($this->payrollUser('principal'));
    });

    it('walks through the month, the filters and each day', function () {
        PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09']);
        PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-12']);

        $page = Livewire::withQueryParams(['month' => '2026-10'])->test(DeductionApprovals::class);

        expect(guideTargetsOnPage($page, 'payroll-deductions'))
            ->toBe(['deduction-month', 'deduction-filters', 'deduction-summary', 'deduction-refresh', 'deduction-decide', 'deduction-all']);
        expect(substr_count($page->html(), 'data-guide="deduction-decide"'))->toBe(1);
    });

    it('skips the decide buttons on a month with nothing waiting', function () {
        $page = Livewire::withQueryParams(['month' => '2026-10'])->test(DeductionApprovals::class);

        guideTargetsOnPage($page, 'payroll-deductions', conditional: ['deduction-decide', 'deduction-all']);
        $page->assertDontSeeHtml('data-guide="deduction-decide"');
    });

    it('points at the lock once the month is approved, and no longer at deciding', function () {
        PayrollDeduction::factory()->create(['school_id' => $this->school->id, 'staff_id' => $this->asha->id, 'date' => '2026-10-09', 'status' => PayrollDeduction::STATUS_DEDUCT]);
        $this->actingAs($this->admin);
        app(PayrollRunService::class)->approve(app(PayrollRunService::class)->generate(2026, 10));
        $this->actingAs($this->payrollUser('principal'));

        $page = Livewire::withQueryParams(['month' => '2026-10'])->test(DeductionApprovals::class);

        expect(guideTargetsOnPage($page, 'payroll-deductions'))
            ->toBe(['deduction-month', 'deduction-filters', 'deduction-summary', 'deduction-locked']);
        $page->assertDontSee('Approve all')->assertDontSee('Make it leave');
    });
});

// -------------------------------------------------------- staff advances

describe('Staff advances', function () {
    it('walks through giving an advance and the report before there is one', function () {
        $page = Livewire::test(StaffAdvances::class);

        expect(guideTargetsOnPage($page, 'payroll-advances', conditional: ['advance-schedule']))
            ->toBe(['advance-totals', 'advance-give', 'advance-filters', 'advance-schedule', 'advance-report', 'advance-download']);
    });

    it('points at the schedule once an advance is given', function () {
        app(StaffAdvanceService::class)->give($this->asha, [
            'given_on' => '2026-10-05', 'amount' => '10000', 'instalment_amount' => '2000',
            'starts' => '2026-11', 'through_ledger_id' => $this->cash, 'note' => 'Medical',
        ]);

        $page = Livewire::test(StaffAdvances::class);

        guideTargetsOnPage($page, 'payroll-advances');
        $body = collect($page->viewData('guide'))->firstWhere('target', '[data-guide="advance-schedule"]')['body'];
        expect($body)->toContain('skip a month')->toContain('cash');
    });
});
