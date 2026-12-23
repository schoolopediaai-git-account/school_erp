<?php

use App\Livewire\Reports\FeeConcessionReport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionReportService;
use App\Services\FeeConcessionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
| Concessions and waivers report: concessions from the list and at the
| counter, fees and late fees waived off - each shown as what was given,
| reversed entries netted out, the same figures on the screen and in the files.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-10-14 10:00:00');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->five->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $admin = Role::where('code', 'super_admin')->value('id');
    $this->admin = User::factory()->create(['name' => 'Accounts Clerk', 'role_id' => $admin]);
    $this->counter = User::factory()->create(['name' => 'Counter Two', 'role_id' => $admin]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'ALL', 'name' => 'Whole school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);
    $this->tuition = FeeHead::where('code', 'TUI')->firstOrFail();

    $ledger = app(FeeLedgerService::class);
    $this->ledger = $ledger;
    $enrol = function (string $first, SchoolClass $class, Section $section) use ($ledger) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Das', 'category_code' => 'GEN',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $class->id, 'section_id' => $section->id,
            'status' => 'ACTIVE',
        ]);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->asha = $enrol('Asha', $this->five, $this->a);   // V / A
    $this->bina = $enrol('Bina', $this->five, $this->b);   // V / B
    $this->chandu = $enrol('Chandu', $this->six, $this->a); // VI / A

    $line = fn (Student $s, int $seq) => FeeDemand::where('student_id', $s->id)->where('instalment_seq', $seq)->firstOrFail();

    // From the list: ₹4,000 a year, granted (and so approved) by the clerk today.
    $sibling = app(FeeConcessionService::class)->save([
        'code' => 'SIB', 'name' => 'Sibling discount', 'amount' => 4000,
        'reason_code' => 'SIBLING', 'requires_approval' => false,
    ]);
    app(FeeConcessionService::class)->grant($this->asha, $sibling, reason: 'Elder brother in IX');

    // Waiting for approval: takes nothing off, counted apart.
    $staff = app(FeeConcessionService::class)->save([
        'code' => 'STAFF', 'name' => 'Staff ward', 'amount' => 2000,
        'reason_code' => 'SIBLING', 'requires_approval' => true,
    ]);
    app(FeeConcessionService::class)->grant($this->bina, $staff);

    // The RTE shortfall is the government's, not relief - never listed.
    $ledger->post(FeeLedgerEntry::CONCESSION, $line($this->asha, 4), 200, '2026-10-01', 'RTE short', FeeLedgerEntry::REF_RTE_SHORTFALL);

    // Everything below is typed by the second user.
    $this->actingAs($this->counter);

    // At the counter, for Bina.
    $ledger->post(FeeLedgerEntry::CONCESSION, $line($this->bina, 1), 1500, '2026-09-05', 'Hardship', FeeLedgerEntry::REF_COUNTER_CONCESSION);

    // A waiver that was reversed: it no longer stands.
    $this->reversedWaiver = $ledger->waive($line($this->bina, 2), 700, 'Wrong student', '2026-09-06');
    $ledger->reverse($this->reversedWaiver, 'Posted against the wrong student');

    // Chandu: a fee waived off at the counter, and a late fee waived.
    app(FeeCollectionService::class)->waiveOff($this->chandu, 2500, 'Flood in the village', '2026-08-10');
    $ledger->waive($line($this->chandu, 2), 300, 'Fine waived: Parent unwell', '2026-06-12');

    $this->actingAs($this->admin);
    $this->report = app(FeeConcessionReportService::class);
});

afterEach(function () {
    Carbon::setTestNow();
});

function concessionReportUser(string $role): User
{
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
}

/** @return list<array<string, mixed>> */
function concessionRows(FeeConcessionReportService $report, array $filters): array
{
    $rows = $report->rowsFor($report->query($filters)->get());

    return array_values($rows);
}

// ------------------------------------------------------------------ figures

it('shows each kind with what was given, as a positive figure', function () {
    $summary = $this->report->summary([]);

    expect($summary['LIST'])->toBe(4000.0)
        ->and($summary['COUNTER'])->toBe(1500.0)
        ->and($summary['WAIVER_FEE'])->toBe(2500.0)
        ->and($summary['WAIVER_FINE'])->toBe(300.0)
        ->and($summary['total'])->toBe(8300.0)
        ->and($summary['students'])->toBe(3)
        ->and($summary['pending'])->toBe(1);

    $rows = concessionRows($this->report, []);
    $byKind = collect($rows)->groupBy('kind')->map(fn ($r) => round($r->sum('amount'), 2));

    expect($byKind->all())->toEqual(['LIST' => 4000.0, 'COUNTER' => 1500.0, 'WAIVER_FEE' => 2500.0, 'WAIVER_FINE' => 300.0])
        ->and(collect($rows)->every(fn ($r) => $r['amount'] > 0))->toBeTrue();
});

it('tells a waived late fee from a waived fee by the entry, and shows the reason without the marker', function () {
    $rows = collect(concessionRows($this->report, ['kind' => 'WAIVER_FINE']));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['amount'])->toBe(300.0)
        ->and($rows[0]['reason'])->toBe('Parent unwell')
        ->and($rows[0]['kind_label'])->toBe('Waive off — late fee')
        ->and($rows[0]['given_by'])->toBe('Counter Two');

    $fee = collect(concessionRows($this->report, ['kind' => 'WAIVER_FEE']));
    expect($fee->sum('amount'))->toBe(2500.0)
        ->and($fee->pluck('reason')->unique()->all())->toBe(['Flood in the village']);
});

it('names the grant, who granted it and who approved it on a concession from the list', function () {
    $rows = collect(concessionRows($this->report, ['kind' => 'LIST']));

    expect($rows)->not->toBeEmpty()
        ->and($rows->pluck('student')->unique()->all())->toBe(['Asha Das'])
        ->and($rows[0]['reason'])->toBe('Sibling discount — Elder brother in IX')
        ->and($rows[0]['given_by'])->toBe('Accounts Clerk')
        ->and($rows[0]['approved_by'])->toStartWith('Accounts Clerk')
        ->and($rows[0]['head'])->toBe('Tuition')
        ->and($rows[0]['class'])->toContain('V');
});

it('leaves out the RTE shortfall', function () {
    expect(collect(concessionRows($this->report, []))->pluck('reason'))->not->toContain('RTE short');
});

it('nets a reversed entry against its reversal, and shows it struck only when asked', function () {
    expect(collect(concessionRows($this->report, []))->pluck('reason'))->not->toContain('Wrong student');

    $all = collect(concessionRows($this->report, ['include_reversed' => true]));
    $reversed = $all->firstWhere('reason', 'Wrong student');

    expect($reversed)->not->toBeNull()
        ->and($reversed['reversed'])->toBeTrue()
        ->and($reversed['amount'])->toBe(700.0)
        // Shown, never counted.
        ->and($this->report->summary(['include_reversed' => true])['total'])->toBe(8300.0)
        ->and($this->report->summary(['include_reversed' => true])['reversed'])->toBe(1);
});

// ------------------------------------------------------------------ filters

it('filters by date', function () {
    $rows = collect(concessionRows($this->report, ['from' => '2026-06-01', 'to' => '2026-06-30']));

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['kind'])->toBe('WAIVER_FINE')
        ->and($this->report->summary(['from' => '2026-06-01', 'to' => '2026-06-30'])['total'])->toBe(300.0);
});

it('filters by class, then section', function () {
    expect($this->report->summary(['class_id' => $this->five->id])['total'])->toBe(5500.0)
        ->and($this->report->summary(['class_id' => $this->five->id, 'section_id' => $this->b->id])['total'])->toBe(1500.0)
        ->and($this->report->summary(['class_id' => $this->six->id])['total'])->toBe(2800.0);
});

it('filters by type, fee head, giver and search', function () {
    expect($this->report->summary(['kind' => 'COUNTER'])['total'])->toBe(1500.0)
        ->and($this->report->summary(['head_id' => $this->tuition->id])['total'])->toBe(8300.0)
        ->and($this->report->summary(['head_id' => 999999])['total'])->toBe(0.0)
        // The clerk granted the list concession; the second user typed the rest.
        ->and($this->report->summary(['given_by' => $this->admin->id])['total'])->toBe(4000.0)
        ->and($this->report->summary(['given_by' => $this->counter->id])['total'])->toBe(4300.0)
        ->and($this->report->summary(['search' => 'Chandu'])['total'])->toBe(2800.0)
        ->and($this->report->summary(['search' => $this->bina->admission_no])['total'])->toBe(1500.0)
        ->and($this->report->summary(['kind' => 'NOPE'])['total'])->toBe(8300.0);

    expect($this->report->givers())->toBe([$this->admin->id => 'Accounts Clerk', $this->counter->id => 'Counter Two']);
});

it('keeps the totals equal to the rows under every filter', function () {
    foreach ([[], ['class_id' => $this->five->id], ['kind' => 'WAIVER_FEE'], ['from' => '2026-08-01', 'to' => '2026-09-30']] as $filters) {
        expect(round(collect(concessionRows($this->report, $filters))->sum('amount'), 2))
            ->toBe($this->report->summary($filters)['total']);
    }
});

it('groups by student with a total for each kind', function () {
    $lines = $this->report->byStudentQuery([])->get();
    $enrolments = $this->report->enrollmentsFor($lines);
    $rows = $lines->map(fn ($l) => $this->report->studentRow($l, $enrolments->get((int) $l->student_id)))->keyBy('student');

    expect($rows)->toHaveCount(3)
        ->and($rows['Asha Das']['LIST'])->toBe(4000.0)
        ->and($rows['Asha Das']['total'])->toBe(4000.0)
        ->and($rows['Bina Das']['COUNTER'])->toBe(1500.0)
        ->and($rows['Bina Das']['WAIVER_FEE'])->toBe(0.0)
        ->and($rows['Chandu Das']['WAIVER_FEE'])->toBe(2500.0)
        ->and($rows['Chandu Das']['WAIVER_FINE'])->toBe(300.0)
        ->and($rows['Chandu Das']['total'])->toBe(2800.0)
        ->and($rows['Chandu Das']['class'])->toContain('VI');
});

it('keeps another school out', function () {
    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherSession = AcademicSession::create([
        'school_id' => $other->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $stranger = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Zoya', 'last_name' => 'Outsider', 'category_code' => 'GEN']);
    FeeLedgerEntry::create([
        'school_id' => $other->id, 'academic_session_id' => $otherSession->id, 'student_id' => $stranger->id,
        'type' => FeeLedgerEntry::WAIVER, 'amount' => -999, 'posted_at' => now(), 'value_date' => '2026-10-01',
        'reason' => 'Other school waiver', 'created_by' => $this->admin->id,
    ]);
    app(SchoolContext::class)->forget();

    expect($this->report->summary([])['total'])->toBe(8300.0)
        ->and(collect(concessionRows($this->report, []))->pluck('student'))->not->toContain('Zoya Outsider');
});

// -------------------------------------------------------------------- files

it('writes every row, a line a student and the summary into the workbook', function () {
    $file = tempnam(sys_get_temp_dir(), 'fcon').'.xlsx';
    $this->report->writeWorkbook($file, []);
    $read = iterator_to_array(Sheet::rows($file), false);
    @unlink($file);

    expect($read[0][0])->toBe('Date')
        ->and($read[0][7])->toBe('Amount');

    $body = array_values(array_filter(array_slice($read, 1), fn ($r) => ! Sheet::isBlankRow($r)));
    $total = array_pop($body);

    expect($total[0])->toBe('Total')
        ->and((float) $total[7])->toBe(8300.0)
        ->and(collect($body)->pluck(2)->unique()->sort()->values()->all())->toBe(['Asha Das', 'Bina Das', 'Chandu Das'])
        ->and(round(collect($body)->sum(fn ($r) => (float) $r[7]), 2))->toBe(8300.0)
        ->and(collect($body)->pluck(6)->unique()->sort()->values()->all())
        ->toBe(['Concession at counter', 'Concession from list', 'Waive off — fee', 'Waive off — late fee']);
});

// ------------------------------------------------------------------- screen

it('keeps out a guest and a teacher, and lets in the accountant', function () {
    auth()->logout();
    $this->get('/reports/fees/concessions')->assertRedirect();

    $this->actingAs(concessionReportUser('teacher'))->get('/reports/fees/concessions')->assertForbidden();
    $this->actingAs(concessionReportUser('accountant'))->get('/reports/fees/concessions')
        ->assertOk()->assertSee('Concessions and waivers');
});

it('refuses the component itself to a teacher', function () {
    $this->actingAs(concessionReportUser('teacher'));

    Livewire::test(FeeConcessionReport::class)->assertForbidden();
});

it('lists the report in the menu for somebody with Fee dues, and not for a teacher', function () {
    $url = route('reports.fees.concessions');

    $this->actingAs(concessionReportUser('accountant'))->get('/dashboard')->assertOk()->assertSee($url, false);
    $this->actingAs(concessionReportUser('teacher'))->get('/dashboard')->assertOk()->assertDontSee($url, false);
});

it('opens on the session so far with every kind and the totals', function () {
    Livewire::test(FeeConcessionReport::class)
        ->assertSet('from', '2026-04-01')
        ->assertSet('to', '2026-10-14')
        ->assertSee('Asha Das')
        ->assertSee('Flood in the village')
        ->assertSee('Parent unwell')
        ->assertSee('8,300')
        ->assertSee('Pending approval')
        ->assertDontSee('Wrong student');
});

it('narrows by type and search on the screen, and shows reversed entries on request', function () {
    Livewire::test(FeeConcessionReport::class)
        ->set('type', 'COUNTER')
        ->assertSee('Hardship')
        ->assertDontSee('Flood in the village')
        ->set('type', '')
        ->set('search', 'Chandu')
        ->assertSee('Flood in the village')
        ->assertDontSee('Hardship')
        ->set('search', '')
        ->set('reversed', true)
        ->assertSee('Wrong student')
        ->assertSee('Reversed');
});

it('switches to one line a student', function () {
    Livewire::test(FeeConcessionReport::class)
        ->set('view', 'students')
        ->assertSee('Chandu Das')
        ->assertSee('2,800')
        ->assertDontSee('Flood in the village')
        ->set('view', 'nonsense')
        ->assertSet('view', 'entries');
});

it('sorts by amount, and ignores a column it does not sort on', function () {
    Livewire::test(FeeConcessionReport::class)
        ->call('sortOn', 'amount')
        ->assertSet('sort', 'amount')
        ->assertSet('dir', 'asc')
        ->call('sortOn', 'amount')
        ->assertSet('dir', 'desc')
        ->call('sortOn', 'reason')
        ->assertSet('sort', 'amount');
});

it('downloads Excel and PDF named after the range', function () {
    Livewire::test(FeeConcessionReport::class)
        ->call('export')
        ->assertFileDownloaded('concessions-and-waivers-2026-04-01-to-2026-10-14.xlsx');

    Livewire::test(FeeConcessionReport::class)
        ->call('printList')
        ->assertRedirectContains('/print/');
});

it('says so when nothing matches, and offers no download', function () {
    Livewire::withQueryParams(['from' => '2026-04-01', 'to' => '2026-04-30'])
        ->test(FeeConcessionReport::class)
        ->assertSee('No concessions or waivers in this range')
        ->assertDontSee('wire:click="export"', false);
});

it('opens a closed session on the whole of it', function () {
    $this->session->update(['is_current' => false]);
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();

    expect(app(FeeConcessionReportService::class)->defaultRange())->toBe(['2025-04-01', '2026-03-31']);

    Livewire::test(FeeConcessionReport::class)
        ->assertSet('to', '2026-03-31')
        ->assertSee('No concessions or waivers in this range');
});
