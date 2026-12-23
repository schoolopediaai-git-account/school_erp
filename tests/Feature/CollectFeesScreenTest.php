<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\InstalmentDrawer;
use App\Livewire\Fees\LateFeeRule;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePlanInstalment;
use App\Models\FeeReceipt;
use App\Models\Guardian;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionOrderService;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStandingFigures;
use App\Services\FeeStructureService;
use App\Services\StudentService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
| The counter (M08-08). A cashier finds a student, sees what is owed and takes
| a figure - and cannot change any of the amounts on the way through.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);

    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 45496]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id,
        'first_name' => 'Yashvi', 'last_name' => 'Lalwani',
        'category_code' => 'GEN',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id,
        'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id,
        'school_class_id' => $this->five->id,
        'status' => 'ACTIVE',
    ]);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assignByScope($this->student, '2026-04-01'), '2026-04-01');
});

it('lists the school a page at a time, and finds a student by name', function () {
    Livewire::test(CollectFees::class)
        // Nothing typed, or one letter: everybody this session, paginated.
        ->assertSee('Yashvi Lalwani')
        ->set('search', 'Y')
        ->assertSee('Yashvi Lalwani')
        ->set('search', 'Yash')
        ->assertSee('Yashvi Lalwani');
});

it('lists active students only - not LWTC, not left - even when searched by name', function () {
    $enrol = function (string $first, string $status) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $first, 'last_name' => 'Roy', 'category_code' => 'GEN']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'status' => $status,
        ]);
    };
    $enrol('Lata', 'LWTC');
    $enrol('Lekha', 'LEFT');
    // On the books, but not enrolled this session.
    Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Purana', 'last_name' => 'Roy', 'category_code' => 'GEN']);

    Livewire::test(CollectFees::class)
        ->assertSee('Yashvi Lalwani')
        ->assertDontSee('Lata Roy')
        ->assertDontSee('Lekha Roy')
        ->set('search', 'Roy')
        ->assertDontSee('Lata Roy')
        ->assertDontSee('Lekha Roy')
        ->assertDontSee('Purana Roy')
        ->set('search', 'Yashvi')
        ->assertSee('Yashvi Lalwani');
});

it('shows the father’s name and mobile on each row, else the mother’s', function () {
    $family = app(StudentService::class)->newFamily($this->school->id);
    $this->student->update(['family_id' => $family->id]);

    // No parent on record: no line.
    Livewire::test(CollectFees::class)->assertDontSee('Father:');

    $mother = Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'MOTHER', 'name' => 'Meena Lalwani', 'mobile' => '9830000002']);

    Livewire::test(CollectFees::class)
        ->assertSeeText('Mother: Meena Lalwani')
        ->assertSee('9830000002');

    // A father with a name comes first.
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'Mohan Lalwani', 'mobile' => '9830000001']);

    Livewire::test(CollectFees::class)
        ->assertSee('Mohan Lalwani')
        ->assertSee('9830000001')
        ->assertDontSee('Meena Lalwani');

    expect($mother->fresh())->not->toBeNull();
});

it('finds a student by admission number', function () {
    Livewire::test(CollectFees::class)
        ->set('search', $this->student->admission_no)
        ->assertSee('Yashvi Lalwani');
});

it('shows what is owed, worked out rather than typed', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->assertSee('Tuition')
        ->assertSee('45,496.00')       // the year's outstanding, before any fine
        ->assertSee('11,374.00');      // one quarter
});

it('adds the fines that have accrued by today, without being asked', function () {
    // Two quarters are long overdue by this date, each capped at a
    // tenth of the instalment: 45,496 + 1,137 + 1,137.
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-09-20')
        ->call('choose', $this->student->id)
        ->assertViewHas('quote', fn (array $quote) => (float) $quote['total'] === 47770.0);
});

it('shows the late fee on an overdue line', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('choose', $this->student->id)
        ->assertSee('500.00')          // 10 days past grace at 50 a day
        ->assertSee('10 days late');
});

it('says how late a line is in months when the late fee counts by the month', function () {
    // The unit follows the school's rule (owner, 2026-11-24).
    FeeFineRule::query()->updateOrCreate([], ['mode' => 'PER_MONTH_STEP', 'grace_days' => 7, 'amount' => 100, 'percent' => 0, 'cap_percent' => null]);
    FeeFineRule::forget();

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('choose', $this->student->id)
        ->assertSee('1 month late')
        ->assertDontSee('10 days late');

    expect(FeeRules::lateText(31))->toBe('2 months late');
});

it('says nothing about how late an old line due before the late fee\'s From date is (owner, 2026-11-25)', function () {
    // Quarter 1 is due before 1 May: no late fee, so no "months late" either.
    FeeFineRule::query()->updateOrCreate([], ['mode' => 'PER_MONTH_STEP', 'grace_days' => 7, 'amount' => 100, 'percent' => 0, 'cap_percent' => null, 'applies_from' => '2026-05-01']);
    FeeFineRule::forget();

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('choose', $this->student->id)
        ->assertDontSee('month late')
        ->assertViewHas('quote', fn (array $quote) => collect($quote['lines'])->every(fn (array $l) => ! $l['late_shown'] && (float) $l['fine'] === 0.0));
});

it('starts the amount at 0, and ticking months leaves it for the cashier to type', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->assertSet('amount', '0')
        ->set('selected', [quarter(1)->id])
        ->assertSet('amount', '0')
        ->assertSee('Left to pay on the ticked months')->assertSee('₹11,374.00')
        ->set('amount', '5000')
        ->set('selected', [quarter(1)->id, quarter(2)->id])
        ->assertSet('amount', '5000');
});

it('keeps Collect off until a month is ticked, and refuses it on the server too', function () {
    $collectButton = function ($page): string {
        preg_match('/<button\b[^>]*dusk="collect"[^>]*>/', $page->html(), $match);

        return preg_replace('/class="[^"]*"/', '', $match[0]);
    };

    $page = Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id);

    expect($collectButton($page))->toMatch('/\sdisabled\b/');

    $page->set('amount', '5000')
        ->call('collect')
        ->assertHasErrors('selected')
        ->assertSet('collectConfirm', false);

    expect(FeeReceipt::count())->toBe(0);

    $page->set('selected', [quarter(1)->id]);

    expect($collectButton($page))->not->toMatch('/\sdisabled\b/');
});

it('asks every time, showing the amount, the concession and the waiver, and saves only on yes', function () {
    $page = Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '5000')
        ->set('waive', '100')
        ->set('waiveReason', 'Hardship')
        ->call('collect')
        ->assertHasNoErrors()
        ->assertSet('collectConfirm', true)
        ->assertSeeHtml('dusk="collect-confirm"')
        ->assertSee('₹5,000.00')
        ->assertSee('₹100.00');

    expect(FeeReceipt::count())->toBe(0)
        ->and((float) FeeLedgerEntry::where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe(0.0);

    // Cancel goes back with everything as typed, and nothing saved.
    $page->call('cancelCollect')
        ->assertSet('collectConfirm', false)
        ->assertSet('amount', '5000')
        ->assertDontSeeHtml('dusk="collect-confirm"');

    expect(FeeReceipt::count())->toBe(0);

    // A yes nobody was asked for saves nothing either.
    $page->call('confirmCollect');
    expect(FeeReceipt::count())->toBe(0);

    $page->call('collect')->call('confirmCollect')->assertHasNoErrors();

    expect((float) FeeReceipt::sole()->total_amount)->toBe(5000.0)
        ->and((float) FeeLedgerEntry::where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe(-100.0);
});

it('does not ask without checking first: a missing reason is said on the field', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('waive', '100')
        ->call('collect')
        ->assertHasErrors('waiveReason')
        ->assertSet('collectConfirm', false);
});

it('takes a payment and issues a numbered receipt', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->set('modeCode', 'CASH')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors()
        ->assertSee('2026-27/00001');

    $receipt = FeeReceipt::first();

    expect((float) $receipt->total_amount)->toBe(11374.0);
    expect(app(FeeLedgerService::class)->balanceOf($this->student))->toBe(34122.0);
});

it('says so when amount, concession and waiver are all empty, and saves nothing on yes', function () {
    foreach (['', '0'] as $nothing) {
        Livewire::test(CollectFees::class)
            ->set('payDate', '2026-04-20')
            ->call('collectFor', $this->student->id)
            ->set('selected', [quarter(1)->id])
            ->set('amount', $nothing)
            ->call('collect')
            ->assertHasNoErrors()
            ->assertSet('collectConfirm', true)
            ->assertSee('Amount to pay, concession and waive off are all empty.')
            ->call('confirmCollect')
            ->assertHasNoErrors()
            ->assertSet('collectConfirm', false)
            ->assertSet('selected', [])
            ->assertDispatched('toast', variant: 'info');
    }

    expect(FeeReceipt::count())->toBe(0)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::PAYMENT)->count())->toBe(0);
});

it('asks for a reference number only when the mode needs one', function () {
    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        // The field itself, not its name: the walk-through names it too.
        ->set('modeCode', 'CASH')
        ->assertDontSeeHtml('name="instrumentNo"')
        ->set('modeCode', 'CHEQUE')
        ->assertSeeHtml('name="instrumentNo"');
});

it('writes the collection into the activity log, with the screen it came from', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '5000')
        ->call('collect')->call('confirmCollect');

    $row = ActivityLog::where('action', 'fee.collected')->latest('id')->first();

    expect($row)->not->toBeNull();
    expect($row->summary)->toContain('Yashvi Lalwani');
    expect($row->user_name)->toBe($this->admin->name);
});

it('says plainly that it is working to rules nobody has signed', function () {
    Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        ->assertSee('pending the accountant');
});

it('prints a receipt that reads the same after the fee head is renamed', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->call('collect')->call('confirmCollect');

    $receipt = FeeReceipt::first();

    FeeHead::where('code', 'TUI')->first()->update(['name' => 'Academic fee']);

    $response = $this->get(route('fees.receipt', $receipt));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('pdf');
});

it('prints no font under 15px, and not the name of whoever collected the money', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->call('collect')->call('confirmCollect');

    $receipt = FeeReceipt::sole();

    expect((int) $receipt->collected_by)->toBe($this->admin->id);

    $html = view('pdf.fee-receipt', [
        'receipt' => $receipt->fresh(['lines', 'student', 'mode', 'bank', 'depositAccount']),
        'school' => $this->school,
        'letterhead' => [],
    ])->render();

    preg_match_all('/font-size:\s*([\d.]+)px/', $html, $sizes);

    expect($sizes[1])->not->toBeEmpty()
        ->and(min(array_map('floatval', $sizes[1])))->toBeGreaterThanOrEqual(15.0)
        ->and($html)->toContain('Received by')
        ->and($html)->not->toContain($this->admin->name);
});

it('stores the bank of a cheque as an id and always prints its current name', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->set('modeCode', 'CHEQUE')
        ->set('instrumentNo', '004512')
        ->set('bankCode', 'HDFC')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::sole();
    $catalogue = app(LookupCatalogue::class);

    expect($receipt->bank_id)->toBe($catalogue->id('bank', 'HDFC'))
        ->and($receipt->bank_code)->toBe('HDFC');

    $printed = fn () => view('pdf.fee-receipt', [
        'receipt' => FeeReceipt::with(['lines', 'student', 'mode', 'bank', 'collectedBy'])->find($receipt->id),
        'school' => $this->school,
        'letterhead' => [],
    ])->render();
    $reference = fn () => app(FeeCollectionReportService::class)->row(FeeReceipt::with(['bank', 'depositAccount'])->find($receipt->id))['reference'];

    expect($printed())->toContain('HDFC Bank')
        // The cheque's bank, then the school's account it went into.
        ->and($reference())->toStartWith('004512, HDFC Bank, into ');

    // Renamed once on Settings -> Lists: every receipt reads the new name.
    Lookup::query()->whereKey($receipt->bank_id)->update(['name' => 'HDFC Bank Ltd']);
    $catalogue->forget();

    expect($printed())->toContain('HDFC Bank Ltd')
        ->and($reference())->toStartWith('004512, HDFC Bank Ltd, into ');

    $this->get(route('fees.receipt', $receipt))->assertOk();
});

it('refuses a bank that is not on the list', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->set('modeCode', 'CHEQUE')
        ->set('bankCode', 'NOSUCHBANK')
        ->call('collect')->call('confirmCollect')
        ->assertHasErrors('bankCode');

    expect(FeeReceipt::count())->toBe(0);

    expect(fn () => app(FeeCollectionService::class)->collect($this->student, 11374, ['mode_code' => 'CHEQUE', 'bank_code' => 'NOSUCHBANK', 'on' => '2026-04-20']))
        ->toThrow(DomainRefusal::class);
});

it('is closed to somebody who may not collect', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);

    $this->actingAs($teacher)->get('/fees/collect')->assertForbidden();
    $this->actingAs($this->admin)->get('/fees/collect')->assertOk();
});

it('writes the amount in words the way a receipt does', function () {
    expect(Money::words(11374))->toBe('Rupees Eleven Thousand Three Hundred Seventy Four only');
    expect(Money::words(1234567))->toBe('Rupees Twelve Lakh Thirty Four Thousand Five Hundred Sixty Seven only');
    expect(Money::words(500.50))->toBe('Rupees Five Hundred and Fifty Paise only');
});

it('lists a class, and a section of it, without anything typed', function () {
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->five->sections()->attach([$a->id => ['school_id' => $this->school->id, 'is_active' => true], $b->id => ['school_id' => $this->school->id, 'is_active' => true]]);
    Enrollment::where('student_id', $this->student->id)->update(['section_id' => $a->id]);

    $other = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Kabir', 'last_name' => 'Rao', 'category_code' => 'GEN']);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $other->id, 'school_class_id' => $this->five->id, 'section_id' => $b->id, 'status' => 'ACTIVE',
    ]);

    Livewire::test(CollectFees::class)
        ->set('class', $this->five->id)
        ->assertSee('Yashvi Lalwani')
        ->assertSee('Kabir Rao')
        ->set('section', $b->id)
        ->assertDontSee('Yashvi Lalwani')
        ->assertSee('Kabir Rao')
        // The search still narrows within the class.
        ->set('section', null)
        ->set('search', 'Yash')
        ->assertSee('Yashvi Lalwani')
        ->assertDontSee('Kabir Rao')
        ->call('clearFilters')
        ->assertSet('class', null)
        ->assertSet('search', '');
});

// ------------------------------------------------------------ the side panel

it('opens the side panel on Collect, with the amount at 0', function () {
    $page = Livewire::test(CollectFees::class)
        ->set('search', 'Yash')
        ->call('collectFor', $this->student->id)
        ->assertSet('studentId', $this->student->id)
        ->assertSet('panel', 'collect')
        ->assertSet('amount', '0')
        ->assertSee('Take the payment')
        // Every fee assigned is listed under the form.
        ->assertSee('Fees assigned')
        ->assertSee('Tuition')
        ->set('selected', [quarter(1)->id])
        ->set('amount', '5000')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::sole();

    expect((float) $receipt->total_amount)->toBe(5000.0)
        ->and($receipt->student_id)->toBe($this->student->id);

    // The panel shows the receipt; the list is still behind it.
    $page->assertSee($receipt->receipt_no)
        ->assertSee('Print receipt')
        ->call('clearStudent')
        ->assertSet('studentId', null)
        ->assertSet('search', 'Yash')
        ->assertSee('Yashvi Lalwani');
});

it('opens the assigned fees and dues as a report on Details', function () {
    Livewire::test(CollectFees::class)
        ->set('search', 'Yash')
        ->call('choose', $this->student->id)
        ->assertSet('panel', 'details')
        ->assertSee('Assigned fees and dues')
        ->assertSee('Waived')
        ->assertSee('Balance')
        ->assertDontSee('Take the payment')
        // One click to taking the money.
        ->call('showPanel', 'collect')
        ->assertSee('Take the payment')
        ->call('clearStudent')
        ->assertDontSee('Assigned fees and dues')
        ->assertSee('Yashvi Lalwani');
});

it('lists a paid instalment as paid, not only what is still owed', function () {
    $line = app(FeeCalculationService::class)->quote($this->student, '2026-04-20')['lines'][0];

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->set('selected', [(int) $line['demand']->id])
        ->set('amount', (string) $line['balance'])
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $sheet = app(FeeCalculationService::class)->sheet($this->student, '2026-04-20');

    expect(collect($sheet['lines'])->pluck('status')->all())->toContain('PAID')
        ->and($sheet['totals']['paid'])->toBe((float) $line['balance']);
});

// --------------------------------------------------------------- waive off

it('waives part of the balance with a reason, and takes the rest', function () {
    $owed = app(FeeCalculationService::class)->quote($this->student, now()->toDateString())['total'];

    $page = Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->assertSee('Waive off')
        ->call('selectAll', true)
        ->set('waive', '1000')
        // The amount is typed, never filled.
        ->assertSet('amount', '0')
        ->set('amount', (string) ($owed - 1000))
        ->call('collect')->call('confirmCollect')
        ->assertHasErrors('waiveReason')
        ->set('waiveReason', 'Sibling hardship, principal approved')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::sole();

    expect((float) $receipt->total_amount)->toBe((float) ($owed - 1000))
        ->and(app(FeeLedgerService::class)->balanceOf($this->student))->toBe(0.0)
        // Signed like every entry that reduces what is owed.
        ->and((float) FeeLedgerEntry::where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe(-1000.0);

    $page->assertSee($receipt->receipt_no);
});

it('waives the whole balance with nothing to pay, and issues no receipt', function () {
    $owed = app(FeeCalculationService::class)->quote($this->student, now()->toDateString())['total'];

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->call('selectAll', true)
        ->set('waive', (string) $owed)
        ->assertSet('amount', '0')
        ->set('waiveReason', 'Written off by the management')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    expect(FeeReceipt::count())->toBe(0)
        ->and(app(FeeLedgerService::class)->balanceOf($this->student))->toBe(0.0);
});

it('refuses to waive more than is owed, and changes nothing', function () {
    $owed = app(FeeCalculationService::class)->quote($this->student, now()->toDateString())['total'];
    $before = app(FeeLedgerService::class)->balanceOf($this->student);

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->call('selectAll', true)
        ->set('waive', (string) ($owed + 500))
        ->set('amount', '0')
        ->set('waiveReason', 'Too much')
        ->call('collect')->call('confirmCollect')
        ->assertHasErrors('waive');

    // Rolled back whole: not even the late fee it worked out was written.
    expect(app(FeeLedgerService::class)->balanceOf($this->student))->toBe($before);
});

// ------------------------------------------------------------ figures as links

it('links the figures on Details to where they are itemised', function () {
    Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        // Assigned and paid: the full record, charge by charge and receipt by receipt.
        ->assertSeeHtml('href="'.e(route('fees.student', $this->student->id)).'" wire:navigate class="flex flex-col')
        // Outstanding: the counter, ready to take it.
        ->assertSeeHtml('href="'.e(route('fees.collect', ['student' => $this->student->id, 'view' => 'collect'])).'"');
});

it('leaves the figures plain on Collect, so a typed payment is not lost', function () {
    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->assertDontSeeHtml('href="'.e(route('fees.student', $this->student->id)).'" wire:navigate class="flex flex-col')
        ->assertDontSeeHtml('href="'.e(route('fees.collect', ['student' => $this->student->id, 'view' => 'collect'])).'"');
});

it('leaves the amount at 0 when it opens on Collect from a link', function () {
    Livewire::withQueryParams(['student' => $this->student->id, 'view' => 'collect'])
        ->test(CollectFees::class)
        ->assertSet('panel', 'collect')
        ->assertSet('amount', '0');
});

// ------------------------------------------------------- months ticked

/** The student's bill line for a quarter. */
function quarter(int $seq): FeeDemand
{
    return FeeDemand::where('student_id', test()->student->id)->where('instalment_seq', $seq)->firstOrFail();
}

it('pays only the months ticked', function () {
    // Ticks months out of order on purpose: this is about the ticks, not the
    // order (Collect fees in order is switched off here; CollectInOrderTest has it).
    app(FeeCollectionOrderService::class)->save(false);
    $q2 = quarter(2);
    $q3 = quarter(3);

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->assertSeeHtml('dusk="pick-'.$q2->id.'"')
        ->set('selected', [$q2->id, $q3->id])
        ->assertSee('2 months ticked')
        ->set('amount', '22748')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $calc = app(FeeCalculationService::class);

    expect($calc->paidSoFar($q2))->toBe(11374.0)
        ->and($calc->paidSoFar($q3))->toBe(11374.0)
        // The oldest quarter was not ticked, so it was not touched.
        ->and($calc->paidSoFar(quarter(1)))->toBe(0.0);
});

it('refuses more than the ticked months owe, rather than paying other months', function () {
    // Ticks months out of order on purpose: this is about the ticks, not the
    // order (Collect fees in order is switched off here; CollectInOrderTest has it).
    app(FeeCollectionOrderService::class)->save(false);
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->set('selected', [quarter(2)->id])
        ->set('amount', '20000')
        ->call('collect')->call('confirmCollect')
        ->assertHasErrors('amount')
        ->assertSee('more than the chosen months owe');

    expect(FeeReceipt::count())->toBe(0);
});

it('ticks every month owed at once, and unticks them, the amount left alone', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->call('selectAll', true)
        ->assertCount('selected', 4)
        ->assertSet('amount', '0')
        ->call('selectAll', false)
        ->assertSet('selected', [])
        ->assertSet('amount', '0');
});

it('waives one month\'s late fee with a reason, and keeps the fee owed', function () {
    $q1 = quarter(1);

    $page = Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('collectFor', $this->student->id)
        ->assertSee('+500.00')
        ->assertSeeHtml('dusk="waive-fine-'.$q1->id.'"')
        ->assertDontSeeHtml('dusk="waive-fine-box"')
        // The reason is asked in a box in the middle of the window.
        ->call('askWaiveFine', $q1->id)
        ->assertSet('fineWaiveId', $q1->id)
        ->assertSeeHtml('dusk="waive-fine-box"')
        ->assertSee('Waive the ₹500.00 late fee?')
        ->call('closeWaiveFine')
        ->assertSet('fineWaiveId', null)
        ->assertDontSeeHtml('dusk="waive-fine-box"')
        ->call('askWaiveFine', $q1->id)
        ->call('waiveFine', $q1->id)
        ->assertHasErrors('fineReason')
        ->set('fineReason', 'Parent was in hospital')
        ->call('waiveFine', $q1->id)
        ->assertHasNoErrors()
        ->assertSet('fineWaiveId', null)
        ->assertDontSeeHtml('dusk="waive-fine-box"')
        ->assertDispatched('toast', variant: 'success');

    $line = collect(app(FeeCalculationService::class)->quote($this->student, '2026-05-07')['lines'])
        ->first(fn ($l) => $l['demand']->id === $q1->id);

    expect($line['balance'])->toBe(11374.0)
        ->and((float) FeeLedgerEntry::where('fee_demand_id', $q1->id)->where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe(-500.0);

    // Nothing left to waive on it now.
    $page->assertDontSeeHtml('dusk="waive-fine-'.$q1->id.'"');

    // The waived fine reads 0 in the Fine column, the waived amount under it
    // (owner, 2026-11-18), and the row still adds up to its balance.
    expect(preg_match('/dusk="fine-'.$q1->id.'">\s*0\.00\s*</', $page->html()))->toBe(1);
    $page->assertSee('waived 500.00');
});

it('shows the concession on each assigned row, so the row adds up to its balance', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->assertSeeInOrder(['Amount', 'Concession', 'Fine', 'Balance']);
});

// ------------------------------------------------- the school's late fee

it('works the fine out by the late fee the school saved on the Fee setup Late fee tab', function () {
    $q1 = quarter(1);
    $calc = app(FeeCalculationService::class);

    // Shipped rule: ₹50 a day, 10 days past grace on 7 May.
    expect($calc->dueFine($q1, '2026-05-07'))->toBe(500.0);

    Livewire::test(LateFeeRule::class)
        ->assertSet('fine.mode', 'PER_DAY')
        ->assertSet('fine.amount', '50')
        ->assertSet('fine.cap_percent', '10')
        ->set('fine.mode', 'FLAT')
        ->set('fine.amount', '')
        ->call('saveFineRule')
        ->assertHasErrors('fine.amount')
        ->set('fine.amount', '200')
        ->call('saveFineRule')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    expect($calc->dueFine($q1, '2026-05-07'))->toBe(200.0);

    // A percent of the unpaid fee for each month late, under the cap.
    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'PERCENT_PER_MONTH')
        ->set('fine.percent', '2')
        ->set('fine.cap_percent', '')
        ->call('saveFineRule');

    expect($calc->dueFine($q1, '2026-05-07'))->toBe(round(11374 * 0.02));

    // No late fee at all.
    Livewire::test(LateFeeRule::class)
        ->set('fine.mode', 'NONE')
        ->call('saveFineRule');

    expect($calc->dueFine($q1, '2026-05-07'))->toBe(0.0);
});

it('starts the fine as many days after the due date as the school says', function () {
    $q1 = quarter(1);   // due 20 April, billed with seven days' grace
    $calc = app(FeeCalculationService::class);

    // Until the school saves its late fee, the bill's own grace: late from 28 April.
    expect($q1->daysOverdue('2026-05-07'))->toBe(10);

    Livewire::test(LateFeeRule::class)
        ->assertSet('fine.grace_days', '7')
        ->assertSeeHtml('dusk="fine-grace"')
        ->set('fine.grace_days', '')
        ->call('saveFineRule')
        ->assertHasErrors('fine.grace_days')
        ->set('fine.grace_days', '15')
        ->call('saveFineRule')
        ->assertHasNoErrors();

    // Fifteen days' grace: late from 6 May, so two days late on 7 May - ₹100.
    expect($q1->daysOverdue('2026-05-07'))->toBe(2)
        ->and($calc->dueFine($q1, '2026-05-07'))->toBe(100.0)
        ->and($calc->dueFine($q1, '2026-05-05'))->toBe(0.0);
});

it('offers the grace of the session picked in the top bar until the late fee is saved', function () {
    // Another session's calendar, made later, with three days' grace.
    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);
    FeePlanInstalment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $old->id,
        'fee_plan_id' => FeePlan::where('code', 'QTR')->value('id'),
        'seq' => 1, 'name' => 'Q1', 'due_date' => '2025-04-20', 'grace_days' => 3,
    ]);

    Livewire::test(LateFeeRule::class)->assertSet('fine.grace_days', '7');

    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::test(LateFeeRule::class)->assertSet('fine.grace_days', '3');
});

// -------------------------------------------- a plan with money on it

it('locks the instalment plan once fees are collected on it, until the receipt is cancelled', function () {
    $plan = FeePlan::where('code', 'QTR')->firstOrFail();
    $fees = app(FeeStructureService::class);

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('collectFor', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::sole();

    expect($fees->planHasPayments($plan))->toBeTrue();

    // On Fee setup's instalment drawer: said, with the receipt, and read-only.
    $tuition = FeeHead::where('code', 'TUI')->firstOrFail();
    $tuition->update(['fee_plan_id' => $plan->id]);
    $firstDue = $plan->instalments()->orderBy('seq')->first()->due_date->toDateString();

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertSeeHtml('dusk="plan-locked"')
        ->assertSee($receipt->receipt_no)
        ->assertDontSeeHtml('dusk="instalment-save"')
        // Pressed from the console, the service still refuses.
        ->set('rows.0.due_date', '2026-05-01')
        ->call('save')
        ->assertDispatched('toast', variant: 'error');

    expect($plan->instalments()->orderBy('seq')->first()->due_date->toDateString())->toBe($firstDue);

    expect($plan->refresh()->name)->toBe('Quarterly');

    // Every way into the plan says no, and how to unlock it.
    expect(fn () => $fees->moveInstalment($plan->instalments()->first(), '2026-05-01'))
        ->toThrow(DomainRefusal::class, 'cancel that receipt with a reason');

    // Cancelled with a reason: the money is given back and the plan opens again.
    app(FeeCollectionService::class)->cancel($receipt, 'Wrong student');

    expect($fees->planHasPayments($plan))->toBeFalse();

    Livewire::test(InstalmentDrawer::class)
        ->call('openFor', $tuition->id)
        ->assertDontSeeHtml('dusk="plan-locked"')
        ->assertSeeHtml('dusk="instalment-save"');
});

// ---------------------------------------------- concession and waiver cards

it('shows the concession with its reason and the waivers, the late fee waived on its own', function () {
    $q1 = quarter(1);

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('collectFor', $this->student->id)
        ->assertSeeHtml('dusk="card-concession"')
        ->assertSee('None this session')
        ->assertSee('Nothing waived')
        ->set('fineReason', 'Parent was in hospital')
        ->call('waiveFine', $q1->id)
        ->set('selected', [$q1->id])
        ->set('waive', '1000')
        ->set('waiveReason', 'Hardship')
        ->set('amount', '0')
        ->call('collect')->call('confirmCollect');

    $relief = app(FeeCalculationService::class)->reliefSummary($this->student, '2026-05-07');

    expect($relief['waived'])->toBe(1500.0)
        ->and($relief['fine_waived'])->toBe(500.0);

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('collectFor', $this->student->id)
        ->assertSee('₹500.00 of it late fee, ₹1,000.00 of it fees')
        // Payable: the same figure as every fee report (owner, 2026-12-15).
        ->assertSeeHtml('dusk="card-payable"')
        ->assertSee('Fees + late fee − concession − waive off.')
        ->assertViewHas('payable', fn ($payable) => $payable === app(FeeStandingFigures::class)
            ->charged(app(SchoolContext::class)->sessionId(), [$this->student->id])[$this->student->id]['payable']);
});

it('charges an open line by the late fee as the school sets it now, down as well as up', function () {
    $q1 = quarter(1);
    $calc = app(FeeCalculationService::class);

    // Charged at the shipped ₹50 a day: ₹500 on 7 May.
    $calc->refresh($this->student, '2026-05-07');
    expect($calc->postedFine($q1))->toBe(500.0);

    // The school lowers it to ₹20 a day with fifteen days' grace.
    FeeFineRule::query()->create(['mode' => 'PER_DAY', 'amount' => 20, 'percent' => 0, 'cap_percent' => 10, 'grace_days' => 15]);

    $line = collect($calc->quote($this->student, '2026-05-07')['lines'])->first(fn ($l) => $l['demand']->id === $q1->id);
    expect($line['fine'])->toBe(40.0);   // 2 days past 15 days' grace, ₹20 a day

    $calc->refresh($this->student, '2026-05-07');
    expect($calc->postedFine($q1))->toBe(40.0)
        ->and(app(FeeLedgerService::class)->balanceOf($this->student))->toBe(45496.0 + 40.0);
});

it('prints no remark, part-paid balance or next instalment on the receipt', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '5000')
        ->call('collect')->call('confirmCollect')
        ->assertHasNoErrors();

    $receipt = FeeReceipt::sole();
    $receipt->update(['remark' => 'Fee payments sheet row 4700']);

    $this->get(route('fees.receipt', $receipt))->assertOk();

    $html = view('pdf.fee-receipt', [
        'receipt' => $receipt->fresh(['lines', 'student', 'mode', 'bank', 'depositAccount']),
        'school' => $this->school,
        'letterhead' => [],
    ])->render();

    expect($html)->not->toContain('Fee payments sheet row 4700')
        ->not->toContain('Remark')
        ->not->toContain('Still due (part paid)')
        ->not->toContain('Next instalment');
});

it('prints the father under the student, the mother when no father is on record', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('selected', [quarter(1)->id])
        ->set('amount', '11374')
        ->call('collect')->call('confirmCollect');

    $receipt = FeeReceipt::sole();
    $printed = fn () => view('pdf.fee-receipt', [
        'receipt' => $receipt->fresh(['lines', 'student', 'mode', 'bank', 'depositAccount']),
        'school' => $this->school,
        'letterhead' => [],
    ])->render();

    // Nobody on record: the Father line stays, with a dash.
    expect($printed())->toMatch('/>Father<\/td>\s*<td class="v">—</');

    $family = app(StudentService::class)->newFamily($this->school->id);
    $this->student->update(['family_id' => $family->id]);
    $mother = Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'MOTHER', 'name' => 'Sunita Devi']);

    expect($printed())->toMatch('/>Mother<\/td>\s*<td class="v">Sunita Devi</')
        ->not->toContain('>Father<');

    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'Ramesh Kumar']);

    expect($printed())->toMatch('/>Father<\/td>\s*<td class="v">Ramesh Kumar</')
        ->not->toContain('Sunita Devi');

    // The label is the school's Relationship list, never typed in the print.
    DB::table('lookups')->where('type', 'relationship')->where('code', 'FATHER')->update(['name' => 'Pita']);
    app(LookupCatalogue::class)->forget();

    expect($printed())->toMatch('/>Pita<\/td>\s*<td class="v">Ramesh Kumar</');
});

it('prints the father, or else the mother, on the instalment statement too', function () {
    $q1 = quarter(1);
    $this->get(route('fees.instalment.print', $q1))->assertOk();

    $printed = function () use ($q1) {
        $demand = $q1->fresh(['student.father', 'student.mother', 'head']);

        return view('pdf.fee-instalment', [
            'demand' => $demand,
            'line' => collect(app(FeeCalculationService::class)->sheet($demand->student, null, $demand->academic_session_id)['lines'])
                ->first(fn (array $l) => (int) $l['demand']->id === (int) $demand->id),
            'payments' => collect(),
            'school' => $this->school,
            'letterhead' => [],
        ])->render();
    };

    expect($printed())->toMatch('/>Father<\/td>\s*<td class="v" colspan="3">—</');

    $family = app(StudentService::class)->newFamily($this->school->id);
    $this->student->update(['family_id' => $family->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'MOTHER', 'name' => 'Sunita Devi']);

    expect($printed())->toMatch('/>Mother<\/td>\s*<td class="v" colspan="3">Sunita Devi</');

    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'Ramesh Kumar']);

    expect($printed())->toMatch('/>Father<\/td>\s*<td class="v" colspan="3">Ramesh Kumar</')
        ->not->toContain('Sunita Devi');
});

it('stops an amount that clears the fee but not its late fee, and takes a part payment', function () {
    $q1 = quarter(1);
    $paid = fn () => FeeLedgerEntry::where('fee_demand_id', $q1->id)->where('type', FeeLedgerEntry::PAYMENT)->count();

    // ₹11,374 fee + ₹500 late fee: the fee alone is refused, nothing asked or saved.
    $page = Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('collectFor', $this->student->id)
        ->set('selected', [$q1->id])
        ->set('amount', '11374')
        ->call('collect')
        ->assertSet('collectConfirm', false)
        // Said in a box in the middle of the window, which Cancel closes.
        ->assertSeeHtml('dusk="fine-stop"')
        ->assertSee('Late fee not paid or waived')
        ->assertSee('Waive the fine first, or collect the full ₹11,874.00 with the late fee.')
        ->call('closeFineStop')
        ->assertSet('fineStop', null)
        ->assertDontSeeHtml('dusk="fine-stop"');

    expect($paid())->toBe(0);

    // Anything between the fee and the full amount is stopped too.
    $page->set('amount', '11500')
        ->call('collect')
        ->assertSet('collectConfirm', false)
        ->assertNotSet('fineStop', null)
        ->call('closeFineStop');

    // A part payment, short of the fee, is taken as it is.
    $page->set('amount', '5000')
        ->call('collect')
        ->assertHasNoErrors()
        ->assertSet('fineStop', null)
        ->assertSet('collectConfirm', true)
        ->call('cancelCollect');

    // With the late fee typed in, it goes ahead.
    $page->set('amount', '11874')
        ->call('collect')
        ->assertHasNoErrors()
        ->assertSet('collectConfirm', true);
});

it('takes the fee alone once its late fee is waived', function () {
    $q1 = quarter(1);

    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('collectFor', $this->student->id)
        ->set('fineReason', 'Parent was in hospital')
        ->call('waiveFine', $q1->id)
        ->assertHasNoErrors()
        ->set('selected', [$q1->id])
        ->set('amount', '11374')
        ->call('collect')
        ->assertHasNoErrors()
        ->assertSet('fineStop', null)
        ->assertSet('collectConfirm', true)
        ->call('confirmCollect')
        ->assertHasNoErrors();

    expect(FeeLedgerEntry::where('fee_demand_id', $q1->id)->where('type', FeeLedgerEntry::PAYMENT)->sum('amount'))->toEqual(-11374);
});
