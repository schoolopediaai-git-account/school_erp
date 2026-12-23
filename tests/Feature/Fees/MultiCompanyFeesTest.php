<?php

use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Listeners\Accounts\LwtcPoster;
use App\Livewire\Fees\CollectFees;
use App\Livewire\Fees\FeeDues;
use App\Livewire\Reports\FeeCollectionReport;
use App\Livewire\StudentForm;
use App\Models\AcademicSession;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Lookup;
use App\Models\LwtcStudent;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentCompanyChange;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\AccountsAnalyticsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeCompanyService;
use App\Services\FeeLedgerService;
use App\Services\FeeReportService;
use App\Services\FeeStructureService;
use App\Services\LwtcService;
use App\Services\ReceiptSeries;
use App\Services\StudentCompanyChangeService;
use App\Services\StudentService;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\SetsUpAccounts;

/*
| Multi-company on the fee side (plan §4.3, §4.4, §5.1, §5.4, §5.6).
|
| Two merged schools: CBSE students' money goes to the default company,
| RBSE ("STATE" board) students' to "RBSE School". The counter offers only
| the student's company's bank accounts, numbers receipts by the company's
| series, the fee reports filter by school, a cashier may be held to their
| own school, and a board change moves receipts by the rule picked.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-02 10:00:00'));
    $this->setUpAccounts();

    $this->ctx = app(AccountsContext::class);
    $this->companyB = $this->makeCompany(['name' => 'RBSE School', 'short_name' => 'RB']);

    $board = fn (string $code) => (int) Lookup::query()->where('school_id', 0)->where('type', 'board')->where('code', $code)->value('id');
    $this->cbse = $board('CBSE');
    $this->rbse = $board('STATE');
    app(AccountCompanyService::class)->assignBoards($this->company, [$this->cbse]);
    app(AccountCompanyService::class)->assignBoards($this->companyB, [$this->rbse]);

    $this->session = AcademicSession::query()->firstOrFail();
    $fees = app(FeeStructureService::class);
    $this->five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'ANN', 'name' => 'Annual', 'cycle' => FeePlan::ANNUAL]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 365);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $this->version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($this->version, [['head_code' => 'TUI', 'amount' => 50000]]);
    $fees->setScopes($this->version, [['school_class_id' => $this->five->id]]);
    $fees->publish($this->version);

    /** A student on a board, in Class V, billed ₹50,000 for the year. */
    $this->enrol = function (string $name, int $boardId): Student {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Rao', 'board_id' => $boardId, 'category_code' => 'GEN',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->five->id, 'status' => 'ACTIVE',
        ]);
        $assignment = app(FeeLedgerService::class)->assign($student, $this->version);
        app(FeeLedgerService::class)->raiseDemands($assignment, '2026-04-01');

        return $student;
    };

    $this->asha = ($this->enrol)('Asha', $this->cbse);   // default company
    $this->bina = ($this->enrol)('Bina', $this->rbse);   // RBSE School

    $this->counter = app(FeeCollectionService::class);
    $this->companies = app(FeeCompanyService::class);

    // A second bank account in each company.
    $this->bankA = $this->ledger('bank');
    $this->bankB = $this->inCompany($this->companyB, fn () => $this->chart->ledger('bank'));

    /** The voucher a receipt counts in now, across companies. */
    $this->voucherOf = fn (FeeReceipt $r): ?Voucher => app(FeePoster::class)->liveVoucher($r->id);
});

// ------------------------------------------------------------ 1 deposit + chip

it('offers only the student\'s company\'s bank accounts', function () {
    $forA = $this->companies->bankAccountsFor($this->asha->id);
    $forB = $this->companies->bankAccountsFor($this->bina->id);

    expect(array_keys($forA))->toContain($this->bankA->id)->not->toContain($this->bankB->id)
        ->and(array_keys($forB))->toContain($this->bankB->id)->not->toContain($this->bankA->id);
});

it('refuses a bank account of the other company at the counter, and posts to the picked one of its own', function () {
    expect(fn () => $this->counter->collect($this->bina, 1000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->bankA->id]))
        ->toThrow(DomainRefusal::class, 'RBSE School');

    $receipt = $this->counter->collect($this->bina, 1000, ['mode_code' => 'UPI', 'deposit_ledger_id' => $this->bankB->id]);
    $voucher = ($this->voucherOf)($receipt);

    expect((int) $voucher->company_id)->toBe($this->companyB->id)
        ->and($this->inCompany($this->companyB, fn () => $voucher->lines()->where('debit_amount', '>', 0)->value('ledger_id')))->toBe($this->bankB->id);
});

it('shows the company chip on the counter only when the school has two companies', function () {
    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->bina->id)
        ->assertSeeHtml('data-company-chip')
        ->assertSee('RB')
        ->set('modeCode', 'UPI')
        ->assertSet('depositLedgerId', (string) $this->bankB->id);

    app(AccountCompanyService::class)->deactivate($this->companyB);
    $this->ctx->forget();

    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->asha->id)
        ->assertDontSeeHtml('data-company-chip');
});

it('keeps the cashier\'s bank only while it belongs to the next student\'s company', function () {
    Livewire::test(CollectFees::class)
        ->call('collectFor', $this->asha->id)
        ->set('modeCode', 'UPI')
        ->assertSet('depositLedgerId', (string) $this->bankA->id)
        ->call('collectFor', $this->bina->id)
        ->assertSet('depositLedgerId', (string) $this->bankB->id);
});

it('offers LWTC money only the student\'s company\'s banks and posts it there', function () {
    $lwtc = app(LwtcService::class);
    $lwtc->mark([$this->bina->id], '2026-09-20', null, $this->admin->id);
    $row = LwtcStudent::query()->where('student_id', $this->bina->id)->firstOrFail();
    $lwtc->setDue($row, '3000', $this->admin->id);

    expect(array_keys($lwtc->bankAccounts($this->bina->id)))->toBe(array_keys($this->companies->bankAccountsFor($this->bina->id)));

    expect(fn () => $lwtc->receive($row->refresh(), ['amount' => '500', 'received_at' => '2026-10-02 10:00', 'mode_code' => 'UPI', 'deposit_ledger_id' => $this->bankA->id], $this->admin->id))
        ->toThrow(DomainRefusal::class);

    $receipt = $lwtc->receive($row->refresh(), ['amount' => '500', 'received_at' => '2026-10-02 10:00', 'mode_code' => 'UPI', 'deposit_ledger_id' => $this->bankB->id], $this->admin->id);

    // The receipt holds its voucher even though it posted outside the current company.
    expect($receipt->voucher_id)->not->toBeNull()
        ->and((int) Voucher::query()->withoutGlobalScope('company')->whereKey($receipt->voucher_id)->value('company_id'))->toBe($this->companyB->id);
});

// ------------------------------------------------------------ 2 receipt series

it('numbers a shared company in the school series and an own one in its own, with its prefix', function () {
    $this->companyB->forceFill(['receipt_series' => AccountCompany::SERIES_OWN, 'receipt_prefix' => 'RB'])->save();

    $a1 = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH']);
    $b1 = $this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH']);
    $a2 = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH']);
    $b2 = $this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH']);

    expect($a1->receipt_no)->toBe('2026-27/00001')
        ->and($a2->receipt_no)->toBe('2026-27/00002')
        ->and($b1->receipt_no)->toBe('RB/2026-27/00001')
        ->and($b2->receipt_no)->toBe('RB/2026-27/00002');
});

it('gives both companies one series while both share it', function () {
    $nos = [
        $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH'])->receipt_no,
        $this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH'])->receipt_no,
    ];

    expect($nos)->toBe(['2026-27/00001', '2026-27/00002']);
});

it('numbers LWTC receipts in the company\'s own series too', function () {
    $this->companyB->forceFill(['receipt_series' => AccountCompany::SERIES_OWN, 'receipt_prefix' => 'RB/'])->save();

    $lwtc = app(LwtcService::class);
    $lwtc->mark([$this->bina->id, $this->asha->id], '2026-09-20', null, $this->admin->id);
    $rowB = LwtcStudent::query()->where('student_id', $this->bina->id)->firstOrFail();
    $rowA = LwtcStudent::query()->where('student_id', $this->asha->id)->firstOrFail();
    $lwtc->setDue($rowB, '3000', $this->admin->id);
    $lwtc->setDue($rowA, '3000', $this->admin->id);

    $cash = ['amount' => '100', 'received_at' => '2026-10-02 10:00', 'mode_code' => 'CASH'];

    expect($lwtc->receive($rowB->refresh(), $cash, $this->admin->id)->receipt_no)->toBe('RB/LWTC/2026-27/0001')
        ->and($lwtc->receive($rowA->refresh(), $cash, $this->admin->id)->receipt_no)->toBe('LWTC/2026-27/0001');
});

it('lets the series change only before the session\'s first receipt of that company', function () {
    $series = app(ReceiptSeries::class);

    expect($series->canChangeNow($this->companyB))->toBeTrue();

    $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH']);
    expect($series->canChangeNow($this->companyB))->toBeTrue()
        ->and($series->canChangeNow($this->company))->toBeFalse();

    $this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH']);
    expect($series->canChangeNow($this->companyB))->toBeFalse()
        ->and($series->whyNot($this->companyB))->toContain('new session');
});

// ------------------------------------------------------------ 3 reports

it('filters the collection report and dues by school, and shows it only with two companies', function () {
    $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH']);
    $this->counter->collect($this->bina, 2500, ['mode_code' => 'CASH']);

    $report = app(FeeCollectionReportService::class);
    $range = ['from' => '2026-10-01', 'to' => '2026-10-31', 'show' => 'receipts'];

    expect($report->summary($range)['total'] ?? null)->toEqual(3500.0)
        ->and($report->summary($range + ['company_id' => $this->companyB->id])['total'])->toEqual(2500.0)
        ->and($report->summary($range + ['company_id' => $this->company->id])['total'])->toEqual(1000.0);

    $dues = app(FeeReportService::class);
    expect($dues->dues(['company' => $this->companyB->id])->pluck('student_id')->all())->toBe([$this->bina->id])
        ->and($dues->dues([])->count())->toBe(2);

    Livewire::test(FeeCollectionReport::class)
        ->assertSeeHtml('dusk="filter-company"')
        ->set('company', $this->companyB->id)
        ->assertSee('Bina')
        ->assertDontSee('Asha');

    Livewire::test(FeeDues::class)->set('company', $this->company->id)->assertSee('Asha')->assertDontSee('Bina');

    app(AccountCompanyService::class)->deactivate($this->companyB);
    $this->ctx->forget();
    Livewire::test(FeeCollectionReport::class)->assertDontSeeHtml('dusk="filter-company"');
});

it('filters by company in fee-chart and manual mode too', function () {
    DB::table('schools')->where('id', $this->school->id)->update(['accounts_company_by' => 'manual']);
    app(SchoolContext::class)->forget();
    $this->bina->forceFill(['account_company_id' => $this->companyB->id])->save();

    $ids = fn (int $company) => $this->companies->constrainStudents(Student::query(), 'students.id', [$company])->pluck('id')->all();

    expect($ids($this->companyB->id))->toBe([$this->bina->id])
        ->and($ids($this->company->id))->toBe([$this->asha->id]);
});

// ------------------------------------------------------------ 4 cashier

it('holds a cashier to their own school when the school says so', function () {
    DB::table('schools')->where('id', $this->school->id)->update(['cashier_scope' => 'own']);
    app(SchoolContext::class)->forget();

    $cashier = $this->userWithRole('accountant');
    DB::table('account_company_user')->insert(['company_id' => $this->company->id, 'user_id' => $cashier->id]);
    $this->actingAs($cashier);

    expect(fn () => $this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH']))
        ->toThrow(DomainRefusal::class, 'own school');
    expect($this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH'])->receipt_no)->not->toBe('');

    Livewire::test(CollectFees::class)
        ->assertSee('Asha')
        ->assertDontSee('Bina')
        ->call('collectFor', $this->bina->id)
        ->assertSet('studentId', null);

    // An admin is never held.
    $this->actingAs($this->admin);
    expect($this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH'])->receipt_no)->not->toBe('');
});

it('lets every cashier take every student by default', function () {
    $cashier = $this->userWithRole('accountant');
    DB::table('account_company_user')->insert(['company_id' => $this->company->id, 'user_id' => $cashier->id]);
    $this->actingAs($cashier);

    expect($this->counter->collect($this->bina, 1000, ['mode_code' => 'CASH'])->receipt_no)->not->toBe('');
});

// ------------------------------------------------------------ 5 board change

it('logs a board change going forward from today and leaves earlier receipts where they are', function () {
    $receipt = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-09-10']);

    app(StudentService::class)->updateDetails($this->asha, ['board_code' => 'STATE'], $this->admin->id);

    $change = StudentCompanyChange::query()->sole();
    expect($change->from_company_id)->toBe($this->company->id)
        ->and($change->to_company_id)->toBe($this->companyB->id)
        ->and($change->rule)->toBe('forward')
        ->and($change->effective_on->toDateString())->toBe('2026-10-02')
        ->and($change->receipts_moved)->toBe(0)
        ->and((int) ($this->voucherOf)($receipt)->company_id)->toBe($this->company->id);

    // The next receipt goes to the new company.
    $next = $this->counter->collect($this->asha->refresh(), 1000, ['mode_code' => 'CASH']);
    expect((int) ($this->voucherOf)($next)->company_id)->toBe($this->companyB->id);
});

it('moves this session\'s receipts to the new company: cancelled in the old, posted again in the new', function () {
    $receipt = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-09-10']);
    $old = ($this->voucherOf)($receipt);

    app(StudentCompanyChangeService::class)->withDecision(['rule' => 'move', 'note' => 'Wrong board at admission'], fn () => app(StudentService::class)->updateDetails($this->asha, ['board_code' => 'STATE'], $this->admin->id));

    $old = Voucher::query()->withoutGlobalScope('company')->find($old->id);
    $new = ($this->voucherOf)($receipt);

    expect($old->status)->toBe(Voucher::CANCELLED)
        ->and((int) $new->company_id)->toBe($this->companyB->id)
        ->and($new->total_amount)->toBe('1000.00')
        ->and($new->voucher_date->toDateString())->toBe('2026-09-10')
        ->and(StudentCompanyChange::query()->sole()->receipts_moved)->toBe(1)
        // The receipt itself never changes.
        ->and($receipt->refresh()->receipt_no)->toBe('2026-27/00001');

    // Cash: nothing left in the old company, the money in the new one.
    expect($this->balances->balance($this->ledger('cash')->id))->toBe('0.00')
        ->and($this->inCompany($this->companyB, fn () => $this->balances->balance($this->chart->ledger('cash')->id)))->toBe('1000.00');

    // Cancelling the receipt now reverses the new company's voucher.
    $this->counter->cancel($receipt, 'Bounced');
    expect(Voucher::query()->withoutGlobalScope('company')->find($new->id)->status)->toBe(Voucher::CANCELLED);
});

it('moves receipts dated on or after a past date when going forward from it', function () {
    $early = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-08-10']);
    $late = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-09-20']);

    app(StudentCompanyChangeService::class)->withDecision(['rule' => 'forward', 'effective_on' => '2026-09-01'], fn () => app(StudentService::class)->updateDetails($this->asha, ['board_code' => 'STATE'], $this->admin->id));

    expect((int) ($this->voucherOf)($early)->company_id)->toBe($this->company->id)
        ->and((int) ($this->voucherOf)($late)->company_id)->toBe($this->companyB->id);
});

it('refuses to move receipts out of a locked month, naming it, and saves nothing', function () {
    $receipt = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-09-10']);
    app(FinancialYearService::class)->lockMonth('2026-09-01');

    expect(fn () => app(StudentCompanyChangeService::class)->withDecision(['rule' => 'move'], fn () => app(StudentService::class)->updateDetails($this->asha, ['board_code' => 'STATE'], $this->admin->id)))
        ->toThrow(DomainRefusal::class, 'September 2026');

    expect(StudentCompanyChange::query()->count())->toBe(0)
        ->and($this->asha->refresh()->board_id)->toBe($this->cbse)
        ->and((int) ($this->voucherOf)($receipt)->company_id)->toBe($this->company->id);
});

it('moves a student back and forth without meeting the old cancelled voucher', function () {
    $receipt = $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-09-10']);
    $svc = app(StudentCompanyChangeService::class);

    $svc->withDecision(['rule' => 'move'], fn () => app(StudentService::class)->updateDetails($this->asha, ['board_code' => 'STATE'], $this->admin->id));
    $svc->withDecision(['rule' => 'move'], fn () => app(StudentService::class)->updateDetails($this->asha->refresh(), ['board_code' => 'CBSE'], $this->admin->id));

    expect((int) ($this->voucherOf)($receipt)->company_id)->toBe($this->company->id)
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('1000.00')
        ->and(StudentCompanyChange::query()->count())->toBe(2);
});

it('moves LWTC receipts with the student and keeps the receipt\'s voucher id', function () {
    $lwtc = app(LwtcService::class);
    $lwtc->mark([$this->asha->id], '2026-09-20', null, $this->admin->id);
    $row = LwtcStudent::query()->where('student_id', $this->asha->id)->firstOrFail();
    $lwtc->setDue($row, '3000', $this->admin->id);
    $receipt = $lwtc->receive($row->refresh(), ['amount' => '700', 'received_at' => '2026-09-25 10:00', 'mode_code' => 'CASH'], $this->admin->id);

    app(StudentCompanyChangeService::class)->withDecision(['rule' => 'move'], fn () => app(StudentService::class)->updateDetails($this->asha, ['board_code' => 'STATE'], $this->admin->id));

    $live = app(LwtcPoster::class)->liveVoucher($receipt->id);
    expect((int) $live->company_id)->toBe($this->companyB->id)
        ->and($receipt->refresh()->voucher_id)->toBe($live->id);
});

it('asks on the student form before a board change saves, and saves with the answer', function () {
    $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH', 'on' => '2026-09-10']);

    // The school offers both boards (School details).
    $this->school->boards()->sync([$this->cbse, $this->rbse]);
    app(SchoolContext::class)->forget();

    $form = Livewire::test(StudentForm::class, ['student' => $this->asha])
        // A complete record, as a real one would be.
        ->set('form.is_rte', false)->set('form.is_single_girl_child', false)->set('form.is_single_parent', false)
        ->set('form.is_cwsn', false)->set('form.needs_transport', false)
        ->set('form.father_name', 'Ravi Rao')->set('form.father_mobile', '9876543210')->set('form.mother_name', 'Sita Rao')
        ->set('form.prev_school_name', 'Old School')->set('form.tc_number', 'TC-1')
        ->set('form.board_code', 'STATE')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('companyChange.to', $this->companyB->id)
        ->assertSet('companyRule', 'forward')
        // Forward from today: September's receipt stays where it is.
        ->assertSee('No receipt needs to move.')
        ->assertSee('RBSE School');

    expect(StudentCompanyChange::query()->count())->toBe(0);

    $form->set('companyRule', 'move')
        ->assertSee('1 receipt')
        ->call('confirmCompanyChange')
        ->assertHasNoErrors();

    expect(StudentCompanyChange::query()->sole()->rule)->toBe('move')
        ->and($this->asha->refresh()->board_id)->toBe($this->rbse);
});

// ------------------------------------------------------------ 6 manual mode

it('shows the School / Company field on the student form only in manual mode', function () {
    Livewire::test(StudentForm::class, ['student' => $this->asha])->assertDontSeeHtml('dusk="student-company"');

    DB::table('schools')->where('id', $this->school->id)->update(['accounts_company_by' => 'manual']);
    app(SchoolContext::class)->forget();

    Livewire::test(StudentForm::class, ['student' => $this->asha])
        ->assertSeeHtml('dusk="student-company"')
        ->assertSet('form.account_company_id', '');
});

it('works out the company a manual pick or a board would give before saving', function () {
    $svc = app(StudentCompanyChangeService::class);

    expect($svc->companyAfter($this->asha, ['board_code' => 'STATE']))->toBe($this->companyB->id)
        ->and($svc->companyAfter($this->asha, ['board_code' => 'CBSE']))->toBe($this->company->id);

    DB::table('schools')->where('id', $this->school->id)->update(['accounts_company_by' => 'manual']);
    app(SchoolContext::class)->forget();

    expect($svc->companyAfter($this->asha, ['account_company_id' => (string) $this->companyB->id]))->toBe($this->companyB->id)
        ->and($svc->companyAfter($this->asha, ['account_company_id' => '']))->toBe($this->company->id);
});

// ------------------------------------------------------------ Accounts analytics

it('gives the Accounts analytics fee charts only the open company students', function () {
    $this->counter->collect($this->asha, 1000, ['mode_code' => 'CASH']);
    $this->counter->collect($this->bina, 2500, ['mode_code' => 'CASH']);

    $analytics = app(AccountsAnalyticsService::class);
    $f = $analytics->normalise(['fy' => '2026-04-01', 'from' => '2026-04', 'to' => '2026-10']);

    expect($analytics->feeByClass($f)['paid_total'])->toBe('1000.00')
        ->and($analytics->feeByClass($f)['billed_total'])->toBe('50000.00');

    $inB = $this->inCompany($this->companyB, fn () => $analytics->feeByClass($f));
    expect($inB['paid_total'])->toBe('2500.00')->and($inB['billed_total'])->toBe('50000.00');

    // One company: every student, as before.
    app(AccountCompanyService::class)->deactivate($this->companyB);
    $this->ctx->forget();
    expect(app(AccountsAnalyticsService::class)->feeByClass($f)['paid_total'])->toBe('3500.00');
});
