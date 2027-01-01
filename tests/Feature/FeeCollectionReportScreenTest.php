<?php

use App\Exceptions\DomainRefusal;
use App\Exceptions\LedgerIsAppendOnly;
use App\Livewire\Fees\StudentLedger;
use App\Livewire\Reports\DeletedFees;
use App\Livewire\Reports\FeeCollectionReport;
use App\Livewire\Reports\FeeTransactionReport;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeEntryDeletion;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\DeletedFeesReportService;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeEntryRemovalService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\FeeTransactionReportService;
use App\Services\PermissionService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| The Fee collection report screen: receipts over a date range, narrowed by
| class, section and mode, with the cancelled ones on request and the whole
| range as a spreadsheet. The figures themselves are the service's
| (FeeCollectionReportService); this is about the screen around them.
*/

beforeEach(function () {
    // Pinned so "today" is 20 October 2026 whatever day the suite runs.
    // The screen opens on today; tests about the receipts ask for the whole month.
    Carbon::setTestNow('2026-10-20 10:00:00');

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
    $this->c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);
    $this->five->sections()->attach([
        $this->a->id => ['school_id' => $this->school->id, 'is_active' => true],
        $this->b->id => ['school_id' => $this->school->id, 'is_active' => true],
    ]);
    // Class VI runs only C, so a section of Class V means nothing there.
    $this->six->sections()->attach([$this->c->id => ['school_id' => $this->school->id, 'is_active' => true]]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'SCHOOL', 'name' => 'Whole school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $enrol = function (string $first, string $last, SchoolClass $class, Section $section): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id,
            'first_name' => $first, 'last_name' => $last,
            'category_code' => 'GEN',
        ]);

        Enrollment::create([
            'school_id' => $this->school->id,
            'academic_session_id' => $this->session->id,
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'section_id' => $section->id,
            'status' => 'ACTIVE',
        ]);

        $ledger = app(FeeLedgerService::class);
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');

        return $student;
    };

    $this->yashvi = $enrol('Yashvi', 'Lalwani', $this->five, $this->a);
    $this->kabir = $enrol('Kabir', 'Mehra', $this->five, $this->b);
    $this->ira = $enrol('Ira', 'Sethi', $this->six, $this->c);

    $collect = app(FeeCollectionService::class);
    $this->yashviReceipt = $collect->collect($this->yashvi, 10000, ['mode_code' => 'CASH', 'on' => '2026-10-02']);
    $this->kabirReceipt = $collect->collect($this->kabir, 5000, ['mode_code' => 'CASH', 'on' => '2026-10-05']);
    $this->iraReceipt = $collect->collect($this->ira, 7000, ['mode_code' => 'CASH', 'on' => '2026-10-06']);
    // Last month: outside the default range.
    $this->septReceipt = $collect->collect($this->ira, 3000, ['mode_code' => 'CASH', 'on' => '2026-09-15']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function feeReportUser(string $role): User
{
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
}

// ------------------------------------------------------------------ access

it('keeps out a guest and a teacher, and lets in the accountant and the admin', function () {
    auth()->logout();
    $this->get('/reports/fees/collection')->assertRedirect();

    $this->actingAs(feeReportUser('teacher'))->get('/reports/fees/collection')->assertForbidden();

    $this->actingAs(feeReportUser('accountant'))->get('/reports/fees/collection')
        ->assertOk()->assertSee('Fee collection');
    $this->actingAs($this->admin)->get('/reports/fees/collection')->assertOk();
});

it('refuses the component itself to a teacher, not just the route', function () {
    $this->actingAs(feeReportUser('teacher'));

    Livewire::test(FeeCollectionReport::class)->assertForbidden();
});

it('lists the report in the menu for somebody with Fee dues, and not for a teacher', function () {
    $url = route('reports.fees.collection');

    $this->actingAs(feeReportUser('accountant'))->get('/dashboard')->assertOk()->assertSee($url, false);
    $this->actingAs(feeReportUser('teacher'))->get('/dashboard')->assertOk()->assertDontSee($url, false);
});

// ----------------------------------------------------------------- filters

it('opens on today', function () {
    Livewire::test(FeeCollectionReport::class)
        ->assertSet('from', '2026-10-20')
        ->assertSet('to', '2026-10-20')
        ->assertDontSee($this->yashviReceipt->receipt_no)
        ->assertDontSee($this->septReceipt->receipt_no);
});

it('opens on the last day of an earlier session picked in the top bar', function () {
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(FeeCollectionReport::class)
        ->assertSet('from', '2026-03-31')
        ->assertSet('to', '2026-03-31')
        ->set('from', 'not a date')
        ->assertSet('from', '2026-03-31')
        ->set('from', '2026-01-01')
        ->call('clearFilters')
        ->assertSet('from', '2026-03-31');
});

it('reads its filters from the address', function () {
    Livewire::withQueryParams([
        'from' => '2026-09-01', 'to' => '2026-09-30',
        'class' => $this->six->id, 'section' => $this->c->id,
        'mode' => 'CASH', 'cancelled' => 1,
    ])->test(FeeCollectionReport::class)
        ->assertSet('from', '2026-09-01')
        ->assertSet('to', '2026-09-30')
        ->assertSet('class', $this->six->id)
        ->assertSet('section', $this->c->id)
        ->assertSet('mode', 'CASH')
        ->assertSet('cancelled', true)
        ->assertSee($this->septReceipt->receipt_no)
        ->assertDontSee($this->iraReceipt->receipt_no);
});

it('falls back to today on a date in the address that is not a date', function () {
    Livewire::withQueryParams(['from' => '2026-02-31', 'to' => 'soon'])
        ->test(FeeCollectionReport::class)
        ->assertSet('from', '2026-10-20')
        ->assertSet('to', '2026-10-20');
});

it('narrows to a class, then to a section of it', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->set('class', $this->five->id)
        ->assertSee($this->yashviReceipt->receipt_no)
        ->assertSee($this->kabirReceipt->receipt_no)
        ->assertDontSee($this->iraReceipt->receipt_no)
        ->set('section', $this->a->id)
        ->assertSee($this->yashviReceipt->receipt_no)
        ->assertDontSee($this->kabirReceipt->receipt_no);
});

it('finds a student by name or admission number, and clears the search', function () {
    $page = Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->set('search', 'kabir')
        ->assertSee($this->kabirReceipt->receipt_no)
        ->assertDontSee($this->yashviReceipt->receipt_no)
        ->assertDontSee($this->iraReceipt->receipt_no)
        ->set('search', (string) $this->ira->admission_no)
        ->assertSee($this->iraReceipt->receipt_no)
        ->assertDontSee($this->kabirReceipt->receipt_no);

    // The totals follow the search.
    expect(app(FeeCollectionReportService::class)->summary(['from' => '2026-10-01', 'to' => '2026-10-31', 'search' => 'Kabir'])['receipts'])->toBe(1);

    $page->call('clearFilters')->assertSet('search', '');
});

it('waits for a class before offering a section', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->assertSee('Select section')
        ->set('class', $this->five->id)
        ->assertDontSee('Select section')
        ->assertSee('All sections');
});

it('drops a section the new class does not run', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->set('class', $this->five->id)
        ->set('section', $this->a->id)
        ->set('class', $this->six->id)
        ->assertSet('section', null)
        ->assertSee($this->iraReceipt->receipt_no);
});

it('drops a section from the address that the class does not run', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31', 'class' => $this->six->id, 'section' => $this->a->id])
        ->test(FeeCollectionReport::class)
        ->assertSet('section', null);
});

it('hides cancelled receipts until asked, and never counts them', function () {
    app(FeeCollectionService::class)->cancel($this->kabirReceipt->fresh(), 'Cheque entered against the wrong student');

    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->assertDontSee($this->kabirReceipt->receipt_no)
        ->assertSee('17,000')            // 10,000 + 7,000
        ->set('cancelled', true)
        ->assertSee($this->kabirReceipt->receipt_no)
        ->assertSee('Cancelled')
        ->assertSee('17,000')            // still not counted
        ->assertSee('1 receipt cancelled, not counted');
});

it('clears back to today and every class', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->set('from', '2026-09-01')
        ->set('class', $this->five->id)
        ->set('section', $this->a->id)
        ->set('mode', 'CASH')
        ->set('cancelled', true)
        ->set('show', 'relief')
        ->call('clearFilters')
        ->assertSet('from', '2026-10-20')
        ->assertSet('to', '2026-10-20')
        ->assertSet('class', null)
        ->assertSet('section', null)
        ->assertSet('mode', '')
        ->assertSet('cancelled', false)
        ->assertSet('show', 'both');
});

it('shows the by-class breakdown only across the whole school', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->assertSee('By class')
        ->assertSee('By mode')
        ->set('class', $this->five->id)
        ->assertDontSee('By class')
        ->assertSee('By mode');
});

it('pages the list, and pulls a page size it does not offer back to the default', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31', 'perPage' => 7])
        ->test(FeeCollectionReport::class)
        ->assertSet('perPage', 10)
        ->set('perPage', 50)
        ->assertSet('perPage', 50)
        ->set('perPage', 3)
        ->assertSet('perPage', 10);
});

it('says so when nothing matches, and offers no export', function () {
    Livewire::withQueryParams(['from' => '2026-06-01', 'to' => '2026-06-30'])
        ->test(FeeCollectionReport::class)
        ->assertSee('No receipts, concessions or waive offs in this range')
        ->assertDontSee('Export to Excel')
        ->set('show', 'receipts')
        ->assertSee('No receipts in this range')
        ->set('show', 'relief')
        ->assertSee('No concessions or waive offs in this range');
});

// ------------------------------------------------------------------ export

it('exports the range as a spreadsheet named after it', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded('fee-collection-2026-10-01-to-2026-10-31.xlsx');
});

it('names the file the right way round when the dates are reversed', function () {
    Livewire::withQueryParams(['from' => '2026-10-31', 'to' => '2026-09-01'])
        ->test(FeeCollectionReport::class)
        ->call('export')
        ->assertFileDownloaded('fee-collection-2026-09-01-to-2026-10-31.xlsx');
});

// ------------------------------------------------------------------- relief

/** A concession at the counter for Yashvi and a fee waived off for Ira, both in October. */
function fcrScreenRelief(object $t): void
{
    $ledger = app(FeeLedgerService::class);
    $line = fn (Student $s, int $seq) => FeeDemand::where('student_id', $s->id)->where('instalment_seq', $seq)->firstOrFail();

    $ledger->post(FeeLedgerEntry::CONCESSION, $line($t->yashvi, 3), 1250, '2026-10-03', 'Hardship', FeeLedgerEntry::REF_COUNTER_CONCESSION);
    $ledger->waive($line($t->ira, 3), 875, 'Flood in the village', '2026-10-07');
}

it('shows receipts and relief by default, the relief tagged and kept out of Collected', function () {
    fcrScreenRelief($this);

    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->assertSet('show', 'both')
        ->assertSee($this->yashviReceipt->receipt_no)
        ->assertSee('Concession at counter')
        ->assertSee('Waive off — fee')
        ->assertSee('Hardship')
        ->assertSee('1,250.00')
        ->assertSee('875.00')
        // Collected is still the three receipts, not a rupee of relief.
        ->assertViewHas('summary', fn (array $s) => $s['total'] === 22000.0)
        ->assertViewHas('relief', fn (array $r) => $r['total'] === 2125.0 && $r['concessions'] === 1250.0 && $r['waive_off'] === 875.0)
        ->assertSee('Relief given - not money, not in Collected')
        ->assertSee('Fees settled')
        ->assertSee('24,125');   // 22,000 + 2,125
});

it('hides relief on Receipts only, and receipts on Relief only', function () {
    fcrScreenRelief($this);

    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->set('show', 'receipts')
        ->assertSee($this->yashviReceipt->receipt_no)
        ->assertDontSee('Concession at counter')
        ->assertDontSee('Relief given - not money, not in Collected')
        ->assertViewHas('relief', null)
        ->set('show', 'relief')
        ->assertDontSee($this->yashviReceipt->receipt_no)
        ->assertSee('Concession at counter')
        ->assertSee('Waive off — fee')
        ->assertDontSee('By mode')
        ->assertDontSee('Fees settled');
});

it('pulls a Show value it does not know back to both', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31', 'show' => 'everything'])
        ->test(FeeCollectionReport::class)
        ->assertSet('show', 'both')
        ->set('show', 'nonsense')
        ->assertSet('show', 'both');
});

it('narrows relief by class and section too', function () {
    fcrScreenRelief($this);

    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class)
        ->set('class', $this->six->id)
        ->assertSee('Waive off — fee')
        ->assertDontSee('Concession at counter')
        ->set('class', $this->five->id)
        ->set('section', $this->a->id)
        ->assertSee('Concession at counter')
        ->assertDontSee('Waive off — fee');
});

it('links to the concessions report with the same dates and class', function () {
    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31', 'class' => $this->five->id, 'section' => $this->a->id])
        ->test(FeeCollectionReport::class)
        ->assertSee('See the concessions and waivers report')
        ->assertViewHas('reliefReport', route('reports.fees.concessions', [
            'from' => '2026-10-01', 'to' => '2026-10-31', 'class' => $this->five->id, 'section' => $this->a->id,
        ]));
});

it('exports with relief only when that is what is shown', function () {
    fcrScreenRelief($this);

    Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31', 'show' => 'relief'])
        ->test(FeeCollectionReport::class)
        ->call('export')
        ->assertFileDownloaded('fee-collection-2026-10-01-to-2026-10-31.xlsx');
});

it('narrows the list to the card clicked, totals and all, and back on a second click', function () {
    $receipt = fn ($r) => $r->receipt_no;
    FeeReceipt::query()->whereKey($this->kabirReceipt->id)->update(['fine_amount' => 500]);
    FeeReceipt::query()->whereKey($this->iraReceipt->id)->update(['advance_amount' => 7000]);

    $screen = Livewire::test(FeeCollectionReport::class)
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->assertSee($receipt($this->yashviReceipt))->assertSee($receipt($this->kabirReceipt))
        ->call('pickCard', 'fine')
        ->assertSet('card', 'fine')
        ->assertSee($receipt($this->kabirReceipt))
        ->assertDontSee($receipt($this->yashviReceipt))->assertDontSee($receipt($this->iraReceipt))
        // The cards keep the whole range's figures; the foot totals the list.
        ->assertViewHas('summary', fn ($s) => $s['total'] === 22000.0)
        ->assertViewHas('totals', fn ($t) => $t['total'] === 5000.0 && $t['fine'] === 500.0 && $t['kinds'] === [])
        ->call('pickCard', 'advance')
        ->assertSee($receipt($this->iraReceipt))->assertDontSee($receipt($this->kabirReceipt))
        ->call('pickCard', 'fees')
        ->assertSee($receipt($this->yashviReceipt))->assertDontSee($receipt($this->iraReceipt))
        ->call('pickCard', 'fees')
        ->assertSet('card', '')->assertSee($receipt($this->iraReceipt));

    // Relief's cards, and one that does not exist.
    $screen->call('pickCard', 'relief')->assertDontSee($receipt($this->yashviReceipt))->assertSee('Nothing under Total relief')
        ->call('pickCard', 'settled')->assertSee($receipt($this->yashviReceipt))
        ->set('show', 'receipts')->assertSet('card', '')
        ->call('pickCard', 'waive_off')->assertSet('card', '')
        ->call('pickCard', 'nonsense')->assertSet('card', '');
});

it('deletes a receipt with a reason: the fee is owed again, it goes from the lists, its number is not used again', function () {
    $owed = fn () => app(FeeLedgerService::class)->balanceOf($this->kabir);
    $before = $owed();
    $key = 'r-'.$this->kabirReceipt->id;

    Livewire::test(FeeCollectionReport::class)
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->call('askRemove', $key)->assertSee('Delete this receipt?')
        ->call('remove')->assertHasErrors('removeReason')
        ->call('cancelRemove')->assertSee($this->kabirReceipt->receipt_no)
        ->call('askRemove', $key)->set('removeParts', $this->kabirReceipt->lines->pluck('id')->all())->set('removeReason', 'Entered twice')->call('remove')
        ->assertHasNoErrors()->assertDontSee($this->kabirReceipt->receipt_no)
        ->assertViewHas('summary', fn ($s) => $s['total'] === 17000.0)
        // Not even among the cancelled.
        ->set('cancelled', true)->assertDontSee($this->kabirReceipt->receipt_no);

    expect($owed())->toBe($before + 5000.0);

    $kept = FeeReceipt::query()->withoutGlobalScope(FeeReceipt::NOT_REMOVED)->find($this->kabirReceipt->id);
    expect([$kept->status, $kept->remove_reason, (int) $kept->removed_by])->toBe(['CANCELLED', 'Entered twice', $this->admin->id]);

    // The last receipt deleted: its number is still taken.
    $last = app(FeeCollectionService::class)->collect($this->kabir, 1000, ['mode_code' => 'CASH', 'on' => '2026-10-10']);
    app(FeeEntryRemovalService::class)->receipt($last, 'Wrong child', $this->admin);
    expect(app(FeeCollectionService::class)->collect($this->kabir, 1000, ['mode_code' => 'CASH', 'on' => '2026-10-10'])->receipt_no)->not->toBe($last->receipt_no);
});

it('deletes a waive off, and gives Delete to the admin and principal only until it is given on Permissions', function () {
    $demand = FeeDemand::where('student_id', $this->kabir->id)->orderBy('instalment_seq')->skip(1)->first();
    $entry = app(FeeLedgerService::class)->waive($demand, 300, 'Goodwill', '2026-10-08');
    $owed = app(FeeLedgerService::class)->balanceOf($this->kabir);

    Livewire::test(FeeCollectionReport::class)->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->call('askRemove', 'l-'.$entry->id)->set('removeReason', 'By mistake')->call('remove')->assertHasNoErrors();
    expect(app(FeeLedgerService::class)->balanceOf($this->kabir))->toBe($owed + 300.0);

    foreach (['admin' => true, 'principal' => true, 'vice_principal' => false, 'accountant' => false] as $code => $may) {
        $user = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => $code], ['name' => $code, 'scope' => 'staff'])->id]);
        expect($user->can('fees.entry.delete'))->toBe($may, $code);
    }

    $accountant = User::factory()->create(['role_id' => Role::where('code', 'accountant')->value('id')]);
    Livewire::actingAs($accountant)->test(FeeCollectionReport::class)
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->assertDontSee('askRemove(', false)
        ->set('removing', 'r-'.$this->iraReceipt->id)->set('removeReason', 'Trying it')->call('remove');
    expect($this->iraReceipt->refresh()->status)->toBe('ISSUED');

    app(PermissionService::class)->setMany(Role::where('code', 'accountant')->firstOrFail(), ['fees.entry.delete'], true);
    app(RoleAbilities::class)->forget();
    Livewire::actingAs($accountant->fresh())->test(FeeCollectionReport::class)
        ->set('from', '2026-10-01')->set('to', '2026-10-31')->assertSee('askRemove(', false);
});

it('deletes a receipt from the student’s fee record', function () {
    Livewire::test(StudentLedger::class, ['student' => $this->ira])
        ->assertSee($this->iraReceipt->receipt_no)
        ->call('startDelete', $this->iraReceipt->id)->assertSee('Delete fees from this receipt?')
        // Another student's receipt is not theirs to delete here.
        ->set('targetId', $this->kabirReceipt->id)->set('reason', 'Wrong child')->call('confirm')
        ->call('startDelete', $this->iraReceipt->id)->set('deleteParts', FeeReceipt::find($this->iraReceipt->id)->lines->pluck('id')->all())->set('reason', 'Wrong child')->call('confirm')
        ->assertDontSee('receipt-'.$this->iraReceipt->id.'"', false);

    expect(FeeReceipt::find($this->iraReceipt->id))->toBeNull()
        ->and($this->kabirReceipt->refresh()->status)->toBe('ISSUED');
});

it('lists every payment on its own row in Fee transactions, with the same filters and figures', function () {
    FeeReceipt::query()->whereKey($this->kabirReceipt->id)->update(['instrument_no' => '318761636033']);

    $this->actingAs(feeReportUser('teacher'))->get('/reports/fees/transactions')->assertForbidden();
    $this->actingAs(feeReportUser('accountant'))->get('/reports/fees/transactions')->assertOk()->assertSee('Fee transactions');
    $this->actingAs($this->admin);

    $screen = Livewire::test(FeeTransactionReport::class)
        ->assertSet('show', 'receipts')
        ->set('from', '2026-10-01')->set('to', '2026-10-31')
        ->assertSee($this->yashviReceipt->receipt_no)->assertSee('318761636033')->assertSee('3 transactions')
        ->assertViewHas('totals', fn ($t) => $t['total'] === 22000.0)
        // The other report's cards do nothing here.
        ->call('pickCard', 'fine')->assertSet('card', '')
        ->set('class', $this->six->id)
        ->assertSee($this->iraReceipt->receipt_no)->assertDontSee($this->yashviReceipt->receipt_no)
        ->call('clearFilters')->assertSet('class', null)->assertSet('show', 'receipts');

    $rows = iterator_to_array(app(FeeTransactionReportService::class)->rows(['from' => '2026-10-01', 'to' => '2026-10-31', 'show' => 'receipts']), false);
    expect($rows)->toHaveCount(5)
        ->and(collect($rows)->pluck(7)->filter()->values()->all())->toBe(['318761636033'])
        ->and(end($rows)[13])->toBe(22000.0)
        // The student's board, after the admission no. (owner, 2026-12-06).
        ->and($rows[0][4])->not->toBe('');

    $screen->set('from', '2026-10-01')->set('to', '2026-10-31')->call('export')->assertFileDownloaded('fee-transactions-2026-10-01-to-2026-10-31.xlsx');
});

it('finds a payment in Fee transactions by the day it was entered, its own date unchanged (owner, 2026-12-30)', function () {
    // An old payment brought in on the 19th, late in the evening; the others were entered on the 18th.
    FeeReceipt::query()->update(['created_at' => '2026-10-18 11:00:00']);
    FeeReceipt::query()->whereKey($this->yashviReceipt->id)->update(['receipt_date' => '2026-05-11', 'created_at' => '2026-10-19 23:59:30']);

    $screen = Livewire::test(FeeTransactionReport::class)
        ->assertSet('dateBy', 'payment')
        ->set('from', '2026-10-19')->set('to', '2026-10-19')
        ->assertDontSee($this->yashviReceipt->receipt_no)
        ->set('dateBy', 'entry')
        ->assertSee($this->yashviReceipt->receipt_no)->assertSee('11 May 2026')->assertSee('19 Oct 2026, 11:59 PM')
        ->assertDontSee($this->iraReceipt->receipt_no)
        ->assertSee('1 transaction')
        ->assertViewHas('totals', fn ($t) => $t['total'] === (float) $this->yashviReceipt->total_amount);

    // The Excel file goes by the same date.
    $rows = iterator_to_array(app(FeeTransactionReportService::class)->rows(['from' => '2026-10-19', 'to' => '2026-10-19', 'show' => 'receipts', 'date_by' => 'entry']), false);
    expect($rows[0][0])->toBe('11/05/2026')->and($rows[0][1])->toBe($this->yashviReceipt->receipt_no)->and($rows)->toHaveCount(3);

    // A value it does not know, and Clear, go back to the payment date.
    $screen->set('dateBy', 'x')->assertSet('dateBy', 'payment')
        ->set('dateBy', 'entry')->call('clearFilters')->assertSet('dateBy', 'payment');
    Livewire::withQueryParams(['dateBy' => 'x'])->test(FeeTransactionReport::class)->assertSet('dateBy', 'payment');
});

it('finds relief by the day it was entered too, in the list and in its total', function () {
    fcrScreenRelief($this);
    $entry = FeeLedgerEntry::query()->where('type', FeeLedgerEntry::WAIVER)->whereNull('reversal_of_id')->firstOrFail();
    DB::table('fee_ledger_entries')->update(['posted_at' => '2026-10-18 11:00:00']);
    DB::table('fee_ledger_entries')->where('id', $entry->id)->update(['value_date' => '2026-05-11', 'posted_at' => '2026-10-19 09:00:00']);

    $filters = ['from' => '2026-10-19', 'to' => '2026-10-19', 'show' => 'relief'];
    $reports = app(FeeCollectionReportService::class);

    expect($reports->lines($filters)->count())->toBe(0)
        ->and($reports->lines($filters + ['date_by' => 'entry'])->pluck('line_id')->all())->toBe([$entry->id])
        ->and($reports->reliefSummary($filters + ['date_by' => 'entry'])['total'])->toBe(-1 * (float) $entry->amount);
});

it('gives Fee transactions and its Delete as permissions of their own', function () {
    $page = 'reports.fees.transactions';

    foreach (['admin' => [true, true], 'principal' => [true, true], 'accountant' => [true, false], 'clerk' => [false, false]] as $code => [$view, $delete]) {
        expect(feeReportUser($code)->can($page))->toBe($view, $code)
            ->and(feeReportUser($code)->can($page.':delete'))->toBe($delete, $code);
    }

    $labels = collect(Abilities::catalogue())->flatten(1)->pluck('ability');
    expect($labels)->toContain($page)->toContain('fees.entry.delete');

    $accountant = feeReportUser('accountant');
    $list = fn () => Livewire::actingAs($accountant->fresh())->test(FeeTransactionReport::class)->set('from', '2026-10-01')->set('to', '2026-10-31');

    $list()->assertDontSee('askRemove(', false)->set('removing', 'r-'.$this->iraReceipt->id)->set('removeReason', 'Trying it')->call('remove');
    expect($this->iraReceipt->refresh()->status)->toBe('ISSUED');

    // Given on Permissions: this page only, not Fee collection.
    app(PermissionService::class)->setMany(Role::where('code', 'accountant')->firstOrFail(), [$page.':delete'], true);
    app(RoleAbilities::class)->forget();
    $list()->call('askRemove', 'r-'.$this->iraReceipt->id)->assertSee('Delete this receipt?')
        ->set('removeParts', $this->iraReceipt->lines->pluck('id')->all())->set('removeReason', 'Entered twice')->call('remove')->assertHasNoErrors()->assertDontSee($this->iraReceipt->receipt_no);
    Livewire::actingAs($accountant->fresh())->test(FeeCollectionReport::class)->set('from', '2026-10-01')->assertDontSee('askRemove(', false);
});

it('lists what was deleted, by whom and why, with a permission of its own', function () {
    $removal = app(FeeEntryRemovalService::class);
    $parts = $removal->parts($this->kabirReceipt);
    $removal->receipt($this->kabirReceipt, 'Entered twice', $this->admin);

    $demand = FeeDemand::where('student_id', $this->ira->id)->orderBy('instalment_seq')->skip(1)->first();
    $waiver = app(FeeLedgerService::class)->waive($demand, 300, 'Goodwill', '2026-10-08');
    $removal->relief($waiver, 'By mistake', $this->admin);

    // A refused delete leaves no record.
    expect(fn () => $removal->receipt($this->iraReceipt, 'x', $this->admin))->toThrow(DomainRefusal::class)
        ->and(fn () => $removal->relief($waiver, 'Again please', $this->admin))->toThrow(DomainRefusal::class)
        ->and(FeeEntryDeletion::query()->count())->toBe(count($parts) + 1);

    foreach (['admin' => true, 'principal' => true, 'accountant' => false, 'teacher' => false] as $code => $may) {
        expect(feeReportUser($code)->can('reports.fees.deleted'))->toBe($may, $code);
    }
    expect(collect(Abilities::catalogue())->flatten(1)->pluck('ability'))->toContain('reports.fees.deleted');
    $this->actingAs(feeReportUser('accountant'))->get('/reports/fees/deleted')->assertForbidden();
    $this->actingAs($this->admin)->get('/reports/fees/deleted')->assertOk()->assertSee('Deleted fees');

    $screen = Livewire::test(DeletedFees::class)
        ->assertSet('from', '2026-04-01')
        ->assertSee($this->kabirReceipt->receipt_no)->assertSee('Kabir')->assertSee('Entered twice')->assertSee($this->admin->name)
        ->assertSee('By mistake')->assertSee('Waive off')
        ->assertViewHas('total', 5300.0)
        ->set('class', $this->six->id)->assertSee('By mistake')->assertDontSee('Entered twice')
        ->call('clearFilters')->assertSet('from', '2026-04-01')
        ->set('search', $this->kabirReceipt->receipt_no)->assertSee('Entered twice')->assertDontSee('By mistake')
        ->set('search', '')->set('mode', 'CASH')->assertSee('Entered twice')->assertDontSee('By mistake')
        ->set('mode', '')->set('to', '2026-09-30')->assertSee('No fee entry was deleted in this range.')
        ->set('to', '2026-10-31');

    $rows = iterator_to_array(app(DeletedFeesReportService::class)->rows(['from' => '2026-04-01', 'to' => '2026-10-31']), false);
    expect(end($rows)[11])->toBe(5300.0);
    $screen->call('export')->assertFileDownloaded('deleted-fees-2026-04-01-to-2026-10-31.xlsx');

    // The record itself is never changed or deleted.
    expect(fn () => FeeEntryDeletion::query()->first()->delete())->toThrow(LedgerIsAppendOnly::class);
});

it('narrows the list to the mode or class clicked, and the totals agree with the line', function () {
    $page = Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-10-31'])->test(FeeCollectionReport::class);
    $summary = $page->viewData('summary');
    expect($summary['by_mode'])->not->toBeEmpty()->and($summary['by_class'])->not->toBeEmpty();

    foreach (['mode' => 'by_mode', 'class' => 'by_class'] as $kind => $key) {
        foreach ($summary[$key] as $line) {
            $card = $kind.':'.$line['id'];
            $page->call('pickCard', $card)->assertSet('card', $card);
            expect($page->viewData('totals')['total'])->toBe($line['total'])
                ->and($page->viewData('lines')->total())->toBe($line['count'])
                ->and($page->viewData('cardLabel'))->toBe($line[$kind])
                // The cards keep the whole range's figures.
                ->and($page->viewData('summary'))->toEqual($summary);
            $page->call('pickCard', $card)->assertSet('card', '');
        }
    }

    $page->call('pickCard', 'class:'.$this->five->id)->set('class', $this->six->id)->assertSet('card', '')
        ->call('pickCard', 'mode:x')->assertSet('card', '')
        ->set('show', 'relief')->call('pickCard', 'mode:1')->assertSet('card', '');
});
