<?php

use App\Livewire\Fees\FeeHeadDrawer;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\FeeSheetImport;
use App\Livewire\Fees\GiveFees;
use App\Livewire\Fees\InstalmentDrawer;
use App\Livewire\Fees\PickHeadStudents;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeGroupClass;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeChartService;
use App\Services\FeeGroupService;
use App\Services\FeeSheetService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| "Show me how" in Student fees → Fee setup: the Late fee and Who pays what
| tabs, Fees from Excel, Give fees to students, and the drawers opened from
| the class fee chart (+ Fee head, + Instalment, Settings, Pick students).
| Every page or drawer hands its view a walk-through, shows its button, and
| every balloon points at something that is really there. A step about a
| button the role cannot press is left out.
|
| A drawer's guide answers only its own button (`:only`), so the page's
| walk-through and the drawer's never run at once.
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
    $this->school = School::create(['name' => 'St. Joseph First Step School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    FeeBillingRule::forget();

    $this->one = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'I', 'name' => 'Class I', 'sequence' => 10]);

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id'), 'name' => 'Meera']));

    $this->fees = app(FeeStructureService::class);
    $this->groups = app(FeeGroupService::class);

    $this->quarterly = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($this->quarterly, $this->session, '2026-04-10');
    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION', 'sort_order' => 2, 'amount' => 27600, 'fee_plan_id' => $this->quarterly->id]);

    // Class I on the chart: a group linked to it with the tuition fee.
    $this->group = $this->groups->saveGroup(['name' => 'Class I Fee']);
    $this->groups->setGroupHead($this->group, $this->tuition->id, 27600);
    FeeGroupClass::create(['fee_group_id' => $this->group->id, 'school_class_id' => $this->one->id]);
    $this->group = $this->group->fresh();

    $this->travelTo('2026-09-01 10:00:00');
});

function pgfsStudent(SchoolClass $class, string $first): Student
{
    $student = Student::factory()->admittedOn('2024-04-01')->create([
        'school_id' => test()->school->id, 'first_name' => $first, 'last_name' => 'Test', 'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->session->id,
        'student_id' => $student->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);

    return $student;
}

/** A clerk who holds only these abilities. */
function pgfsClerk(array $abilities): User
{
    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->where('role_id', $role->id)->delete();
    RoleAbility::query()->insert(array_map(fn (string $a) => ['role_id' => $role->id, 'ability' => $a, 'created_at' => now(), 'updated_at' => now()], $abilities));
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(SchoolContext::class)->forget();
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

/** The class-wise fee sheet as Excel writes it: one row for Class I, or one for a class that does not exist. */
function pgfsSheet(bool $wrongClass = false): UploadedFile
{
    $columns = app(FeeSheetService::class)->columns(test()->session);
    $path = tempnam(sys_get_temp_dir(), 'pgfs').'.xlsx';

    Sheet::write($path, 'Class fees', ['Class', ...array_column($columns, 'label')], [
        [$wrongClass ? 'Class 99' : 'Class I', ...array_fill(0, count($columns), 9000)],
    ]);

    return UploadedFile::fake()->createWithContent('fees.xlsx', (string) file_get_contents($path));
}

// ------------------------------------------------------- Who pays what tab

describe('Who pays what', function () {
    it('walks through the numbers, the filters, the list and its actions', function () {
        $asha = pgfsStudent($this->one, 'Asha');
        $this->groups->giveToStudents($this->session, $this->group, [$asha->id], $this->one->id);

        $page = Livewire::withQueryParams(['tab' => 'overview'])->test(FeeSetup::class);

        expect(guideTargetsOnPage($page, 'fee-setup-overview', conditional: ['overview-give']))
            ->toBe(['overview-totals', 'overview-give', 'overview-filters', 'overview-table', 'overview-actions', 'overview-bulk', 'overview-export']);
        $page->assertSeeHtml('dusk="show-me-how"')->assertDontSeeHtml('data-guide="overview-give"');

        // Only the first row's menu carries the marker.
        expect(substr_count($page->html(), 'data-guide="overview-actions"'))->toBe(1);
    });

    it('points at Give fees when nobody has fees yet', function () {
        pgfsStudent($this->one, 'Asha');

        $page = Livewire::withQueryParams(['tab' => 'overview'])->test(FeeSetup::class);

        guideTargetsOnPage($page, 'fee-setup-overview', conditional: ['overview-table', 'overview-actions', 'overview-bulk', 'overview-export']);
        $page->assertDontSeeHtml('data-guide="overview-table"');
    });

    it('tells someone who cannot take a fee off only about collecting and giving', function () {
        $this->actingAs(pgfsClerk(['fees.setup', 'fees.collect']));

        $page = Livewire::withQueryParams(['tab' => 'overview'])->test(FeeSetup::class);

        $body = collect($page->viewData('guide'))->firstWhere('target', '[data-guide="overview-actions"]')['body'];
        expect($body)->not->toContain('taken off');
    });
});

// -------------------------------------------------------- Class fee chart

describe('Class fee chart', function () {
    it('walks through the chart, its shortcuts and New fee chart', function () {
        $page = Livewire::test(FeeSetup::class);

        // Add class shows only while a class is left to add.
        expect(guideTargetsOnPage($page, 'fee-setup-chart', conditional: ['add-class']))
            ->toBe(['chart', 'new-chart', 'add-head', 'add-instalment', 'add-class', 'save', 'settings']);
        $page->assertDontSeeHtml('data-guide="chart-switch"');
    });

    it('points at the switcher once there are two fee charts', function () {
        $charts = app(FeeChartService::class);
        $charts->first();
        $charts->create('Senior');

        $page = Livewire::test(FeeSetup::class);

        expect(guideTargetsOnPage($page, 'fee-setup-chart', conditional: ['add-class']))
            ->toBe(['chart', 'chart-switch', 'new-chart', 'add-head', 'add-instalment', 'add-class', 'save', 'settings']);
    });

    it('leaves New fee chart out for someone who cannot add', function () {
        $this->actingAs(pgfsClerk(['fees.setup', 'fees.setup:edit']));

        $page = Livewire::test(FeeSetup::class);

        expect(guideTargetsOnPage($page, 'fee-setup-chart', conditional: ['add-class', 'add-head']))
            ->not->toContain('new-chart');
        $page->assertDontSeeHtml('data-guide="new-chart"');
    });
});

// --------------------------------------------------------------- Late fee

describe('Late fee', function () {
    it('walks through the rule, saving it and the dates it starts on', function () {
        $page = Livewire::withQueryParams(['tab' => 'fine'])->test(FeeSetup::class);

        // The example shows only once a rule charges something.
        expect(guideTargetsOnPage($page, 'fee-setup-late-fee', conditional: ['late-example']))
            ->toBe(['late-intro', 'late-how', 'late-example', 'late-save', 'late-dates']);
        $page->assertSeeHtml('dusk="show-me-how"');
    });

    it('leaves Save out for someone who can only look', function () {
        $this->actingAs(pgfsClerk(['fees.setup']));

        $page = Livewire::withQueryParams(['tab' => 'fine'])->test(FeeSetup::class);

        expect(guideTargetsOnPage($page, 'fee-setup-late-fee', conditional: ['late-example']))
            ->toBe(['late-intro', 'late-how', 'late-example', 'late-dates']);
        $page->assertDontSeeHtml('data-guide="late-save"');
    });

    it('swaps the walk-through with the tab', function () {
        Livewire::test(FeeSetup::class)
            ->assertSeeHtml('guide:fee-setup-chart')
            ->call('showTab', FeeSetup::TAB_FINE)
            ->assertSeeHtml('guide:fee-setup-late-fee')
            ->assertDontSeeHtml('guide:fee-setup-chart')
            ->call('showTab', FeeSetup::TAB_OVERVIEW)
            ->assertSeeHtml('guide:fee-setup-overview')
            ->assertDontSeeHtml('guide:fee-setup-late-fee');
    });
});

// --------------------------------------------------------- Fees from Excel

describe('Fees from Excel', function () {
    it('walks through the template, the file and the check', function () {
        $page = Livewire::test(FeeSheetImport::class);

        expect(guideTargetsOnPage($page, 'fee-sheet-import'))
            ->toBe(['import-how', 'import-template', 'import-file', 'import-check']);
    });

    it('walks through the mistakes to fix', function () {
        $page = Livewire::test(FeeSheetImport::class)->set('file', pgfsSheet(wrongClass: true))->call('check');

        $page->assertSee('Nothing was imported.');
        expect(guideTargetsOnPage($page, 'fee-sheet-import-problems'))
            ->toBe(['import-problems', 'import-fix', 'import-again']);
        expect(substr_count($page->html(), 'data-guide="import-fix"'))->toBe(1);
    });

    it('walks through the preview and Save', function () {
        $page = Livewire::test(FeeSheetImport::class)->set('file', pgfsSheet())->call('check');

        $page->assertSee('Check before saving');
        expect(guideTargetsOnPage($page, 'fee-sheet-import-preview'))
            ->toBe(['import-counts', 'import-preview', 'import-save', 'import-start-over']);
    });

    it('offers no walk-through on a closed session', function () {
        $this->session->update(['is_locked' => true]);
        app(SchoolContext::class)->forget();

        Livewire::test(FeeSheetImport::class)
            ->assertSee('session is closed')
            ->assertViewHas('guide', [])
            ->assertDontSeeHtml('dusk="show-me-how"');
    });
});

// ------------------------------------------------- Assign fees to students

describe('Assign fees to students', function () {
    it('walks through the filters, the fees, the list and Save', function () {
        pgfsStudent($this->one, 'Asha');

        $page = Livewire::withQueryParams(['classes' => (string) $this->one->id])->test(GiveFees::class);

        expect(guideTargetsOnPage($page, 'give-fees-2'))
            ->toBe(['give-filters', 'give-fees', 'give-students', 'give-save']);
    });

    it('leaves Save out for someone who can only look', function () {
        pgfsStudent($this->one, 'Asha');
        $this->actingAs(pgfsClerk(['fees.setup']));

        $page = Livewire::withQueryParams(['classes' => (string) $this->one->id])->test(GiveFees::class);

        expect(guideTargetsOnPage($page, 'give-fees-2'))
            ->toBe(['give-filters', 'give-fees', 'give-students']);
    });

    it('offers no walk-through until a class is picked', function () {
        Livewire::test(GiveFees::class)
            ->assertSee('Pick a class to see its students')
            ->assertViewHas('guide', [])
            ->assertDontSeeHtml('dusk="show-me-how"');
    });
});

// ------------------------------------------------------------- the drawers

describe('Fee setup drawers', function () {
    it('walks through adding a fee head, with its own button', function () {
        $drawer = Livewire::test(FeeHeadDrawer::class)->assertDontSeeHtml('guide:fee-head-drawer')->call('openHead');

        expect(guideTargetsOnPage($drawer, 'fee-head-drawer'))
            ->toBe(['head-name', 'head-kind', 'head-who-pays', 'head-plan', 'head-save', 'head-existing']);
        $drawer->assertSeeHtml('dusk="show-me-how-head"');
    });

    it('points at Remove on a head that exists', function () {
        $drawer = Livewire::test(FeeHeadDrawer::class)->call('openHead', $this->tuition->id);

        expect(guideTargetsOnPage($drawer, 'fee-head-drawer'))
            ->toBe(['head-name', 'head-kind', 'head-who-pays', 'head-plan', 'head-save', 'head-remove']);
    });

    it('walks through a plan\'s instalments and saving the dates', function () {
        $drawer = Livewire::test(InstalmentDrawer::class)->call('openFor', $this->tuition->id);

        expect(guideTargetsOnPage($drawer, 'instalment-drawer'))
            ->toBe(['instalment-head', 'instalment-rows', 'instalment-add', 'instalment-save', 'instalment-cancel']);
        $drawer->assertSeeHtml('dusk="show-me-how-instalments"');
    });

    it('leaves changing the dates out for someone who can only look', function () {
        $this->actingAs(pgfsClerk(['fees.setup']));

        $drawer = Livewire::test(InstalmentDrawer::class)->call('openFor', $this->tuition->id);

        expect(guideTargetsOnPage($drawer, 'instalment-drawer'))
            ->toBe(['instalment-head', 'instalment-rows', 'instalment-cancel']);
    });

    it('walks through the mid-year setting', function () {
        $drawer = Livewire::test(FeeSettingsDrawer::class)->call('openSettings');

        expect(guideTargetsOnPage($drawer, 'fee-settings'))
            ->toBe(['mid-year', 'settings-choice', 'settings-save', 'settings-apply', 'collect-order', 'defaulter-rule', 'concession-limit', 'settings-rte']);
        $drawer->assertSeeHtml('dusk="show-me-how-settings"');
    });

    it('walks through applying the setting to existing mid-year admissions', function () {
        $drawer = Livewire::test(FeeSettingsDrawer::class)->call('openSettings')->call('previewMidYear');

        // Nobody joined mid-year here, so nothing would change: no totals,
        // no table, no Apply.
        expect(guideTargetsOnPage($drawer, 'fee-settings-apply', conditional: ['apply-totals', 'apply-table', 'apply-confirm']))
            ->toBe(['apply-summary', 'apply-totals', 'apply-table', 'apply-confirm', 'apply-back']);
    });

    it('walks through picking the students who pay a chosen fee', function () {
        $bus = $this->fees->saveHead(['code' => 'BUS_FEE', 'name' => 'Bus Fee', 'kind_code' => 'TRANSPORT', 'applies_to_code' => FeeHead::FOR_CHOSEN, 'amount' => 8000, 'fee_plan_id' => $this->quarterly->id]);
        pgfsStudent($this->one, 'Asha');

        $drawer = Livewire::test(PickHeadStudents::class, ['headId' => $bus->id]);

        // Before a class is picked there is no list to tick on.
        guideTargetsOnPage($drawer, 'pick-head-students', conditional: ['pick-all']);
        $drawer->assertSeeHtml('dusk="show-me-how-pick"');

        $drawer->set('class', $this->one->id);

        expect(guideTargetsOnPage($drawer, 'pick-head-students'))
            ->toBe(['pick-find', 'pick-tick', 'pick-all', 'pick-save', 'pick-notes']);
    });
});
