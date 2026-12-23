<?php

use App\Livewire\Fees\Concessions;
use App\Livewire\Fees\FeeDues;
use App\Livewire\Fees\RteClaims;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeConcession;
use App\Models\FeeConcessionGrant;
use App\Models\FeeDemand;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\FeeConcessionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\RteService;
use App\Support\Access\RoleAbilities;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| "Show me how" on three Student fees pages: Fee dues, Concessions (a guide
| for each of its three steps) and RTE claims. Every page hands its view a
| walk-through, shows the button, and every balloon points at something
| that is really on the page. Steps about a button the role does not hold
| (Collect, New concession, Give, Approve, Revoke) are left out, and a
| viewer's guide never names a button they are not shown.
|
| Concessions step 2 also picks the student from a search plus Class and
| Section dropdowns; that is tested here too.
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

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $structure = app(AcademicStructureService::class);
    $structure->assignSection($this->five, $this->a);
    $structure->assignSection($this->five, $this->b);
    $structure->assignSection($this->six, $this->a);

    $fees = app(FeeStructureService::class);
    $this->tuition = $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $feeStructure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($feeStructure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    /** A student in a class and section this session; billed when the class has fees. */
    $this->enrol = function (string $first, SchoolClass $class, ?Section $section = null, bool $rte = false): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Sharma',
            'category_code' => 'GEN', 'is_rte' => $rte,
        ]);

        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id,
            'section_id' => $section?->id, 'status' => 'ACTIVE',
        ]);

        if ($class->is($this->five)) {
            $ledger = app(FeeLedgerService::class);
            $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');
        }

        return $student;
    };

    /**
     * A role that may only look at these three pages - View, no Add, Edit,
     * Delete - and may not take money.
     */
    $this->viewer = function (): User {
        $role = Role::where('code', 'vice_principal')->firstOrFail();
        $permissions = app(PermissionService::class);
        $permissions->setMany($role, ['fees.dues', 'fees.concession', 'fees.rte'], true);
        $permissions->setMany($role, ['fees.collect', 'fees.concession.approve'], false);
        app(RoleAbilities::class)->forget();

        return User::factory()->create(['role_id' => $role->id]);
    };

    $this->rule = fn (string $code, bool $needsApproval = false): FeeConcession => app(FeeConcessionService::class)->save([
        'code' => $code, 'name' => ucfirst(strtolower($code)).' discount', 'amount' => 4000,
        'reason_code' => 'SIBLING', 'requires_approval' => $needsApproval, 'head_ids' => [],
    ]);
});

// ---------------------------------------------------------------- fee dues

describe('Fee dues', function () {
    it('walks through the views, the late boxes, the filters and the list', function () {
        ($this->enrol)('Aarav', $this->five, $this->a);

        $page = Livewire::test(FeeDues::class);

        expect(guideTargetsOnPage($page, 'fee-dues'))
            ->toBe(['dues-view', 'dues-aging', 'dues-filters', 'dues-list', 'dues-actions']);

        // Only the first row's Actions menu carries the mark.
        ($this->enrol)('Bhavya', $this->five, $this->b);
        $page = Livewire::test(FeeDues::class);
        expect(substr_count($page->html(), 'data-guide="dues-actions"'))->toBe(1);
    });

    it('skips the row buttons on an empty list', function () {
        $page = Livewire::test(FeeDues::class);

        guideTargetsOnPage($page, 'fee-dues', conditional: ['dues-actions']);
        $page->assertDontSeeHtml('data-guide="dues-actions"');
    });

    it('does not tell somebody who may not take money about Collect', function () {
        ($this->enrol)('Aarav', $this->five, $this->a);
        $this->actingAs(($this->viewer)());

        $page = Livewire::test(FeeDues::class);

        expect(guideTargetsOnPage($page, 'fee-dues'))
            ->toBe(['dues-view', 'dues-aging', 'dues-filters', 'dues-list', 'dues-actions']);
        // The Actions step does not name Collect, and the menu has no Collect.
        expect(collect($page->viewData('guide'))->last()['body'])->not->toContain('Collect');
        $page->assertDontSee(route('fees.collect', ['student' => Student::query()->value('id')]), false);
    });
});

// ------------------------------------------------------------ concessions

describe('Concessions', function () {
    it('opens step 1 with its own guide when there is no concession yet', function () {
        $page = Livewire::test(Concessions::class)->assertSet('tab', 'rules');

        // No row yet, so nothing to change or stop.
        expect(guideTargetsOnPage($page, 'concessions-types', conditional: ['concession-edit']))
            ->toBe(['concession-steps', 'concession-rules', 'concession-new', 'concession-edit', 'concession-next']);
    });

    it('points at the first row once there is a concession', function () {
        ($this->rule)('SIB');

        $page = Livewire::test(Concessions::class)->call('goToStep', 'rules');

        guideTargetsOnPage($page, 'concessions-types');
        expect(substr_count($page->html(), 'data-guide="concession-edit"'))->toBe(1);
    });

    it('walks through giving one in step 2', function () {
        ($this->rule)('SIB');

        $page = Livewire::test(Concessions::class)->call('goToStep', 'give');

        expect(guideTargetsOnPage($page, 'concessions-give'))
            ->toBe(['concession-steps', 'grant-filters', 'grant-student', 'grant-concession', 'grant-from', 'grant-give', 'concession-next']);
    });

    it('walks through approving and taking back in step 3', function () {
        $aarav = ($this->enrol)('Aarav', $this->five, $this->a);
        $bhavya = ($this->enrol)('Bhavya', $this->five, $this->b);
        $service = app(FeeConcessionService::class);
        $service->grant($aarav, ($this->rule)('SIB'), '2026-04-01');
        $service->grant($bhavya, ($this->rule)('STAFF', needsApproval: true), '2026-04-01');

        $page = Livewire::test(Concessions::class);

        expect(guideTargetsOnPage($page, 'concessions-check'))
            ->toBe(['concession-steps', 'concession-totals', 'concession-filters', 'concession-give', 'concession-approve', 'concession-revoke']);
        expect(substr_count($page->html(), 'data-guide="concession-approve"'))->toBe(1)
            ->and(substr_count($page->html(), 'data-guide="concession-revoke"'))->toBe(1);
    });

    it('swaps the guide when the step changes', function () {
        ($this->rule)('SIB');

        $page = Livewire::test(Concessions::class);
        $page->assertSeeHtml('guide:concessions-check');

        $page->call('goToStep', 'rules')->assertSeeHtml('guide:concessions-types')->assertDontSeeHtml('guide:concessions-check');
        $page->call('goToStep', 'give')->assertSeeHtml('guide:concessions-give')->assertDontSeeHtml('guide:concessions-types');
    });

    it('gives a viewer only what they can see, naming no button they lack', function () {
        $aarav = ($this->enrol)('Aarav', $this->five, $this->a);
        $bhavya = ($this->enrol)('Bhavya', $this->five, $this->b);
        $service = app(FeeConcessionService::class);
        $service->grant($aarav, ($this->rule)('SIB'), '2026-04-01');
        $service->grant($bhavya, ($this->rule)('STAFF', needsApproval: true), '2026-04-01');

        $page = Livewire::actingAs(($this->viewer)())->test(Concessions::class);

        expect(guideTargetsOnPage($page, 'concessions-check'))
            ->toBe(['concession-steps', 'concession-totals', 'concession-filters']);
        $page->assertDontSee('Give a concession')->assertDontSee('Press Approve')->assertDontSee('Press Revoke');

        $page->call('goToStep', 'rules');
        expect(guideTargetsOnPage($page, 'concessions-types'))
            ->toBe(['concession-steps', 'concession-rules', 'concession-next']);
        $page->assertDontSee('New concession')->assertDontSee('Press Edit')->assertDontSee('Press Retire');

        $page->call('goToStep', 'give');
        expect(guideTargetsOnPage($page, 'concessions-give'))
            ->toBe(['concession-steps', 'grant-none', 'concession-next']);
        $page->assertDontSee('Give a concession')->assertDontSee('Press Give.');
    });
});

// ------------------------------------- concessions step 2: picking a student

describe('Picking the student in step 2', function () {
    beforeEach(function () {
        $this->aarav = ($this->enrol)('Aarav', $this->five, $this->a);
        $this->bhavya = ($this->enrol)('Bhavya', $this->five, $this->b);
        $this->chirag = ($this->enrol)('Chirag', $this->six, $this->a);
        $this->sibling = ($this->rule)('SIB');
    });

    it('lists nobody until a class is chosen or a name is typed', function () {
        Livewire::test(Concessions::class)
            ->call('openGrant')
            ->assertSee('Choose a class, or type two letters of a name, to see the students.')
            ->assertDontSee('Aarav')
            ->assertDontSee('Chirag');
    });

    it('narrows the list by class, then by section, then by name', function () {
        $page = Livewire::test(Concessions::class)->call('openGrant');

        // Section waits for a class.
        $page->assertSee('Pick a class first')
            ->set('grantClass', $this->five->id)
            ->assertSee('Aarav')->assertSee('Bhavya')->assertDontSee('Chirag')
            // Class and section shown on each row.
            ->assertSee('V / A')->assertSee('V / B')
            ->set('grantSection', $this->b->id)
            ->assertSee('Bhavya')->assertDontSee('Aarav')->assertDontSee('Chirag')
            ->set('grantSearch', 'Aar')
            ->assertDontSee('Aarav')
            ->assertSee('No student of this session matches.');

        // A class that does not run the chosen section drops it.
        $page->set('grantSearch', '')
            ->set('grantClass', $this->six->id)
            ->assertSet('grantSection', null)
            ->assertSee('Chirag')->assertDontSee('Bhavya');
    });

    it('finds a name across classes, only this session’s students', function () {
        $old = AcademicSession::create([
            'school_id' => $this->school->id, 'name' => '2025-26',
            'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
        ]);
        $gone = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Chandni', 'last_name' => 'Rao', 'category_code' => 'GEN']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $old->id,
            'student_id' => $gone->id, 'school_class_id' => $this->six->id, 'status' => 'ACTIVE',
        ]);

        Livewire::test(Concessions::class)
            ->call('openGrant')
            ->set('grantSearch', 'Ch')
            ->assertSee('Chirag')
            ->assertDontSee('Chandni');
    });

    it('gives the concession to the student picked from the list', function () {
        $page = Livewire::test(Concessions::class)
            ->call('openGrant')
            ->set('grantClass', $this->five->id)
            ->set('grantSection', $this->b->id)
            ->call('chooseStudent', $this->bhavya->id)
            ->assertSet('grantStudentId', $this->bhavya->id)
            ->assertSee('Change')
            ->set('grantConcessionId', $this->sibling->id)
            ->call('grant')
            ->assertHasNoErrors()
            ->assertSet('tab', 'register');

        $grant = FeeConcessionGrant::query()->sole();
        expect((int) $grant->student_id)->toBe($this->bhavya->id)
            ->and((int) $grant->fee_concession_id)->toBe($this->sibling->id);

        // Opening the form again starts from nothing.
        $page->call('openGrant')
            ->assertSet('grantClass', null)
            ->assertSet('grantSection', null)
            ->assertSet('grantStudentId', null);
    });

    it('still refuses to give without a student', function () {
        Livewire::test(Concessions::class)
            ->call('openGrant')
            ->set('grantClass', $this->five->id)
            ->set('grantConcessionId', $this->sibling->id)
            ->call('grant')
            ->assertHasErrors(['grantStudentId']);

        expect(FeeConcessionGrant::query()->count())->toBe(0);
    });
});

// -------------------------------------------------------------- RTE claims

describe('RTE claims', function () {
    it('walks through an empty claim', function () {
        $page = Livewire::test(RteClaims::class);

        // "All sessions" lists only sessions with a claim or money received.
        expect(guideTargetsOnPage($page, 'rte-claims', conditional: ['rte-sessions', 'rte-student', 'rte-export']))
            ->toBe(['rte-filters', 'rte-figures', 'rte-received', 'rte-status', 'rte-adjust', 'rte-sessions', 'rte-list', 'rte-empty', 'rte-student', 'rte-export']);
        $page->assertDontSeeHtml('data-guide="rte-export"')
            ->assertDontSeeHtml('data-guide="rte-sessions"');
    });

    it('points at a student and the export once there is a claim', function () {
        $ravi = ($this->enrol)('Ravi', $this->five, $this->a, rte: true);
        $tuition = FeeDemand::where('student_id', $ravi->id)->where('fee_head_id', $this->tuition->id)
            ->orderBy('instalment_seq')->pluck('id')->map(fn ($id) => (int) $id)->all();
        app(RteService::class)->setCoverage($ravi, $tuition, $this->session->id);

        $page = Livewire::test(RteClaims::class)->assertSee('Ravi Sharma');

        guideTargetsOnPage($page, 'rte-claims', conditional: ['rte-empty']);
        $page->assertDontSeeHtml('data-guide="rte-empty"');
    });
});
