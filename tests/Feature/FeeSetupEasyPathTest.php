<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\InstalmentDrawer;
use App\Models\AcademicSession;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeePlanDatesService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Fee setup, the way a private or convent school uses it (M08-22), on the
| class-fee-chart layout of 2026-10-13.
|
| A ready-made plan lays its own dates out on the 10th of each period; the
| instalment drawer adds one a period after the last and takes a month out
| without moving the rest. Every walk-through balloon points at something
| that is on screen.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    $this->dates = app(FeePlanDatesService::class);

    $this->travelTo('2026-05-15 10:00:00');
});

/** A plan's instalments this session as [name => due date]. */
function epLaidOut(FeePlan $plan): array
{
    return $plan->instalments()->orderBy('seq')->get()
        ->mapWithKeys(fn ($i) => [$i->name => $i->due_date->toDateString()])
        ->all();
}

/** A head on this plan, as + Fee head saves it. */
function epHead(string $name, FeePlan $plan): FeeHead
{
    return app(FeeStructureService::class)->saveHead(['code' => FeeHead::codeFor($name), 'name' => $name, 'kind_code' => 'TUITION', 'fee_plan_id' => $plan->id]);
}

// ------------------------------------------------------ ready-made plans

it('lays four quarters out on the 10th, named the way a fee chart names them', function () {
    $plan = $this->dates->makePlan($this->session, FeePlan::QUARTERLY);

    expect($plan->name)->toBe('Quarterly')
        ->and($plan->cycle)->toBe(FeePlan::QUARTERLY)
        ->and(epLaidOut($plan))->toBe([
            'April-June' => '2026-04-10',
            'July-Sept' => '2026-07-10',
            'Oct-Dec' => '2026-10-10',
            'Jan-Mar' => '2027-01-10',
        ])
        ->and($plan->instalments()->pluck('grace_days')->unique()->values()->all())->toBe([FeePlanDatesService::GRACE_DAYS]);
});

it('lays every month out on the 10th, April to March', function () {
    $plan = $this->dates->makePlan($this->session, FeePlan::MONTHLY);

    $laidOut = epLaidOut($plan);

    expect($plan->name)->toBe('Monthly')
        ->and(array_keys($laidOut))->toBe(['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'])
        ->and($laidOut['April'])->toBe('2026-04-10')
        ->and($laidOut['June'])->toBe('2026-06-10')
        ->and($laidOut['March'])->toBe('2027-03-10');
});

it('lays two terms out on the 10th, and a one-time fee on the day the session opens', function () {
    $terms = $this->dates->makePlan($this->session, FeePlan::TERMLY);
    $once = $this->dates->makePlan($this->session, FeePlan::ONE_TIME);

    expect($terms->name)->toBe('Two terms')
        ->and(epLaidOut($terms))->toBe(['April-Sept' => '2026-04-10', 'Oct-Mar' => '2026-10-10'])
        ->and($once->name)->toBe('One time')
        ->and(epLaidOut($once))->toBe(['One-time' => '2026-04-01']);
});

it('starts on the opening day itself when a session opens after the 10th', function () {
    $late = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2027-28',
        'starts_on' => '2027-04-15', 'ends_on' => '2028-03-31', 'is_current' => false,
    ]);

    $plan = $this->dates->makePlan($late, FeePlan::TERMLY);

    expect(array_values(epLaidOut($plan)))->toBe(['2027-04-15', '2027-10-15']);
});

it('makes a second plan of a cycle under a name of its own, and refuses an unknown cycle', function () {
    $first = $this->dates->makePlan($this->session, FeePlan::QUARTERLY);
    $second = $this->dates->makePlan($this->session, FeePlan::QUARTERLY);

    expect([$first->name, $second->name])->toBe(['Quarterly', 'Quarterly 2'])
        ->and($first->code)->not->toBe($second->code);

    expect(fn () => $this->dates->makePlan($this->session, 'FORTNIGHTLY'))
        ->toThrow(DomainRefusal::class, 'Choose Once, Four quarters, Every month or Two terms.');
});

it('makes no plan in a closed session', function () {
    $this->session->update(['is_locked' => true, 'closed_at' => now()]);

    expect(fn () => $this->dates->makePlan($this->session->refresh(), FeePlan::MONTHLY))->toThrow(DomainRefusal::class);
    expect(FeePlan::count())->toBe(0);
});

// --------------------------------------------------- the instalment drawer

it('adds an instalment a cycle after the last, named by the cycle', function () {
    $quarterly = epHead('Tuition Fee', $this->dates->makePlan($this->session, FeePlan::QUARTERLY));
    $monthly = epHead('Bus Fee', $this->dates->makePlan($this->session, FeePlan::MONTHLY));
    $once = epHead('Admission Fee', $this->dates->makePlan($this->session, FeePlan::ONE_TIME));

    $drawer = Livewire::test(InstalmentDrawer::class)->call('openFor', $quarterly->id)->call('addRow');

    expect($drawer->get('rows'))->toHaveCount(5)
        ->and($drawer->get('rows')[4])->toBe(['name' => 'April-June', 'due_date' => '2027-04-10', 'grace_days' => 7]);

    $drawer->set('headId', $monthly->id)->call('addRow');
    expect($drawer->get('rows'))->toHaveCount(13)
        ->and($drawer->get('rows')[12]['name'])->toBe('April')
        ->and($drawer->get('rows')[12]['due_date'])->toBe('2027-04-10');

    // A one-time plan has no cycle: the next month, a numbered name.
    $drawer->set('headId', $once->id)->call('addRow');
    expect($drawer->get('rows')[1])->toBe(['name' => 'Instalment 2', 'due_date' => '2026-05-01', 'grace_days' => 7]);

    // Nothing is written until Save dates.
    expect((int) FeePlan::sum('instalment_count'))->toBe(17);
});

it('takes June out, and the rest keep their dates', function () {
    $head = epHead('Tuition Fee', $this->dates->makePlan($this->session, FeePlan::MONTHLY));

    $drawer = Livewire::test(InstalmentDrawer::class)->call('openFor', $head->id);

    // June is the third month from April.
    expect($drawer->get('rows')[2]['name'])->toBe('June');

    $drawer->call('removeRow', 2);

    expect($drawer->get('rows'))->toHaveCount(11)
        ->and(collect($drawer->get('rows'))->pluck('name')->all())->not->toContain('June')
        ->and($drawer->get('rows')[2]['name'])->toBe('July')
        ->and($drawer->get('rows')[2]['due_date'])->toBe('2026-07-10')
        ->and($drawer->get('rows')[1]['due_date'])->toBe('2026-05-10');
});

it('keeps the last instalment: a plan needs at least one', function () {
    $head = epHead('Admission Fee', $this->dates->makePlan($this->session, FeePlan::ONE_TIME));

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $head->id)
        ->assertDontSeeHtml('dusk="instalment-remove-0"')
        ->call('removeRow', 0)
        ->assertDispatched('toast', variant: 'error', message: 'A plan needs at least one instalment.')
        ->assertCount('rows', 1);
});

// ----------------------------------------------------------- the walk-through

it('points every balloon at something that is actually on the chart', function () {
    // The way a walk-through rots is a renamed target: the balloon then points
    // at nothing, or is skipped, and nobody notices.
    $one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);
    SchoolClass::create(['school_id' => $this->school->id, 'code' => 'II', 'name' => 'Class II', 'sequence' => 20]);

    // A dated head, and Class I on the chart - so the chart, its Save and
    // "Add class" (Class II is still addable) are all drawn.
    $head = epHead('Tuition Fee', $this->dates->makePlan($this->session, FeePlan::QUARTERLY));
    $groups = app(FeeGroupService::class);
    $group = $groups->saveGroup(['name' => 'Class I Fee']);
    $groups->setGroupHead($group, $head->id, 12000);
    FeeGroupClass::create(['fee_group_id' => $group->id, 'school_class_id' => $one->id]);

    $page = Livewire::test(FeeSetup::class);
    $html = $page->html();
    $steps = $page->viewData('guide');

    expect($steps)->not->toBeEmpty();

    foreach ($steps as $balloon) {
        expect($balloon['title'])->not->toBeEmpty()
            ->and($balloon['body'])->not->toBeEmpty();

        if (! isset($balloon['target'])) {
            continue;
        }

        preg_match('/data-guide="([^"]+)"/', $balloon['target'], $found);

        expect([$balloon['title'] => str_contains($html, 'data-guide="'.$found[1].'"') ? $found[1] : 'missing'])
            ->toBe([$balloon['title'] => $found[1]]);
    }
});

it('offers the walk-through again on the chart, after it has been dismissed', function () {
    // Somebody who dismissed it in April still needs it in September.
    Livewire::test(FeeSetup::class)
        ->assertSee('Show me how')
        ->assertSeeHtml('dusk="show-me-how"')
        // Who pays what has a walk-through of its own.
        ->call('showTab', FeeSetup::TAB_OVERVIEW)
        ->assertSeeHtml('guide:fee-setup-overview');
});

it('offers no walk-through to somebody who can only look', function () {
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(['role_id' => $role->id, 'ability' => 'fees.setup', 'created_at' => now(), 'updated_at' => now()]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    Livewire::actingAs(User::factory()->create(['role_id' => $role->id]))
        ->test(FeeSetup::class)
        ->assertDontSeeHtml('dusk="show-me-how"')
        // Settings is still there to look at.
        ->assertSeeHtml('dusk="open-settings"');
});
