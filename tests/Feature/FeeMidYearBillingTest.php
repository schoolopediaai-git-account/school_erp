<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\FeeSettingsDrawer;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeStructureVersion;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\MidYearBillingService;
use App\Services\RteService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Where a mid-year admission's bill starts (owner, 2026-10-06;
| docs/design/fees-mid-year-billing.md): the setting and its Apply button on
| Fee setup, and what Apply does to a line the government pays (RTE).
|
| Class V, quarterly (20 Apr, 20 Jul, 20 Oct, 20 Jan), Tuition 40,000 a year
| and Transport 8,000. Today is 5 Oct 2026.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-05 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->firstOrFail();
    $this->fees = app(FeeStructureService::class);
    $this->feeLedger = app(FeeLedgerService::class);
    $this->rte = app(RteService::class);

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->tuition = $this->fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $this->fees->saveHead(['code' => 'TRN', 'name' => 'Transport', 'kind_code' => 'TRANSPORT']);

    $plan = $this->fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $this->fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $this->fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $this->version = $this->fees->draftVersion($structure, '2026-04-01');
    $this->fees->setLines($this->version, [
        ['head_code' => 'TUI', 'amount' => 40000],
        ['head_code' => 'TRN', 'amount' => 8000],
    ]);
    $this->fees->setScopes($this->version, [['school_class_id' => $this->five->id]]);
    $this->fees->publish($this->version);

    $this->admit = function (string $on, bool $rte = false, string $name = 'Ravi'): Student {
        $student = Student::factory()->admittedOn($on)->create([
            'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Kumar',
            'category_code' => 'GEN', 'is_rte' => $rte,
        ]);

        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE',
        ]);

        $this->feeLedger->raiseDemands($this->feeLedger->assign($student, FeeStructureVersion::findOrFail($this->version->id)), '2026-10-05');

        return $student;
    };

    $this->tuitionLine = fn (Student $s, int $seq) => FeeDemand::where('student_id', $s->id)
        ->where('fee_head_id', $this->tuition->id)->where('instalment_seq', $seq)->firstOrFail();

    $this->claimed = fn (Student $s) => round(-1 * (float) FeeLedgerEntry::query()
        ->where('student_id', $s->id)->where('type', FeeLedgerEntry::RTE_TRANSFER)
        ->whereDoesntHave('reversedBy')->sum('amount'), 2);
});

// --------------------------------------------------------------------- RTE

it('cancels an RTE line on a switch back to the joining instalment: transfer reversed with its voucher, tick gone', function () {
    app(MidYearBillingService::class)->save(FeeRules::MID_YEAR_FROM_SESSION_START);

    $child = ($this->admit)('2026-10-03', rte: true);
    $q1 = ($this->tuitionLine)($child, 1);
    $q2 = ($this->tuitionLine)($child, 2);
    $q3 = ($this->tuitionLine)($child, 3);
    $q4 = ($this->tuitionLine)($child, 4);
    $this->rte->setCoverage($child, [$q1->id, $q2->id, $q3->id, $q4->id], $this->session->id);

    expect(($this->claimed)($child))->toEqual(40000.0)
        ->and($q1->due_date->toDateString())->toBe('2026-10-03');

    app(MidYearBillingService::class)->save(FeeRules::MID_YEAR_FROM_JOINING);
    $preview = app(MidYearBillingService::class)->preview();

    expect($preview['rows'][0])->toMatchArray(['removed_lines' => 4, 'rte_lines' => 2, 'removed' => 24000.0]);

    $done = app(MidYearBillingService::class)->apply();

    expect($done)->toMatchArray(['removed_lines' => 4, 'removed' => 24000.0, 'refused' => []])
        ->and($q1->refresh()->status)->toBe(FeeDemand::CANCELLED)
        ->and($q2->refresh()->status)->toBe(FeeDemand::CANCELLED)
        // The ticks of the cancelled lines are gone; October and January keep theirs.
        ->and($this->rte->coveredDemandIds($child, $this->session->id))->toEqualCanonicalizing([$q3->id, $q4->id])
        ->and(($this->claimed)($child))->toEqual(20000.0)
        // A claim is not in the books, so there is nothing to reverse there.
        ->and(Voucher::query()->where('source_type', 'fee_rte')->count())->toBe(0)
        // Nothing owed by the parent on a cancelled line.
        ->and(round((float) FeeLedgerEntry::where('fee_demand_id', $q1->id)->sum('amount'), 2))->toBe(0.0);

    // Twice: nothing moves.
    $entries = FeeLedgerEntry::count();
    expect(app(MidYearBillingService::class)->apply())->toMatchArray(['students' => 0])
        ->and(FeeLedgerEntry::count())->toBe($entries);
});

it('keeps the RTE tick on a line whose due date is corrected', function () {
    // Typed in as 25 October: the October quarter falls due that day.
    $child = ($this->admit)('2026-10-25', rte: true);
    $q3 = ($this->tuitionLine)($child, 3);
    $this->rte->setCoverage($child, [$q3->id], $this->session->id);
    expect($q3->due_date->toDateString())->toBe('2026-10-25');

    $child->update(['admission_date' => '2026-10-03']);
    $result = $this->feeLedger->rebillForAdmissionChange($child->refresh(), 'Admission date corrected');

    expect($result['redated_lines'])->toBeGreaterThanOrEqual(1)
        ->and($q3->refresh()->due_date->toDateString())->toBe('2026-10-20')
        ->and($this->rte->coveredDemandIds($child, $this->session->id))->toBe([$q3->id])
        ->and(($this->claimed)($child))->toEqual(10000.0);
});

// ------------------------------------------------------------------ screen

it('saves the mid-year setting in Fee setup settings, and refuses a value the code does not know', function () {
    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSee('Mid-year admissions')
        ->assertSee('From the instalment they join in')
        ->assertSet('midYearFrom', FeeRules::MID_YEAR_FROM_JOINING)
        ->set('midYearFrom', FeeRules::MID_YEAR_FROM_SESSION_START)
        ->assertSee('Not saved yet')
        ->call('saveBillingRule')
        ->assertHasNoErrors()
        ->assertDispatched('toast')
        ->assertDontSee('Not saved yet');

    expect(FeeBillingRule::current()->mid_year_from)->toBe(FeeRules::MID_YEAR_FROM_SESSION_START);

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSet('midYearFrom', FeeRules::MID_YEAR_FROM_SESSION_START)
        ->set('midYearFrom', 'WHENEVER')
        ->call('saveBillingRule')
        ->assertHasErrors('midYearFrom');

    expect(FeeBillingRule::query()->value('mid_year_from'))->toBe(FeeRules::MID_YEAR_FROM_SESSION_START);
});

it('opens the preview from the button, and Apply writes what it showed', function () {
    $child = ($this->admit)('2026-10-03', name: 'Meera');
    ($this->admit)('2026-03-10', name: 'Old');

    $screen = Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->set('midYearFrom', FeeRules::MID_YEAR_FROM_SESSION_START)
        // Unsaved: Apply uses the saved setting, so it asks for a save first.
        ->call('previewMidYear')
        ->assertSet('midYearPreviewOpen', false)
        ->assertDispatched('toast')
        ->call('saveBillingRule')
        ->call('previewMidYear')
        ->assertSet('midYearPreviewOpen', true)
        ->assertSee('Meera Kumar')
        ->assertDontSee('Old Kumar')
        ->assertSee('24,000.00');

    // The preview wrote nothing.
    expect(FeeDemand::where('student_id', $child->id)->where('instalment_seq', 1)->exists())->toBeFalse();

    // The preview sits in the settings drawer: Back returns to the settings.
    $screen->assertSeeHtml('dusk="mid-year-table"')
        ->assertSeeHtml('dusk="apply-mid-year"')
        ->call('closeMidYearPreview')
        ->assertSet('midYearPreviewOpen', false)
        ->assertSeeHtml('dusk="save-mid-year"')
        ->assertDontSeeHtml('dusk="mid-year-table"')
        ->call('previewMidYear')
        ->assertSet('midYearPreviewOpen', true);

    $screen->call('applyMidYear')
        ->assertSet('midYearPreviewOpen', false)
        ->assertDispatched('toast');

    expect(FeeDemand::where('student_id', $child->id)->where('status', '!=', FeeDemand::CANCELLED)->count())->toBe(8)
        ->and($this->feeLedger->balanceOf($child, $this->session->id))->toBe(48000.0);

    // Opened again: nothing left to change.
    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->call('previewMidYear')
        ->assertSee('Nothing to change');
});

it('refuses the setting, the preview and Apply without fees.setup:edit', function () {
    $child = ($this->admit)('2026-10-03');
    app(MidYearBillingService::class)->save(FeeRules::MID_YEAR_FROM_SESSION_START);

    $role = Role::query()->where('code', 'clerk')->firstOrFail();
    RoleAbility::query()->insert([
        ['role_id' => $role->id, 'ability' => 'fees.setup', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $role->forceFill(['abilities_configured_at' => now()])->save();
    app(RoleAbilities::class)->forget();

    $this->actingAs($this->userWithRole('clerk'));

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertSee('Mid-year admissions')
        ->assertDontSee('dusk="preview-mid-year"', false)
        ->set('midYearFrom', FeeRules::MID_YEAR_FROM_JOINING)
        ->call('saveBillingRule')
        ->assertDispatched('toast')
        ->call('previewMidYear')
        ->assertSet('midYearPreviewOpen', false)
        ->call('applyMidYear');

    expect(FeeBillingRule::current()->mid_year_from)->toBe(FeeRules::MID_YEAR_FROM_SESSION_START)
        ->and(FeeDemand::where('student_id', $child->id)->count())->toBe(4);
});

it('offers no Apply on a closed session', function () {
    $this->session->forceFill(['is_locked' => true])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(FeeSettingsDrawer::class)
        ->call('openSettings')
        ->assertDontSee('dusk="preview-mid-year"', false)
        ->call('previewMidYear')
        ->assertSet('midYearPreviewOpen', false);

    expect(fn () => app(MidYearBillingService::class)->apply())->toThrow(DomainRefusal::class);
});
