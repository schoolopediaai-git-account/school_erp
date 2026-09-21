<?php

use App\Livewire\Fees\FeeSetup;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeStructure;
use App\Models\FeeStructureLine;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The fee setup wizard, the way a private or convent school uses it (M08-22).
|
| Step 2 lays its own dates out and lets a month be taken out. Step 3 starts
| from every class in one group and splits where the fee changes, so no class
| can be forgotten. Step 4 takes "₹2,500 a month". And re-publishing a live
| setup adds versions to the same price lists instead of rivals beside them.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->classes = collect([
        ['NUR', 'Nursery', 10], ['LKG', 'LKG', 20], ['UKG', 'UKG', 30],
        ['I', 'Class I', 40], ['II', 'Class II', 50], ['III', 'Class III', 60],
        ['XI', 'Class XI', 110], ['XII', 'Class XII', 120],
    ])->map(fn (array $c) => SchoolClass::create([
        'school_id' => $this->school->id, 'code' => $c[0], 'name' => $c[1], 'sequence' => $c[2],
    ]))->keyBy('code');

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]));

    // Tuition, admission, examination - the usual three, as step 1 offers them.
    Livewire::test(FeeSetup::class)->call('suggestHeads');
});

function easyWizard(int $step = 1): Testable
{
    return Livewire::test(FeeSetup::class, ['step' => $step]);
}

function classId(string $code): int
{
    return test()->classes[$code]->id;
}

// ------------------------------------------------------------------ step 2

it('offers the 10th of the first month as the first due date', function () {
    Livewire::test(FeeSetup::class)->assertSet('plan.first_due_on', '2026-04-10');
});

it('lays the dates out the moment it is asked, with no button to press', function () {
    $wizard = Livewire::test(FeeSetup::class, ['step' => 2]);

    // Arriving on the step lays the default quarters out.
    expect(collect($wizard->get('instalments'))->pluck('due_date')->all())
        ->toBe(['2026-04-10', '2026-07-10', '2026-10-10', '2027-01-10']);

    $wizard->set('plan.cycle', FeePlan::MONTHLY);
    expect($wizard->get('instalments'))->toHaveCount(12);

    $wizard->set('plan.first_due_on', '2026-04-15');
    expect($wizard->get('instalments')[2]['due_date'])->toBe('2026-05-15');
});

it('takes a month out and publishes eleven instalments', function () {
    $wizard = easyWizard(2)->set('plan.cycle', FeePlan::MONTHLY);

    // June is the third month from April.
    expect($wizard->get('instalments')[3]['name'])->toBe('June');

    $wizard->call('removeInstalment', 3);

    expect($wizard->get('instalments'))->toHaveCount(11);
    expect(collect($wizard->get('instalments'))->pluck('name')->all())->not->toContain('June');
    expect($wizard->get('instalments')[3]['name'])->toBe('July');

    $tuition = FeeHead::where('code', 'TUITION')->value('id');

    $wizard->call('goToStep', 3)
        ->call('goToStep', 4)
        ->call('setBasis', FeeSetup::PER_YEAR)
        ->set("groups.0.amounts.{$tuition}", '33000')
        ->call('publish')
        ->assertHasNoErrors();

    // Eleven monthly instalments is not "every month" any more.
    $plan = FeePlan::latest('id')->first();
    expect($plan->cycle)->toBe(FeePlan::CUSTOM);
    expect($plan->instalment_count)->toBe(11);
    expect($plan->instalments()->pluck('name')->all())->not->toContain('June');
});

it('adds an instalment a cycle after the last', function () {
    $wizard = Livewire::test(FeeSetup::class, ['step' => 2])->call('addInstalment');

    expect($wizard->get('instalments'))->toHaveCount(5);
    expect($wizard->get('instalments')[5]['due_date'])->toBe('2027-04-10');
});

// ------------------------------------------------------------------ step 3

it('starts step 3 with every class in one group, so none can be forgotten', function () {
    $wizard = easyWizard()->call('goToStep', 3);

    $groups = $wizard->get('groups');

    expect($groups)->toHaveCount(1);
    expect($groups[0]['class_ids'])->toBe($this->classes->pluck('id')->all());
    expect($groups[0]['name'])->toBe('Nursery – Class XII');
    $wizard->assertDontSee('A class nobody covers');
});

it('splits the ladder where the fee changes, and names each part by its classes', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('UKG'))
        ->call('splitGroup', 1, classId('III'));

    expect(collect($wizard->get('groups'))->pluck('name')->all())
        ->toBe(['Nursery – UKG', 'Class I – Class III', 'Class XI – Class XII']);

    expect($wizard->get('groups')[1]['class_ids'])->toBe([classId('I'), classId('II'), classId('III')]);
});

it('keeps a name typed by hand when the ladder moves', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('UKG'))
        ->set('groups.0.name', 'Pre-primary')
        ->call('splitGroup', 0, classId('LKG'));

    expect($wizard->get('groups')[0]['name'])->toBe('Pre-primary');
    expect($wizard->get('groups')[1]['name'])->toBe('UKG');
});

it('joins a group back into the one above it', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('UKG'))
        ->call('mergeUp', 1);

    expect($wizard->get('groups'))->toHaveCount(1);
    expect($wizard->get('groups')[0]['class_ids'])->toBe($this->classes->pluck('id')->all());
    expect($wizard->get('groups')[0]['name'])->toBe('Nursery – Class XII');
});

it('prices a stream apart, as an exception', function () {
    $tuition = FeeHead::where('code', 'TUITION')->value('id');

    easyWizard()->call('goToStep', 3)
        ->call('addException')
        ->set('groups.1.name', 'Senior · Science')
        ->set('groups.1.stream_code', 'SCI')
        ->set('groups.1.class_ids', [classId('XI'), classId('XII')])
        ->call('goToStep', 4)
        ->set("groups.0.amounts.{$tuition}", '40000')
        ->set("groups.1.amounts.{$tuition}", '52000')
        ->call('publish')
        ->assertHasNoErrors();

    $science = FeeStructure::where('name', 'Senior · Science')->first();

    expect($science->versions()->first()->scopes()->pluck('stream_id')->unique()->all())
        ->toBe([app(LookupCatalogue::class)->id('stream', 'SCI')]);
});

it('refuses an exception that does not say who it is for', function () {
    $tuition = FeeHead::where('code', 'TUITION')->value('id');

    easyWizard()->call('goToStep', 3)
        ->call('addException')
        ->set('groups.1.name', 'Something')
        ->set('groups.1.class_ids', [classId('I')])
        ->call('goToStep', 4)
        ->set("groups.0.amounts.{$tuition}", '40000')
        ->set("groups.1.amounts.{$tuition}", '1000')
        ->call('publish')
        ->assertHasErrors('groups.1.category_code')
        ->assertSet('step', 3);

    expect(FeeStructure::count())->toBe(0);
});

// ------------------------------------------------------------------ step 4

it('takes a month’s fee and publishes the year', function () {
    $tuition = FeeHead::where('code', 'TUITION')->value('id');
    $admission = FeeHead::where('code', 'ADMISSION')->value('id');

    $wizard = easyWizard(2)->set('plan.cycle', FeePlan::MONTHLY)
        ->call('goToStep', 3)
        ->call('goToStep', 4)
        // A monthly school is offered a month's fee without asking.
        ->assertSet('amountBasis', FeeSetup::PER_INSTALMENT)
        ->set("groups.0.amounts.{$tuition}", '2500')
        ->set("groups.0.amounts.{$admission}", '15000');

    $wizard->call('publish')->assertHasNoErrors();

    $lines = FeeStructureLine::with('head')->get()->keyBy(fn ($l) => $l->head->code);

    expect((float) $lines['TUITION']->amount)->toBe(30000.0);
    // Charged once: the whole amount, whichever way the grid was typed.
    expect((float) $lines['ADMISSION']->amount)->toBe(15000.0);
});

it('converts what is typed when the school changes how it types', function () {
    $tuition = FeeHead::where('code', 'TUITION')->value('id');

    $wizard = easyWizard(2)->set('plan.cycle', FeePlan::MONTHLY)
        ->call('goToStep', 3)
        ->call('goToStep', 4)
        ->set("groups.0.amounts.{$tuition}", '2500')
        ->call('setBasis', FeeSetup::PER_YEAR);

    expect($wizard->get('groups')[0]['amounts'][$tuition])->toBe('30000');

    $wizard->call('setBasis', FeeSetup::PER_INSTALMENT);
    expect($wizard->get('groups')[0]['amounts'][$tuition])->toBe('2500');
});

// -------------------------------------------------------- step 1: who pays

it('changes who pays a head from the list', function () {
    $wizard = easyWizard();
    $exam = FeeHead::where('code', 'EXAM')->first();

    $wizard->call('setHeadAppliesTo', $exam->id, 'CONTINUING');

    expect($exam->refresh()->applies_to)->toBe(FeeHead::FOR_CONTINUING);
    expect(FeeHead::where('code', 'ADMISSION')->value('applies_to'))->toBe(FeeHead::FOR_NEW_ADMISSIONS);
});

// ------------------------------------------------ re-publishing a live setup

/** Publish a two-band setup: Nursery–UKG and Class I–XII. */
function twoBands(): void
{
    $tuition = FeeHead::where('code', 'TUITION')->value('id');

    easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('UKG'))
        ->call('goToStep', 4)
        ->set("groups.0.amounts.{$tuition}", '30000')
        ->set("groups.1.amounts.{$tuition}", '40000')
        ->set('effectiveFrom', '2026-04-01')
        ->call('publish')
        ->assertHasNoErrors();
}

it('renames a live group without leaving the old name live beside it', function () {
    twoBands();
    $before = FeeStructure::count();

    Livewire::test(FeeSetup::class, ['step' => 3])
        ->set('groups.0.name', 'Primary and above')
        ->call('publish')
        ->assertHasNoErrors();

    expect(FeeStructure::count())->toBe($before);
    expect(FeeStructure::where('is_active', true)->pluck('name')->sort()->values()->all())
        ->toBe(['Nursery – UKG', 'Primary and above']);
});

it('retires the group that was folded into another, so no class has two prices', function () {
    twoBands();

    $wizard = Livewire::test(FeeSetup::class, ['step' => 3]);
    $lower = collect($wizard->get('groups'))->search(fn ($g) => $g['name'] === 'Class I – Class XII');

    $wizard->call('mergeUp', $lower)
        ->call('publish')
        ->assertHasNoErrors();

    $live = FeeStructure::where('is_active', true)->get();

    // The upper band took the classes and kept its own price list; the lower
    // one is retired, not deleted.
    expect($live)->toHaveCount(1);
    expect($live->first()->name)->toBe('Nursery – UKG');
    expect(FeeStructure::where('is_active', false)->count())->toBe(1);

    // And a child in UKG resolves to exactly one price list.
    $child = Student::factory()->create(['school_id' => $this->school->id, 'category_code' => 'GEN']);
    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $child->id,
        'school_class_id' => classId('UKG'),
        'status' => 'ACTIVE',
    ]);

    expect(app(FeeLedgerService::class)->assignByScope($child)->version->structure->id)->toBe($live->first()->id);
});

it('lets a billed plan move a date but not lose an instalment', function () {
    twoBands();

    $child = Student::factory()->create(['school_id' => $this->school->id, 'category_code' => 'GEN']);
    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $child->id,
        'school_class_id' => classId('I'),
        'status' => 'ACTIVE',
    ]);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assignByScope($child, '2026-04-01'), '2026-04-01');

    $wizard = Livewire::test(FeeSetup::class, ['step' => 2])
        ->assertSee('Students have already been billed on these instalments');

    // Taking one out does nothing on a billed plan.
    $wizard->call('removeInstalment', 4);
    expect($wizard->get('instalments'))->toHaveCount(4);

    // Moving one is fine - the board moved an exam.
    $wizard->set('instalments.3.due_date', '2026-10-25')
        ->call('publish')
        ->assertHasNoErrors();

    expect(FeePlan::first()->instalments()->where('seq', 3)->value('due_date')->toDateString())->toBe('2026-10-25');
});

// ----------------------------------------------------------- the walk-through

it('points every balloon at something that is actually on the screen', function () {
    // The way a walk-through rots is a renamed target: the balloon then points
    // at nothing, or is skipped, and nobody notices until a school asks why
    // step 3 explains itself and step 4 does not.
    foreach (range(1, 5) as $step) {
        $wizard = Livewire::test(FeeSetup::class, ['step' => $step]);

        // Two bands, so the ladder shows everything it can show: the ✂ between
        // two classes and the list of classes a band could take from another.
        if ($step >= 3) {
            $wizard->call('splitGroup', 0, classId('UKG'));
        }

        $html = $wizard->html();
        $steps = $wizard->viewData('guide');

        expect($steps)->not->toBeEmpty("step {$step} has no walk-through");

        foreach ($steps as $balloon) {
            expect($balloon['title'])->not->toBeEmpty();
            expect($balloon['body'])->not->toBeEmpty();

            if (! isset($balloon['target'])) {
                continue;
            }

            preg_match('/data-guide="([^"]+)"/', $balloon['target'], $found);

            // toContain takes more needles, not a message, so the step and
            // target are put where a failure will print them.
            expect(["step {$step}" => str_contains($html, 'data-guide="'.$found[1].'"') ? $found[1] : 'missing'])
                ->toBe(["step {$step}" => $found[1]]);
        }
    }
});

it('offers the walk-through again after it has been dismissed', function () {
    // The button is not conditional on anything: somebody who dismissed it in
    // April still needs it in September.
    Livewire::test(FeeSetup::class)->assertSee('Show me how');
});

// -------------------------------------------------------- moving one class

it('puts a class into another group, and takes it out of the one it was in', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('UKG'));

    // Class I sits in the second band; the school wants it with the first.
    $wizard->call('addClassTo', 0, classId('I'));

    expect($wizard->get('groups')[0]['class_ids'])
        ->toBe([classId('NUR'), classId('LKG'), classId('UKG'), classId('I')]);
    expect($wizard->get('groups')[1]['class_ids'])->not->toContain(classId('I'));

    // And the names follow the classes.
    expect(collect($wizard->get('groups'))->pluck('name')->all())
        ->toBe(['Nursery – Class I', 'Class II – Class XII']);
});

it('keeps a class in one group only, however it got there', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('UKG'))
        ->call('addClassTo', 1, classId('NUR'));

    $everywhere = collect($wizard->get('groups'))->flatMap(fn ($g) => $g['class_ids']);

    expect($everywhere->duplicates())->toBeEmpty();
    expect($everywhere->sort()->values()->all())->toBe($this->classes->pluck('id')->sort()->values()->all());
});

it('drops a band the last class was taken out of', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('splitGroup', 0, classId('II'));

    // The second band is Class III upwards; move each of its classes away.
    foreach (['III', 'XI', 'XII'] as $code) {
        $wizard->call('addClassTo', 0, classId($code));
    }

    expect($wizard->get('groups'))->toHaveCount(1);
    expect($wizard->get('groups')[0]['class_ids'])->toBe($this->classes->pluck('id')->all());
});

it('adds a class nobody covers to an existing group rather than a new one', function () {
    $wizard = easyWizard()->call('goToStep', 3);

    // A class created after the fees were set up.
    $late = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IV', 'name' => 'Class IV', 'sequence' => 70]);

    $wizard->call('$refresh')->assertSee('No group covers Class IV');

    $wizard->call('addClassTo', 0, $late->id);

    expect($wizard->get('groups'))->toHaveCount(1);
    expect($wizard->get('groups')[0]['class_ids'])->toContain($late->id);
    $wizard->assertDontSee('No group covers');
});

it('does not offer a class the band already has', function () {
    $wizard = easyWizard()->call('goToStep', 3)->call('splitGroup', 0, classId('UKG'));

    $offers = $wizard->viewData('elsewhere');

    expect(array_keys($offers[0]))->not->toContain(classId('NUR'));
    expect($offers[0][classId('I')])->toContain('now in');
});

it('leaves the tick boxes of an exception alone', function () {
    $wizard = easyWizard()->call('goToStep', 3)
        ->call('addException')
        ->set('groups.1.category_code', 'EWS')
        ->set('groups.1.class_ids', [classId('I')])
        ->call('addClassTo', 1, classId('II'));

    // The exception is not a band on the ladder; adding does nothing to it,
    // and its class stays where the tick boxes put it.
    expect($wizard->get('groups')[1]['class_ids'])->toBe([classId('I')]);
    expect($wizard->get('groups')[0]['class_ids'])->toContain(classId('II'));
});
