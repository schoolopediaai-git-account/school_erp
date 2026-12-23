<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeCollectionService;
use App\Services\FeeCounterConcessionService;
use App\Services\FeeInstalmentSplitService;
use App\Services\FeeLedgerService;
use App\Services\FeeOneOffChargeService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\PreviousYearDuesService;
use App\Services\RteService;
use App\Support\Fees\Money;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Collect fees in order (owner 2026-10-24): previous year first, then
| instalment by instalment - the 4th instalment cannot be taken while the
| 1st is unpaid. A school setting, on by default; off is free picking.
| Enforced in FeeCollectionService::collect for every caller; the counter's
| ticks follow it (FeeCollectionOrderService::ticks).
|
| The fixture: Class V, quarterly from 20 Apr 2026 with 60 days' grace (so no
| late fee by 10 May), Tuition 40,000 a year (10,000 a quarter) and Transport
| 8,000 (2,000 a quarter). Today is 10 May 2026.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-05-10 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->where('is_current', true)->firstOrFail();
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);

    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->transport = $fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 60);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'TRN', 'amount' => 8000],
    ]);
    $fees->setScopes($version, [['school_class_id' => $five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $five->id, 'status' => 'ACTIVE',
    ]);

    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');
});

/** The bill line of a head and instalment (the quarter itself, not a month of it). */
function cioLine(string $head, int $seq): int
{
    $t = test();

    return (int) FeeDemand::query()->where('student_id', $t->student->id)
        ->where('fee_head_id', $head === 'TUI' ? $t->tuition->id : $t->transport->id)
        ->where('instalment_seq', $seq)->where('split_part', 0)->valueOrFail('id');
}

/** @param list<int>|null $ids */
function cioPay(float $amount, ?array $ids = null, array $extra = []): FeeReceipt
{
    return app(FeeCollectionService::class)->collect(test()->student->fresh(), $amount, array_merge([
        'demand_ids' => $ids, 'mode_code' => 'CASH', 'on' => '2026-05-10',
    ], $extra));
}

/** What a payment was spread over: demand id => amount. */
function cioSpread(FeeReceipt $receipt): array
{
    return $receipt->lines->mapWithKeys(fn ($line) => [(int) $line->fee_demand_id => round((float) $line->principal_amount + (float) $line->fine_amount, 2)])->all();
}

function cioRefusal(callable $try): DomainRefusal
{
    try {
        $try();
    } catch (DomainRefusal $refusal) {
        return $refusal;
    }

    throw new RuntimeException('Expected the payment to be refused.');
}

function cioScreen(): Testable
{
    return Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-10')
        ->call('collectFor', test()->student->id);
}

/** @return list<int> */
function cioTicked(Testable $screen): array
{
    $ids = array_map('intval', $screen->get('selected'));
    sort($ids);

    return $ids;
}

/** @param list<int> $ids */
function cioSorted(array $ids): array
{
    sort($ids);

    return $ids;
}

function cioOff(): void
{
    app(FeeCollectionOrderService::class)->save(false);
}

function cioPreviousYear(string $amount = '4500', string $year = '2025-26'): int
{
    return app(PreviousYearDuesService::class)->add(test()->student, ['amount' => $amount, 'for_year' => $year, 'carry' => false], (int) auth()->id());
}

// ------------------------------------------------------------ the setting

it('is on for a school that has saved nothing', function () {
    expect(FeeBillingRule::query()->exists())->toBeFalse()
        ->and(app(FeeCollectionOrderService::class)->enabled())->toBeTrue();
});

it('switches on and off on Fee settings, and logs the change', function () {
    $drawer = Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSet('collectInOrder', true)
        ->assertSeeHtml('dusk="collect-in-order"')
        ->set('collectInOrder', false)
        ->assertSeeHtml('dusk="collect-order-unsaved"')
        ->call('saveCollectOrder')
        ->assertDontSeeHtml('dusk="collect-order-unsaved"');

    FeeBillingRule::forget();
    expect(app(FeeCollectionOrderService::class)->enabled())->toBeFalse();

    $log = ActivityLog::query()->where('action', 'fee.collect_in_order')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->summary)->toContain('no longer collected in order')
        ->and($log->changed_fields)->toBe(['collect_in_order' => ['from' => true, 'to' => false]]);

    // Saving the same value again writes no second entry.
    $drawer->call('saveCollectOrder');
    expect(ActivityLog::query()->where('action', 'fee.collect_in_order')->count())->toBe(1);

    $drawer->set('collectInOrder', true)->call('saveCollectOrder');
    FeeBillingRule::forget();
    expect(app(FeeCollectionOrderService::class)->enabled())->toBeTrue()
        ->and(ActivityLog::query()->where('action', 'fee.collect_in_order')->count())->toBe(2);
});

it('lets only someone who can edit fee settings change it', function () {
    $looker = $this->userWithRole('clerk');
    app(PermissionService::class)->setMany($looker->role, ['fees.setup'], true);
    app(PermissionService::class)->setMany($looker->role, ['fees.setup:edit'], false);
    $this->actingAs($looker->fresh());

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertDontSeeHtml('dusk="save-collect-order"')
        ->set('collectInOrder', false)
        ->call('saveCollectOrder')
        // Refused on the server with a toast, never saved.
        ->assertDispatched('toast');

    FeeBillingRule::forget();
    expect(app(FeeCollectionOrderService::class)->enabled())->toBeTrue();
});

// ------------------------------------------------------------ the server

it('refuses instalment 4 while instalment 1 is unpaid', function () {
    $refusal = cioRefusal(fn () => cioPay(10000, [cioLine('TUI', 4)]));

    expect($refusal->field)->toBe('selected')
        ->and($refusal->getMessage())->toBe('Take Tuition, Instalment 1 (₹10,000.00) first. Fees are collected in order — previous year first, then instalment by instalment.')
        ->and(FeeReceipt::query()->count())->toBe(0);

    // With every earlier line ticked too, it is taken.
    $ids = [cioLine('TUI', 1), cioLine('TRN', 1), cioLine('TUI', 2), cioLine('TRN', 2), cioLine('TUI', 3), cioLine('TRN', 3), cioLine('TUI', 4)];
    $receipt = cioPay(46000, $ids);

    expect((float) $receipt->total_amount)->toBe(46000.0)
        ->and(cioSpread($receipt))->toHaveCount(7);
});

it('lets lines of the same instalment be paid in either order', function () {
    // Transport Instalment 1 before Tuition Instalment 1: same due date, same instalment.
    $receipt = cioPay(2000, [cioLine('TRN', 1)]);
    expect(cioSpread($receipt))->toBe([cioLine('TRN', 1) => 2000.0]);

    // But not Transport Instalment 2 while Tuition Instalment 1 is unpaid.
    expect(cioRefusal(fn () => cioPay(2000, [cioLine('TRN', 2)]))->getMessage())->toStartWith('Take Tuition, Instalment 1 (₹10,000.00) first.');
});

it('fills the oldest line first on a part payment', function () {
    // Nothing ticked: Tuition 1, Transport 1, then part of Tuition 2.
    $receipt = cioPay(15000);
    expect(cioSpread($receipt))->toBe([cioLine('TUI', 1) => 10000.0, cioLine('TRN', 1) => 2000.0, cioLine('TUI', 2) => 3000.0]);

    // Ticked up to Instalment 3: the money still goes oldest first.
    $receipt = cioPay(8000, [cioLine('TUI', 2), cioLine('TRN', 2), cioLine('TUI', 3)]);
    expect(cioSpread($receipt))->toBe([cioLine('TUI', 2) => 7000.0, cioLine('TRN', 2) => 1000.0]);
});

it('counts the late fee as part of its instalment', function () {
    // 25 July: Instalment 1 is past its grace and carries a late fee.
    $on = ['on' => '2026-07-25'];
    $line = fn () => collect(app(FeeCalculationService::class)->quote($this->student->fresh(), '2026-07-25')['lines'])
        ->first(fn (array $l) => (int) $l['demand']->id === cioLine('TUI', 1));

    expect($line()['fine'])->toBeGreaterThan(0.0);

    // Part of it paid; what is left - fee and late fee together - comes first.
    cioPay(5000, [cioLine('TUI', 1)], $on);
    $left = $line()['balance'];
    expect($left)->toBeGreaterThan(5000.0);

    $refusal = cioRefusal(fn () => cioPay(10000, [cioLine('TUI', 2)], $on));
    expect($refusal->getMessage())->toStartWith('Take Tuition, Instalment 1 ('.Money::rupees($left).') first.');
});

it('takes the previous year line before any instalment', function () {
    $previous = cioPreviousYear('4500');

    // Added today, 10 May - after Instalment 1 fell due - and still first.
    $refusal = cioRefusal(fn () => cioPay(10000, [cioLine('TUI', 1)]));
    expect($refusal->getMessage())->toBe('Take Previous year pending fees (2025-26) (₹4,500.00) first. Fees are collected in order — previous year first, then instalment by instalment.');

    // Nothing ticked: the previous year line is filled first.
    $receipt = cioPay(10000);
    expect(cioSpread($receipt))->toBe([$previous => 4500.0, cioLine('TUI', 1) => 5500.0]);
});

it('takes the older previous year first', function () {
    $later = cioPreviousYear('3000', '2025-26');
    $older = cioPreviousYear('1000', '2024-25');

    expect(cioRefusal(fn () => cioPay(3000, [$later]))->getMessage())->toStartWith('Take Previous year pending fees (2024-25) (₹1,000.00) first.');
    expect(cioSpread(cioPay(2000)))->toBe([$older => 1000.0, $later => 1000.0]);
});

it('never blocks on a line that owes nothing', function () {
    // Tuition 1 waived in full, Transport 1 given a full concession.
    app(FeeCollectionService::class)->waiveOff($this->student, 10000, 'Hardship', '2026-05-10', [cioLine('TUI', 1)]);
    app(FeeCounterConcessionService::class)->give($this->student, FeeCounterConcessionService::AMOUNT, 2000, 'Staff ward', [cioLine('TRN', 1)], null, '2026-05-10');

    $receipt = cioPay(10000, [cioLine('TUI', 2)]);
    expect(cioSpread($receipt))->toBe([cioLine('TUI', 2) => 10000.0]);
});

it('never blocks on a line the government pays (RTE)', function () {
    $this->student->update(['is_rte' => true]);
    app(RteService::class)->setCoverage($this->student->fresh(), [cioLine('TUI', 1)], $this->session->id);

    // Tuition 1 is the government's; Transport 1 is the parent's and is
    // paid first, then Tuition 2 is free to take.
    cioPay(2000, [cioLine('TRN', 1)]);
    $receipt = cioPay(10000, [cioLine('TUI', 2)]);
    expect(cioSpread($receipt))->toBe([cioLine('TUI', 2) => 10000.0]);
});

it('takes a library fine or a store sale any time, and they block nothing', function () {
    $oneOff = app(FeeOneOffChargeService::class);
    $fine = $oneOff->raise($this->student->id, 'library_fine', 'LIB_FINE', 'Library fine', '50.00', 'Book returned late', 'library_fine', 1);
    $sale = $oneOff->raise($this->student->id, 'inventory_sale', 'STORE', 'Store sale', '450.00', 'Uniform', 'inventory_sale', 1);

    // Each alone, with every instalment unpaid.
    expect(cioSpread(cioPay(50, [$fine])))->toBe([$fine => 50.0]);

    // An instalment with the store sale still unpaid.
    expect(cioSpread(cioPay(10000, [cioLine('TUI', 1)])))->toBe([cioLine('TUI', 1) => 10000.0]);
    expect(cioSpread(cioPay(450, [$sale])))->toBe([$sale => 450.0]);
});

it('takes the months of a quarter paid monthly in order', function () {
    cioPay(12000); // Instalment 1, both heads.
    app(FeeInstalmentSplitService::class)->split($this->session, $this->student, 2, false, 'Monthly');

    $months = FeeDemand::query()->where('student_id', $this->student->id)->where('fee_head_id', $this->tuition->id)
        ->where('split_part', '>', 0)->where('status', FeeDemand::OPEN)->orderBy('due_date')->pluck('id')->map(fn ($id) => (int) $id)->all();
    // Instalments 2, 3 and 4 are now three months each; July and August come first.
    expect($months)->toHaveCount(9);

    expect(cioRefusal(fn () => cioPay(1000, [$months[1]]))->getMessage())->toStartWith('Take Tuition, July (from Jul-Sep)');

    // On the counter, ticking August ticks July with it; September stays off.
    $screen = cioScreen()->set('selected', [$months[1]]);
    expect(cioTicked($screen))->toContain($months[0], $months[1])
        ->not->toContain($months[2]);
});

it('lets an import from the old ERP pay out of order', function () {
    $receipt = cioPay(10000, [cioLine('TUI', 4)], ['in_order' => false]);

    expect(cioSpread($receipt))->toBe([cioLine('TUI', 4) => 10000.0]);
});

// ------------------------------------------------------------ the counter

it('ticks every earlier instalment that still owes with a later one, and unticks the later ones', function () {
    $screen = cioScreen()
        ->assertSee('Fees are taken in order: previous year first, then instalment by instalment.')
        ->set('selected', [cioLine('TUI', 3)]);

    // Ticking Instalment 3 ticks 1 and 2 with it; the amount is left alone.
    expect(cioTicked($screen))->toContain(cioLine('TUI', 1), cioLine('TUI', 2), cioLine('TUI', 3))
        ->not->toContain(cioLine('TUI', 4));
    $screen->assertSet('amount', '0');

    // Unticking Instalment 2 unticks everything after it.
    $screen->set('selected', array_values(array_diff(cioTicked($screen), [cioLine('TUI', 2)])));
    expect(cioTicked($screen))->toContain(cioLine('TUI', 1))
        ->not->toContain(cioLine('TUI', 2))
        ->not->toContain(cioLine('TUI', 3));

    // Both lines of Instalment 1 tick in either order, on their own.
    $screen->call('selectAll', false)->set('selected', [cioLine('TRN', 1)]);
    expect(cioTicked($screen))->toBe([cioLine('TRN', 1)]);
    $screen->set('selected', [cioLine('TRN', 1), cioLine('TUI', 1)]);
    expect(cioTicked($screen))->toBe(cioSorted([cioLine('TUI', 1), cioLine('TRN', 1)]));

    // Instalment 1 settled: Instalment 2 ticks alone.
    cioPay(12000);
    $screen = cioScreen()->set('selected', [cioLine('TUI', 2)]);
    expect(cioTicked($screen))->toBe([cioLine('TUI', 2)]);
});

it('ticks the previous year line with any instalment', function () {
    $previous = cioPreviousYear('4500');

    $screen = cioScreen()->set('selected', [cioLine('TUI', 1)]);
    expect(cioTicked($screen))->toBe(cioSorted([$previous, cioLine('TUI', 1)]));

    $screen->call('selectAll', false)->set('selected', [$previous]);
    expect(cioTicked($screen))->toBe([$previous]);
    $screen->assertSet('amount', '0');

    // A library fine ticked on its own ticks nothing else.
    $fine = app(FeeOneOffChargeService::class)->raise($this->student->id, 'library_fine', 'LIB_FINE', 'Library fine', '50.00', 'Late book', 'library_fine', 1);
    $screen = cioScreen()->set('selected', [$fine]);
    expect(cioTicked($screen))->toBe([$fine]);
});

it('leaves an RTE student’s ticks free, for choosing what the government pays', function () {
    $this->student->update(['is_rte' => true]);

    // The same ticks pick lines for "Govt pays (RTE)": any lines, any order.
    $screen = cioScreen()->set('selected', [cioLine('TUI', 2), cioLine('TUI', 3)]);
    expect(cioTicked($screen))->toBe(cioSorted([cioLine('TUI', 2), cioLine('TUI', 3)]));

    // Paying them is still held to the order.
    $screen->set('amount', '1000')->call('collect')->call('confirmCollect')->assertHasErrors(['selected']);
    expect(FeeReceipt::query()->count())->toBe(0);
});

it('shows the refusal under the fees list when the ticks are out of order', function () {
    // Ticked while the school had the rule off; switched on before Collect
    // was pressed - the server holds the payment to the rule all the same.
    cioOff();
    $screen = cioScreen()->set('selected', [cioLine('TUI', 2)])->set('amount', '10000');
    app(FeeCollectionOrderService::class)->save(true);

    $screen->call('collect')->call('confirmCollect')
        ->assertHasErrors(['selected'])
        ->assertSeeHtml('dusk="selected-error"')
        ->assertSee('Take Tuition, Instalment 1 (₹10,000.00) first.');

    expect(FeeReceipt::query()->count())->toBe(0);
});

// ------------------------------------------------------------ switched off

it('lets any line be picked first when the school switches it off', function () {
    cioOff();
    $previous = cioPreviousYear('4500');

    // Instalment 4 alone, with everything before it unpaid.
    expect(cioSpread(cioPay(10000, [cioLine('TUI', 4)])))->toBe([cioLine('TUI', 4) => 10000.0]);

    // Nothing ticked: oldest due date first, as before - Instalment 1 before
    // the previous year line added today.
    expect(cioSpread(cioPay(12000)))->toBe([cioLine('TUI', 1) => 10000.0, cioLine('TRN', 1) => 2000.0]);

    // The counter ticks only what is ticked, and says nothing of an order.
    $screen = cioScreen()
        ->assertDontSee('Fees are taken in order: previous year first, then instalment by instalment.')
        ->set('selected', [cioLine('TUI', 3)]);
    expect(cioTicked($screen))->toBe([cioLine('TUI', 3)]);
    expect(FeeHead::query()->where('system_key', 'previous_year_dues')->exists())->toBeTrue()
        ->and($previous)->toBeGreaterThan(0);
});

it('lists each receipt with the fees it paid', function () {
    // Tuition 1 and Transport 1 in full, and part of Tuition 2; then more of Tuition 2.
    $first = cioPay(15000);
    $second = cioPay(1000, [cioLine('TUI', 2)]);

    $screen = cioScreen()
        ->assertSee($first->receipt_no)
        ->assertSee($second->receipt_no);

    $html = $screen->html();
    $cell = fn (FeeReceipt $receipt) => (string) \Illuminate\Support\Str::of($html)
        ->after('dusk="receipt-paid-for-'.$receipt->id.'"')->before('</td>');

    expect($cell($first))->toContain('Tuition — Instalment 1')
        ->toContain('Transport — Instalment 1')
        ->toContain('Tuition — Instalment 2')
        ->and($cell($second))->toContain('Tuition — Instalment 2')
        ->not->toContain('Instalment 1');

});
