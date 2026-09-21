<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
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

it('finds a student by name, and does not list the whole school before that', function () {
    Livewire::test(CollectFees::class)
        // One letter is not a search; the legacy screen rendered everybody.
        ->set('search', 'Y')
        ->assertDontSee('Yashvi')
        ->set('search', 'Yash')
        ->assertSee('Yashvi Lalwani');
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
    // Two quarters are long overdue by the default date, each capped at a
    // tenth of the instalment: 45,496 + 1,137 + 1,137.
    Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        ->call('payAll')
        ->assertSet('amount', '47770');
});

it('shows the late fee on an overdue line', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-05-07')
        ->call('choose', $this->student->id)
        ->assertSee('500.00')          // 10 days past grace at 50 a day
        ->assertSee('10 days late');
});

it('offers the whole outstanding figure in one click', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->call('payAll')
        ->assertSet('amount', '45496');
});

it('takes a payment and issues a numbered receipt', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('amount', '11374')
        ->set('modeCode', 'CASH')
        ->call('collect')
        ->assertHasNoErrors()
        ->assertSee('2026-27/00001');

    $receipt = FeeReceipt::first();

    expect((float) $receipt->total_amount)->toBe(11374.0);
    expect(app(FeeLedgerService::class)->balanceOf($this->student))->toBe(34122.0);
});

it('refuses a payment of nothing', function () {
    Livewire::test(CollectFees::class)
        ->call('choose', $this->student->id)
        ->set('amount', '')
        ->call('collect')
        ->assertHasErrors('amount');

    expect(FeeReceipt::count())->toBe(0);
});

it('asks for a reference number only when the mode needs one', function () {
    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->set('modeCode', 'CASH')
        ->assertDontSee('Reference number')
        ->set('modeCode', 'CHEQUE')
        ->assertSee('Reference number');
});

it('writes the collection into the activity log, with the screen it came from', function () {
    Livewire::test(CollectFees::class)
        ->set('payDate', '2026-04-20')
        ->call('choose', $this->student->id)
        ->set('amount', '5000')
        ->call('collect');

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
        ->set('amount', '11374')
        ->call('collect');

    $receipt = FeeReceipt::first();

    FeeHead::where('code', 'TUI')->first()->update(['name' => 'Academic fee']);

    $response = $this->get(route('fees.receipt', $receipt));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('pdf');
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
        ->assertDontSee('Yashvi')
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

it('opens the side panel on Collect, filled with everything outstanding', function () {
    $owed = app(FeeCalculationService::class)->quote($this->student, now()->toDateString())['total'];

    $page = Livewire::test(CollectFees::class)
        ->set('search', 'Yash')
        ->call('collectFor', $this->student->id)
        ->assertSet('studentId', $this->student->id)
        ->assertSet('panel', 'collect')
        ->assertSet('amount', (string) $owed)
        ->assertSee('Take the payment')
        // Every fee assigned is listed under the form.
        ->assertSee('Fees assigned')
        ->assertSee('Tuition')
        ->set('amount', '5000')
        ->call('collect')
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
        ->set('amount', (string) $line['balance'])
        ->call('collect')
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
        ->set('waive', '1000')
        // The amount follows the waiver.
        ->assertSet('amount', (string) ($owed - 1000))
        ->call('collect')
        ->assertHasErrors('waiveReason')
        ->set('waiveReason', 'Sibling hardship, principal approved')
        ->call('collect')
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
        ->set('waive', (string) $owed)
        ->assertSet('amount', '0')
        ->set('waiveReason', 'Written off by the management')
        ->call('collect')
        ->assertHasNoErrors();

    expect(FeeReceipt::count())->toBe(0)
        ->and(app(FeeLedgerService::class)->balanceOf($this->student))->toBe(0.0);
});

it('refuses to waive more than is owed, and changes nothing', function () {
    $owed = app(FeeCalculationService::class)->quote($this->student, now()->toDateString())['total'];
    $before = app(FeeLedgerService::class)->balanceOf($this->student);

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->student->id)
        ->set('waive', (string) ($owed + 500))
        ->set('amount', '0')
        ->set('waiveReason', 'Too much')
        ->call('collect')
        ->assertHasErrors('waive');

    // Rolled back whole: not even the late fee it worked out was written.
    expect(app(FeeLedgerService::class)->balanceOf($this->student))->toBe($before);
});
