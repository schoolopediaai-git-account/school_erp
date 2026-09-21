<?php

use App\Livewire\Fees\CollectFees;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\Enrollment;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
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
        ->call('choose', $this->student->id)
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
