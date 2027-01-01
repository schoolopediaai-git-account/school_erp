<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Library\Counter;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\Library\LibraryCopy;
use App\Models\Library\LibraryFine;
use App\Models\Library\LibraryIssue;
use App\Models\Library\LibraryIssueEvent;
use App\Models\Role;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Services\Library\LibraryBookService;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryFineService;
use App\Services\Library\LibraryMembershipService;
use App\Services\PermissionService;
use App\Support\Access\LibraryScope;
use App\Support\Access\RoleAbilities;
use Livewire\Livewire;
use Tests\Concerns\SetsUpLibrary;

/*
| Library fines (L-20): late days × the rate, capped; the book's price (or a
| typed amount) for lost / damaged; a student's fine goes to the fees as a
| one-off line on the "Library fine" head; staff pay in cash; waiving goes
| through the fee ledger's waiver and leaves a fine_waived event.
*/

uses(SetsUpLibrary::class);

beforeEach(function () {
    $this->setUpLibrary();
    $this->asha = $this->libraryStaff('Asha');
    $this->ashaLogin = $this->libraryUser('librarian', $this->asha);
    $this->library = $this->makeLibrary('Primary Library', 'P', ['V'], [$this->asha], [
        'fine_enabled' => true, 'fine_per_day' => '2.00', 'fine_max' => '20.00', 'loan_days' => 14,
    ]);
    $this->riya = $this->libraryStudent('V', 'Riya', ['admission_no' => 'ADM-101']);
    $this->circulation = app(LibraryCirculationService::class);
    $this->fines = app(LibraryFineService::class);
    app(LibraryScope::class)->forget();
    $this->actingAs($this->ashaLogin);
});

/** Lend a copy to the person and make it $daysLate days late. */
function lendLate($test, $person, int $daysLate, string $title = 'Panchatantra', ?string $price = '350.00'): LibraryCopy
{
    $books = app(LibraryBookService::class);
    $copy = $books->addCopies($books->save(null, ['library_id' => $test->library->id, 'title' => $title, 'price' => $price]), 1)->first();
    $member = app(LibraryMembershipService::class)->memberFor($test->library, $person);
    $issue = app(LibraryCirculationService::class)->issue($member, [$copy])->first();
    LibraryIssue::query()->whereKey($issue->id)->update(['due_on' => today()->subDays($daysLate)->toDateString()]);

    return $copy->fresh();
}

it('works the late fine out as days × the rate, never above the most, and nothing when fines are off', function () {
    expect($this->fines->lateFine($this->library, 3))->toBe('6.00')
        ->and($this->fines->lateFine($this->library, 10))->toBe('20.00')
        ->and($this->fines->lateFine($this->library, 0))->toBeNull();

    $this->library->update(['fine_max' => null]);
    expect($this->fines->lateFine($this->library->fresh(), 40))->toBe('80.00');

    $this->library->update(['fine_enabled' => false]);
    expect($this->fines->lateFine($this->library->fresh(), 40))->toBeNull();
});

it('charges a late student into the fees as a one-off line, which collect fees owes and no late fee or concession touches', function () {
    $copy = lendLate($this, $this->riya, 4);

    $issue = $this->circulation->return($copy);
    $fine = $issue->getRelation('fines')->first();

    expect($fine->kind)->toBe(LibraryFine::KIND_LATE)
        ->and($fine->amount)->toBe('8.00')
        ->and($fine->days_late)->toBe(4)
        ->and($fine->inFees())->toBeTrue();

    $demand = FeeDemand::query()->find($fine->fee_demand_id);
    $head = FeeHead::query()->find($demand->fee_head_id);

    expect($demand->isOneOff())->toBeTrue()
        ->and($head->system_key)->toBe(FeeHead::SYSTEM_LIBRARY_FINE)
        ->and($head->name)->toBe('Library fine')
        ->and((float) $demand->gross_amount)->toBe(8.0)
        ->and($demand->balance())->toBe(8.0)
        ->and($demand->entries()->first()->type)->toBe(FeeLedgerEntry::CHARGE)
        ->and($demand->entries()->first()->reference_id)->toBe($issue->id);

    // What the fee counter owes, and the school's late fee never on top of it.
    $ledger = app(FeeLedgerService::class);
    expect($ledger->outstanding($this->riya)->pluck('id')->all())->toBe([$demand->id])
        ->and(app(FeeCalculationService::class)->dueFine($demand, today()->addDays(60)))->toBe(0.0)
        ->and(app(FeeCalculationService::class)->entitledConcession($demand))->toBe(0.0);

    // The system head stays off the pricing screens.
    expect(app(HeadAssignmentService::class)->heads()->pluck('id')->all())->not->toContain($head->id);
});

it('charges the book price for a lost book, a typed amount for a damaged one, and nothing for 0', function () {
    $lost = lendLate($this, $this->riya, 0, 'Godan', '420.00');
    $issue = $this->circulation->return($lost, LibraryIssue::CONDITION_LOST);
    expect($issue->getRelation('fines')->pluck('amount', 'kind')->all())->toBe(['lost' => '420.00']);

    $damaged = lendLate($this, $this->riya, 2, 'Ramayana', '300.00');
    $issue = $this->circulation->return($damaged, LibraryIssue::CONDITION_DAMAGED, '₹150');
    expect($issue->getRelation('fines')->pluck('amount', 'kind')->all())->toBe(['late' => '4.00', 'damaged' => '150.00']);

    $free = lendLate($this, $this->riya, 0, 'Gitanjali', '200.00');
    $issue = $this->circulation->return($free, LibraryIssue::CONDITION_DAMAGED, '0');
    expect($issue->getRelation('fines'))->toHaveCount(0);

    expect(fn () => $this->circulation->return(lendLate($this, $this->riya, 0, 'Kabir'), LibraryIssue::CONDITION_LOST, 'abc'))
        ->toThrow(DomainRefusal::class, 'Type the amount in rupees');
    // Refused before anything was written: the book is still out.
    expect(LibraryIssue::query()->open()->count())->toBe(1);
});

it('charges nothing at all where the library has fines off', function () {
    $this->library->update(['fine_enabled' => false]);
    $copy = lendLate($this, $this->riya, 9);

    $issue = $this->circulation->return($copy, LibraryIssue::CONDITION_LOST);

    expect($issue->getRelation('fines'))->toHaveCount(0)
        ->and(LibraryFine::query()->count())->toBe(0)
        ->and(FeeDemand::query()->count())->toBe(0);
});

it('records a staff fine without a fee line, to be collected in cash', function () {
    $copy = lendLate($this, $this->asha, 3);

    $fine = $this->circulation->return($copy)->getRelation('fines')->first();

    expect($fine->inFees())->toBeFalse()
        ->and(FeeDemand::query()->count())->toBe(0)
        ->and($this->fines->figures([$fine])[$fine->id])->toMatchArray(['charged' => 6.0, 'outstanding' => 6.0, 'state' => 'due']);

    $this->fines->markCollected($fine);

    expect($this->fines->figures([$fine->fresh()])[$fine->id])->toMatchArray(['paid' => 6.0, 'outstanding' => 0.0, 'state' => 'paid'])
        ->and(fn () => $this->fines->markCollected($fine->fresh()))->toThrow(DomainRefusal::class);
});

it('waives a student fine through the fee ledger, with the reason and an event, and only once', function () {
    $copy = lendLate($this, $this->riya, 5);
    $fine = $this->circulation->return($copy)->getRelation('fines')->first();

    expect(fn () => $this->fines->waive($fine, '  '))->toThrow(DomainRefusal::class);

    $this->fines->waive($fine, 'Was ill that week');

    $demand = FeeDemand::query()->find($fine->fee_demand_id);
    expect($demand->balance())->toBe(0.0)
        ->and($demand->entries()->where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe('-10.00')
        ->and($fine->fresh()->waive_reason)->toBe('Was ill that week')
        ->and(LibraryIssueEvent::query()->where('action', LibraryIssueEvent::ACTION_FINE_WAIVED)->value('note'))->toContain('Was ill that week')
        ->and($this->fines->figures([$fine->fresh()])[$fine->id])->toMatchArray(['waived' => 10.0, 'outstanding' => 0.0, 'state' => 'waived'])
        ->and(fn () => $this->fines->waive($fine->fresh(), 'Again'))->toThrow(DomainRefusal::class, 'already been removed');
});

it('reads a fine paid at the fee counter as paid, and will not waive what is already paid', function () {
    $copy = lendLate($this, $this->riya, 5);
    $fine = $this->circulation->return($copy)->getRelation('fines')->first();

    app(FeeCollectionService::class)->collect($this->riya, 10.0, ['mode_code' => 'CASH']);

    expect($this->fines->figures([$fine])[$fine->id])->toMatchArray(['paid' => 10.0, 'outstanding' => 0.0, 'state' => 'paid'])
        ->and(fn () => $this->fines->waive($fine, 'Late'))->toThrow(DomainRefusal::class, 'Nothing is left to pay');
});

it('never changes or deletes a fine row', function () {
    $fine = $this->circulation->return(lendLate($this, $this->asha, 2))->getRelation('fines')->first();

    expect(fn () => $fine->update(['amount' => '1.00']))->toThrow(LedgerIsAppendOnly::class)
        ->and(fn () => $fine->fresh()->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('charges a lending once per kind, however often it is asked', function () {
    $copy = lendLate($this, $this->riya, 3);
    $issue = $this->circulation->return($copy);

    $again = $this->fines->charge($issue, LibraryFine::KIND_LATE, '6.00', 3);

    expect($again->id)->toBe($issue->getRelation('fines')->first()->id)
        ->and(FeeDemand::query()->count())->toBe(1);
});

it('renames the fee head, refusing a name another head has', function () {
    $this->fines->feeHead();
    app(FeeStructureService::class)->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    expect($this->fines->renameHead('Library dues')->name)->toBe('Library dues')
        ->and($this->fines->feeHead()->system_key)->toBe(FeeHead::SYSTEM_LIBRARY_FINE)
        ->and(fn () => $this->fines->renameHead('tuition'))->toThrow(DomainRefusal::class);
});

// ------------------------------------------------------------- the counter

it('shows the late fine before taking the book back, and charges it on take back', function () {
    $copy = lendLate($this, $this->riya, 6);

    Livewire::test(Counter::class)
        ->set('find', $copy->accession_no)->call('findOut')
        ->assertSee('Late fine')
        ->assertSee('₹12.00 (6 days) — added to the fees when the book comes back')
        ->call('takeBack')
        ->assertSee('₹12.00 late fine added to the fees.')
        ->assertSee('See the fine')
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('Fines to pay');

    expect(LibraryFine::query()->value('amount'))->toBe('12.00');
});

it('asks for the lost amount in the dialog, prefilled with the price, and keeps the dialog on a bad amount', function () {
    $copy = lendLate($this, $this->riya, 0, 'Godan', '420.00');

    $screen = Livewire::test(Counter::class)
        ->set('find', $copy->accession_no)->call('findOut')
        ->call('chooseCondition', 'lost')
        ->assertSet('fineAmount', '420.00')
        ->assertSee('₹420.00 will be added to Riya')
        ->set('fineAmount', 'lots')
        ->call('takeBack')
        ->assertHasErrors('fineAmount')
        ->assertSet('condition', 'lost');

    expect(LibraryIssue::query()->open()->count())->toBe(1);

    $screen->set('fineAmount', '400')->call('takeBack')->assertHasNoErrors();

    expect(LibraryFine::query()->pluck('amount', 'kind')->all())->toBe(['lost' => '400.00']);
});

it('waives from the borrower card with a reason, and lets staff pay in cash', function () {
    $fine = $this->circulation->return(lendLate($this, $this->riya, 5))->getRelation('fines')->first();

    $screen = Livewire::test(Counter::class)
        ->call('pick', 'student:'.$this->riya->id)
        ->assertSee('Fines to pay')
        ->assertSee('Added to the fees — pay at Collect fees')
        ->call('askWaive', $fine->id)
        ->assertSee('Remove this fine?')
        ->call('waiveFine')
        ->assertHasErrors('waiveReason')
        ->set('waiveReason', 'First time')
        ->call('waiveFine')
        ->assertHasNoErrors()
        ->assertSet('waiving', null)
        ->assertDontSee('Fines to pay');

    expect($fine->fresh()->waived_at)->not->toBeNull();

    $staffFine = $this->circulation->return(lendLate($this, $this->asha, 2, 'Kabir'))->getRelation('fines')->first();

    $screen->call('pick', 'staff:'.$this->asha->id)
        ->assertSee('Not in the fees — take the money in cash')
        ->call('askCollect', $staffFine->id)
        ->call('collectFine');

    expect($staffFine->fresh()->collected_at)->not->toBeNull();
});

it('refuses to waive for a login without the fine tick, on the server', function () {
    $fine = $this->circulation->return(lendLate($this, $this->riya, 5))->getRelation('fines')->first();

    $role = Role::query()->where('code', 'librarian')->first();
    app(PermissionService::class)->set($role, 'library.counter:fine', false);
    app(RoleAbilities::class)->forget();

    Livewire::test(Counter::class)
        ->set('waiving', $fine->id)
        ->set('waiveReason', 'Sneaky')
        ->call('waiveFine')
        ->assertDispatched('toast', variant: 'error');

    expect($fine->fresh()->waived_at)->toBeNull();
});

it('does not let one library waive the other library’s fine', function () {
    $fine = $this->circulation->return(lendLate($this, $this->riya, 5))->getRelation('fines')->first();

    $ravi = $this->libraryStaff('Ravi');
    $this->makeLibrary('Senior Library', 'S', ['VI'], [$ravi]);
    app(LibraryScope::class)->forget();
    $this->actingAs($this->libraryUser('librarian', $ravi));

    Livewire::test(Counter::class)->call('askWaive', $fine->id)->assertSet('waiving', null);
});

// ------------------------------------------------------------ the fees side

it('shows on Collect fees beside the price-list fees, and survives the assignment being cancelled or re-billed', function () {
    $this->actingAs($this->admin);
    $fees = app(FeeStructureService::class);
    $ledger = app(FeeLedgerService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'YR', 'name' => 'Yearly', 'cycle' => FeePlan::ANNUAL]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20');
    $structure = $fees->saveStructure(['code' => 'V', 'name' => 'Class V', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 12000]]);
    $fees->setScopes($version, [['school_class_id' => $this->classes['V']->id]]);
    $fees->publish($version);
    $assignment = $ledger->assignByScope($this->riya, '2026-04-01');
    $ledger->raiseDemands($assignment, '2026-04-01');

    $this->actingAs($this->ashaLogin);
    $fine = $this->circulation->return(lendLate($this, $this->riya, 5))->getRelation('fines')->first();
    $this->actingAs($this->admin);

    Livewire::test(CollectFees::class)
        ->call('choose', $this->riya->id)
        ->assertSee('Tuition')
        ->assertSee('Library fine')
        ->assertSee('10.00');

    $ledger->rebillForAdmissionChange($this->riya->fresh(), 'Admission date corrected');
    $ledger->cancelAssignment($assignment->fresh(), 'Wrong price list');

    $demand = FeeDemand::query()->find($fine->fee_demand_id);
    expect($demand->status)->toBe(FeeDemand::OPEN)
        ->and($demand->balance())->toBe(10.0);
});
