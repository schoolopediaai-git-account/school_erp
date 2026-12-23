<?php

use App\Livewire\Communication\NoticeBoard;
use App\Livewire\Fees\ClassFeeChart;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\Concessions;
use App\Livewire\Fees\FeeHeadDrawer;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Livewire\Fees\FeeSetup;
use App\Livewire\Fees\InstalmentDrawer;
use App\Livewire\Fees\LateFeeRule;
use App\Livewire\Fees\StudentLedger;
use App\Livewire\Fees\TickGroups;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeConcession;
use App\Models\FeeGroup;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeChartClassService;
use App\Services\FeeConcessionService;
use App\Services\FeeGroupService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\NoticeService;
use App\Services\PermissionService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Whatever a person may not do, they do not see (owner, 2026-09-22). A role
| with View only on the notice board and the fee pages gets the pages without
| a single Add, Edit or Delete control; admin gets all of them.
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

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $role = Role::where('code', 'vice_principal')->firstOrFail();
    app(PermissionService::class)->setMany($role, ['notices.manage', 'fees.setup', 'fees.collect', 'fees.concession'], true);
    app(RoleAbilities::class)->forget();
    $this->viewer = User::factory()->create(['role_id' => $role->id]);

    // One of each thing the pages act on.
    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'first_name' => 'Aarav', 'last_name' => 'Sharma', 'category_code' => 'GEN',
    ]);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE',
    ]);
    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assignByScope($this->student, '2026-04-01'), '2026-04-01');

    $concessions = app(FeeConcessionService::class);
    $this->rule = $concessions->save([
        'code' => 'SIB', 'name' => 'Sibling discount', 'amount' => 2000, 'cap_amount' => '',
        'reason_code' => 'SIBLING', 'requires_approval' => true, 'head_ids' => [],
    ]);
    $concessions->grant($this->student, $this->rule, '2026-04-01', reason: 'Elder sister in IX');

    $notices = app(NoticeService::class);
    $notices->publish($notices->save(['title' => 'Sports day moved']), $this->admin->id);
    $notices->save(['title' => 'Draft about fees']);
});

it('shows a viewer the notice board without writing, changing or removing', function () {
    Livewire::actingAs($this->viewer)->test(NoticeBoard::class)
        ->assertSee('Sports day moved')
        ->assertDontSee('Write a notice')
        ->assertDontSee('wire:click="publish(', false)
        ->assertDontSee('Pin to the top')
        ->assertDontSee('Take it down')
        ->assertDontSee('wire:click="delete(', false)
        ->assertDontSee('wire:click="edit(', false);

    // A shared ?editing= link does not open the form for them either.
    Livewire::actingAs($this->viewer)->withQueryParams(['editing' => 0])->test(NoticeBoard::class)
        ->call('compose')
        ->assertDontSee('Save as a draft');
});

it('shows admin every notice board control', function () {
    Livewire::test(NoticeBoard::class)
        ->assertSee('Write a notice')
        ->assertSee('wire:click="publish(', false)
        ->assertSee('Pin to the top')
        ->assertSee('Take it down')
        ->assertSee('wire:click="delete(', false)
        ->call('compose')
        ->assertSee('Save as a draft');
});

it('shows a viewer fee setup read-only: the chart, its drawers and the groups given by ticks', function () {
    hfGroup();
    $tuition = hfChart();

    Livewire::actingAs($this->viewer)->test(FeeSetup::class)
        ->assertSeeHtml('dusk="open-settings"')
        ->assertDontSeeHtml('dusk="show-me-how"')
        ->assertDontSee('Fill from Excel');

    Livewire::actingAs($this->viewer)->test(ClassFeeChart::class)
        ->assertSee('Tuition')
        ->assertSee('changing fees needs the Edit permission')
        ->assertSee('readOnly: true', false)
        ->assertSee('removable: false', false)
        ->assertDontSeeHtml('dusk="add-fee-head"')
        ->assertDontSeeHtml('dusk="add-instalment"')
        ->assertDontSeeHtml('dusk="add-class"')
        ->assertDontSeeHtml('dusk="chart-save"')
        ->assertDontSeeHtml('dusk="open-class-fees"')
        ->assertDontSeeHtml('dusk="head-'.$tuition.'"')
        ->assertDontSeeHtml('dusk="head-remove-'.$tuition.'"');

    Livewire::actingAs($this->viewer)->test(FeeHeadDrawer::class)
        ->call('openHead', $tuition)
        ->assertSee('Tuition')
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="head-save"')
        ->assertDontSeeHtml('dusk="head-remove"');

    Livewire::actingAs($this->viewer)->test(InstalmentDrawer::class)
        ->call('openFor', $tuition)
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="instalment-save"')
        ->assertDontSeeHtml('dusk="instalment-add"')
        ->assertDontSeeHtml('dusk="instalment-remove-0"');

    Livewire::actingAs($this->viewer)->test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="save-mid-year"')
        ->assertDontSeeHtml('dusk="preview-mid-year"');

    Livewire::actingAs($this->viewer)->test(LateFeeRule::class)
        ->assertSeeHtml('<fieldset disabled')
        ->assertDontSeeHtml('dusk="save-fine"');

    Livewire::actingAs($this->viewer)->test(TickGroups::class)
        ->assertSee('CLASS (I-V) FEE')
        ->assertDontSee('Add group')
        ->assertDontSee('Delete group')
        ->assertDontSee('Every fee head is in this group.')
        ->assertDontSee('Add a head')
        ->assertDontSee('$wire.setGroupHeadAmount(', false)
        ->assertDontSee('$wire.renameGroup(', false)
        ->assertDontSee('wire:click="removeGroupHead(', false);
});

it('shows admin every fee setup control', function () {
    hfGroup();
    $tuition = hfChart();

    Livewire::test(FeeSetup::class)
        ->assertSeeHtml('dusk="open-settings"')
        ->assertSeeHtml('dusk="show-me-how"')
        ->assertSee('Fill from Excel');

    Livewire::test(ClassFeeChart::class)
        ->assertSee('Tuition')
        ->assertDontSee('changing fees needs the Edit permission')
        ->assertSee('readOnly: false', false)
        ->assertSee('removable: true', false)
        ->assertSeeHtml('dusk="add-fee-head"')
        ->assertSeeHtml('dusk="add-instalment"')
        ->assertSeeHtml('dusk="chart-save"')
        ->assertSeeHtml('dusk="open-class-fees"')
        ->assertSeeHtml('dusk="head-'.$tuition.'"')
        ->assertSeeHtml('dusk="head-remove-'.$tuition.'"');

    Livewire::test(FeeHeadDrawer::class)
        ->call('openHead', $tuition)
        ->assertDontSeeHtml('<fieldset disabled')
        ->assertSeeHtml('dusk="head-save"')
        ->assertSeeHtml('dusk="head-remove"');

    // Students are billed on this plan already, but nothing is collected:
    // an instalment can still be added or taken out (the bills are worked
    // out again, after a confirm), and a date can move.
    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition)
        ->assertSeeHtml('dusk="plan-billed"')
        ->assertDontSeeHtml('<fieldset disabled')
        ->assertSeeHtml('dusk="instalment-save"')
        ->assertSeeHtml('dusk="instalment-add"');

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertDontSeeHtml('<fieldset disabled')
        ->assertSeeHtml('dusk="save-mid-year"')
        ->assertSeeHtml('dusk="preview-mid-year"');

    Livewire::test(LateFeeRule::class)
        ->assertDontSeeHtml('<fieldset disabled')
        ->assertSeeHtml('dusk="save-fine"');

    Livewire::test(TickGroups::class)
        ->assertSee('Add group')
        ->assertSee('Delete group')
        // Its one head is in the group already; the Add a head box says so.
        ->assertSee('Every fee head is in this group.')
        ->assertSee('$wire.setGroupHeadAmount(', false)
        ->assertSee('$wire.renameGroup(', false)
        ->assertSee('wire:click="removeGroupHead(', false);
});

it('still refuses a viewer on the server on fee setup', function () {
    hfGroup();
    $tuition = hfChart();

    Livewire::actingAs($this->viewer)->test(FeeHeadDrawer::class)
        ->call('openHead', $tuition)
        ->set('form.name', 'Renamed')
        ->call('save');

    Livewire::actingAs($this->viewer)->test(TickGroups::class)
        ->set('newGroupName', 'BUS ROUTE 1')
        ->call('addGroup');

    expect(FeeHead::find($tuition)->name)->toBe('Tuition')
        ->and(FeeGroup::query()->where('name', 'BUS ROUTE 1')->exists())->toBeFalse();
});

it('lets a viewer look up dues at the counter but not take money', function () {
    Livewire::actingAs($this->viewer)->test(CollectFees::class)
        ->set('search', 'Aarav')
        ->assertSee('Aarav')
        ->assertDontSee('wire:click="collectFor(', false)
        ->call('choose', $this->student->id)
        ->assertSee('Assigned fees and dues')
        ->assertDontSee('Collect &amp; issue receipt', false)
        ->assertDontSee('Take the payment')
        // Even asked for directly, the collect panel does not open for them.
        ->call('showPanel', 'collect')
        ->assertDontSee('Take the payment')
        ->assertDontSee('Collect &amp; issue receipt', false);
});

it('gives admin the Collect button and the pay panel', function () {
    Livewire::test(CollectFees::class)
        ->set('search', 'Aarav')
        ->assertSee('wire:click="collectFor(', false)
        ->call('collectFor', $this->student->id)
        ->assertSee('Take the payment')
        // Tick the months, type the amount, Collect (owner, 2026-11-18).
        ->call('selectAll', true)
        ->assertSee('Amount to pay')
        ->assertSee('Collect &amp; issue receipt', false);
});

it('shows a viewer concessions without grant, approve, revoke, new, edit or retire', function () {
    Livewire::actingAs($this->viewer)->test(Concessions::class)
        ->assertSee('Aarav')
        ->assertDontSee('Give a concession')
        ->assertDontSee('wire:click="approve(', false)
        ->set('tab', 'rules')
        ->assertSee('Sibling discount')
        ->assertDontSee('New concession')
        ->assertDontSee('wire:click="editRule(', false)
        ->assertDontSee('wire:click="retireRule(', false)
        // A form left open by URL state does not render for them.
        ->set('showForm', true)
        ->assertDontSee('wire:click="saveRule"', false);
});

it('shows admin every concession control', function () {
    Livewire::test(Concessions::class)
        ->assertSee('Give a concession')
        ->assertSee('wire:click="approve(', false)
        ->set('tab', 'rules')
        ->assertSee('New concession')
        ->assertSee('wire:click="editRule(', false)
        ->assertSee('wire:click="retireRule(', false);
});

it('keeps the ledger relief buttons behind their own abilities', function () {
    Livewire::actingAs($this->viewer)->test(StudentLedger::class, ['student' => $this->student])
        ->assertDontSee('wire:click="start(', false);

    // Relief is not a page action: admin does not get it by default, the
    // super admin always does.
    $super = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    Livewire::actingAs($super)->test(StudentLedger::class, ['student' => $this->student])
        ->assertSee("wire:click=\"start('adjust'", false)
        ->assertSee("wire:click=\"start('writeoff')\"", false);
});

it('still refuses a viewer on the server', function () {
    Livewire::actingAs($this->viewer)->test(Concessions::class)
        ->call('retireRule', $this->rule->id);

    expect(FeeConcession::find($this->rule->id)->is_active)->toBeTrue();
});

/**
 * Tuition on the class fee chart: its head falls due on the quarterly plan,
 * and Class V is on the chart. Returns the Tuition head's id.
 */
function hfChart(): int
{
    $tuition = FeeHead::where('code', 'TUI')->firstOrFail();
    $tuition->forceFill(['fee_plan_id' => FeePlan::where('code', 'QTR')->value('id')])->save();

    app(FeeChartClassService::class)->add([test()->five->id], test()->session);

    return (int) $tuition->id;
}

/** A fee group with Tuition in it and no class: a group given by ticks. */
function hfGroup(): void
{
    $groups = app(FeeGroupService::class);
    $groups->setGroupHead($groups->saveGroup(['name' => 'CLASS (I-V) FEE']), (int) FeeHead::where('code', 'TUI')->value('id'), 12000);
}
