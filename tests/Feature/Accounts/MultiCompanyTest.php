<?php

use App\Events\FeePaymentRecorded;
use App\Events\FeeReceiptCancelled;
use App\Events\FeeRefunded;
use App\Events\LwtcPaymentRecorded;
use App\Events\LwtcReceiptCancelled;
use App\Exceptions\DomainRefusal;
use App\Listeners\Accounts\FeePoster;
use App\Listeners\Accounts\LwtcPoster;
use App\Models\Accounts\AccountCompany;
use App\Models\Accounts\AccountGroup;
use App\Models\Accounts\AccountSetting;
use App\Models\Accounts\FinancialYear;
use App\Models\Accounts\Ledger;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeChart;
use App\Models\Lookup;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\Accounts\AccountCompanyService;
use App\Services\Accounts\ChartOfAccountsService;
use App\Services\Accounts\FinancialYearService;
use App\Services\Accounts\StudentCompanyResolver;
use App\Support\Context\AccountsContext;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SetsUpAccounts;

/*
| Accounts multi-company, wave 1 (docs/design/accounts-multi-company-contract.md).
|
| Two merged schools in one ERP keep separate books: each is an accounts
| company. A student's fees post into their company's books (by board by
| default), whichever company anybody has open; a cancellation posts in the
| company the receipt went to.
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

    $this->student = fn (?int $boardId, array $extra = []) => Student::factory()->create([
        'school_id' => $this->school->id, 'board_id' => $boardId, 'category_code' => 'GEN',
    ] + $extra);

    /** A fee receipt event: one misc line, paid in cash. */
    $this->receipt = fn (int $receiptId, ?int $studentId, string $amount = '1000.00', string $date = '2026-09-15') => new FeePaymentRecorded(
        schoolId: $this->school->id, receiptId: $receiptId, receiptNo: 'R-'.$receiptId, receiptDate: $date,
        modeCode: 'CASH', totalAmount: $amount,
        heads: [['fee_head_id' => null, 'head_name' => 'Tuition', 'amount' => $amount]],
        fineAmount: '0.00', advanceAmount: '0.00', studentId: $studentId, studentName: 'Student '.$receiptId,
    );

    /** Every voucher of every company, keyed by source_key. scope-exempt: the test reads across companies. */
    $this->companyOf = fn (string $sourceKey) => (int) Voucher::query()->withoutGlobalScope('company')->where('source_key', $sourceKey)->value('company_id');
});

it('makes one default company per school, named after it, with the chart in place', function () {
    expect($this->company->is_default)->toBeTrue()
        ->and($this->company->name)->toBe('Test School')
        ->and($this->ctx->companyId())->toBe($this->company->id)
        ->and(AccountCompany::query()->where('is_default', true)->count())->toBe(1);

    // The second company has its own full chart: its own Cash, not the first company's.
    $cashA = $this->ledger('cash');
    $cashB = $this->inCompany($this->companyB, fn () => $this->ledger('cash'));

    expect($cashB->id)->not->toBe($cashA->id)
        ->and($cashB->company_id)->toBe($this->companyB->id)
        ->and($cashB->name)->toBe($cashA->name);
});

it('hides company B’s vouchers and balances from company A', function () {
    $b = $this->inCompany($this->companyB, fn () => $this->posting->expense($this->ledger('water')->id, '500', $this->ledger('cash')->id, '2026-09-10'));
    $a = $this->posting->expense($this->ledger('water')->id, '200', $this->ledger('cash')->id, '2026-09-10');

    expect(Voucher::query()->find($b->id))->toBeNull()
        ->and(Voucher::query()->pluck('id')->all())->toBe([$a->id])
        ->and($this->balances->balance($this->ledger('cash')->id))->toBe('-200.00')
        ->and($this->balances->balances())->toHaveCount(2);

    $this->inCompany($this->companyB, function () use ($a, $b) {
        expect(Voucher::query()->find($a->id))->toBeNull()
            ->and(Voucher::query()->find($b->id))->not->toBeNull()
            ->and($this->balances->balance($this->ledger('cash')->id))->toBe('-500.00');
    });

    // A ledger of company B cannot be posted to from company A.
    $cashB = $this->inCompany($this->companyB, fn () => $this->ledger('cash')->id);
    expect(fn () => $this->posting->expense($this->ledger('water')->id, '1', $cashB, '2026-09-10'))
        ->toThrow(DomainRefusal::class);
});

it('restarts voucher numbers, years and settings per company', function () {
    $a1 = $this->posting->expense($this->ledger('water')->id, '10', $this->ledger('cash')->id, '2026-09-10');
    $b1 = $this->inCompany($this->companyB, fn () => $this->posting->expense($this->ledger('water')->id, '10', $this->ledger('cash')->id, '2026-09-10'));
    $a2 = $this->posting->expense($this->ledger('water')->id, '10', $this->ledger('cash')->id, '2026-09-11');

    expect($a1->number)->toBe('PV/2026-27/0001')
        ->and($b1->number)->toBe('PV/2026-27/0001')
        ->and($a2->number)->toBe('PV/2026-27/0002')
        ->and($a1->financial_year_id)->not->toBe($b1->financial_year_id);

    // A month locked in A is open in B.
    app(FinancialYearService::class)->lockMonth('2026-09-01');
    expect(fn () => $this->posting->expense($this->ledger('water')->id, '1', $this->ledger('cash')->id, '2026-09-12'))->toThrow(DomainRefusal::class);
    $b2 = $this->inCompany($this->companyB, fn () => $this->posting->expense($this->ledger('water')->id, '1', $this->ledger('cash')->id, '2026-09-12'));
    expect($b2->number)->toBe('PV/2026-27/0002');

    // Settings are each company's own.
    AccountSetting::current()->fill(['basis' => AccountSetting::ACCRUAL])->save();
    expect($this->inCompany($this->companyB, fn () => AccountSetting::current()->basis))->toBe(AccountSetting::CASH)
        ->and(FinancialYear::query()->count())->toBe(1);
});

it('posts an RBSE student’s fees to company B and a CBSE student’s to company A, whatever company is open', function () {
    $cbse = ($this->student)($this->cbse);
    $rbse = ($this->student)($this->rbse);

    // An accountant ticked for both companies, with company B open in Accounts.
    $accountant = $this->userWithRole('accountant');
    $accountant->accountCompanies()->attach([$this->company->id, $this->companyB->id]);
    $this->actingAs($accountant);
    $this->ctx->switchTo($accountant, $this->companyB->id);
    $this->ctx->followUser();
    expect($this->ctx->companyId())->toBe($this->companyB->id);

    $poster = app(FeePoster::class);
    $va = $poster->receipt(($this->receipt)(1, $cbse->id));
    $vb = $poster->receipt(($this->receipt)(2, $rbse->id));

    expect($va->company_id)->toBe($this->company->id)
        ->and($vb->company_id)->toBe($this->companyB->id)
        ->and($va->number)->toBe('RV/2026-27/0001')
        ->and($vb->number)->toBe('RV/2026-27/0001')
        // The open company did not move.
        ->and($this->ctx->companyId())->toBe($this->companyB->id);

    // Each company's cash holds only its own student's money.
    $cash = fn () => $this->balances->balance($this->chart->ledgerId('cash'));
    expect($this->inCompany($this->company, $cash))->toBe('1000.00')
        ->and($this->inCompany($this->companyB, $cash))->toBe('1000.00');

    // A replay finds the same voucher and writes nothing.
    expect($poster->receipt(($this->receipt)(2, $rbse->id))->id)->toBe($vb->id);

    // Through the real event, like Collect fees does.
    event(($this->receipt)(3, $rbse->id, '250.00'));
    expect(($this->companyOf)(FeePoster::receiptKey(3)))->toBe($this->companyB->id);
});

it('cancels a receipt in the company it was posted in, even after the student moved company', function () {
    $rbse = ($this->student)($this->rbse);
    $poster = app(FeePoster::class);
    $original = $poster->receipt(($this->receipt)(10, $rbse->id));
    expect($original->company_id)->toBe($this->companyB->id);

    // The student's board now belongs to company A, and company A is current.
    app(AccountCompanyService::class)->assignBoards($this->company, [$this->cbse, $this->rbse]);
    expect(app(StudentCompanyResolver::class)->companyIdFor($rbse))->toBe($this->company->id);

    $reversal = $poster->cancellation(new FeeReceiptCancelled(
        schoolId: $this->school->id, receiptId: 10, receiptNo: 'R-10', reason: 'Wrong amount', cancelledOn: '2026-09-16',
    ));

    expect($reversal)->not->toBeNull()
        ->and($reversal->company_id)->toBe($this->companyB->id)
        ->and($reversal->reversal_of_id)->toBe($original->id)
        ->and($this->ctx->companyId())->toBe($this->company->id);

    $this->inCompany($this->companyB, function () use ($original) {
        expect(Voucher::query()->find($original->id)->status)->toBe(Voucher::CANCELLED)
            ->and($this->balances->balance($this->chart->ledgerId('cash')))->toBe('0.00');
    });

    // A refund names no receipt: it leaves the student's company of today.
    $refund = $poster->refund(new FeeRefunded(
        schoolId: $this->school->id, ledgerEntryId: 77, studentId: $rbse->id, amount: '100.00', advanceAmount: '0.00',
        modeCode: 'CASH', refundedOn: '2026-09-20', reason: 'Excess',
    ));
    expect($refund->company_id)->toBe($this->company->id);
});

it('follows the LWTC receipt and its cancellation the same way', function () {
    $rbse = ($this->student)($this->rbse);
    $poster = app(LwtcPoster::class);

    $v = $poster->receipt(new LwtcPaymentRecorded(
        schoolId: $this->school->id, receiptId: 5, receiptNo: 'L-5', receivedOn: '2026-09-15',
        modeCode: 'CASH', amount: '300.00', studentId: $rbse->id, studentName: 'Left student',
    ));
    expect($v->company_id)->toBe($this->companyB->id);

    $reversal = $poster->cancellation(new LwtcReceiptCancelled(schoolId: $this->school->id, receiptId: 5, receiptNo: 'L-5', reason: 'Typed twice'));
    expect($reversal->company_id)->toBe($this->companyB->id);
});

it('finds the company by fee chart, or by hand, when the school says so', function () {
    $resolver = fn () => app(StudentCompanyResolver::class);

    // By fee chart: the class's main chart is the first chart.
    DB::table('schools')->where('id', $this->school->id)->update(['accounts_company_by' => 'fee_chart']);
    app(SchoolContext::class)->forget();

    $chart = FeeChart::create(['name' => 'RBSE fees', 'sort_order' => 1]);
    $other = FeeChart::create(['name' => 'Other fees', 'sort_order' => 2]);
    app(AccountCompanyService::class)->assignFeeCharts($this->companyB, [$chart->id]);

    $class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $onChart = ($this->student)($this->cbse);
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
        'student_id' => $onChart->id, 'school_class_id' => $class->id, 'status' => 'ACTIVE',
    ]);
    $noEnrollment = ($this->student)($this->rbse);

    expect($resolver()->mode())->toBe('fee_chart')
        ->and($resolver()->companyIdFor($onChart))->toBe($this->companyB->id)
        // The board no longer decides; no enrollment -> no chart -> default.
        ->and($resolver()->companyIdFor($noEnrollment))->toBe($this->company->id)
        ->and($resolver()->unmappedCount())->toBe(1);

    expect(app(FeePoster::class)->receipt(($this->receipt)(20, $onChart->id))->company_id)->toBe($this->companyB->id);

    // By hand: students.account_company_id; empty -> default.
    DB::table('schools')->where('id', $this->school->id)->update(['accounts_company_by' => 'manual']);
    app(SchoolContext::class)->forget();
    $picked = ($this->student)(null, ['account_company_id' => $this->companyB->id]);

    expect($resolver()->companyIdFor($picked))->toBe($this->companyB->id)
        ->and($resolver()->companyIdFor($onChart))->toBe($this->company->id)
        ->and($resolver()->companyIdsFor([$picked->id, $onChart->id]))->toBe([$picked->id => $this->companyB->id, $onChart->id => $this->company->id]);
});

it('sends a student with no board, an unmapped board or a switched-off company to the default company', function () {
    $noBoard = ($this->student)(null);
    $icse = ($this->student)((int) Lookup::query()->where('school_id', 0)->where('type', 'board')->where('code', 'ICSE')->value('id'));
    $rbse = ($this->student)($this->rbse);
    $resolver = app(StudentCompanyResolver::class);

    expect($resolver->companyIdFor($noBoard))->toBe($this->company->id)
        ->and($resolver->companyIdFor($icse))->toBe($this->company->id)
        ->and($resolver->companyIdFor($rbse))->toBe($this->companyB->id)
        ->and($resolver->unmappedCount())->toBe(2);

    app(AccountCompanyService::class)->deactivate($this->companyB);

    expect(app(StudentCompanyResolver::class)->companyIdFor($rbse))->toBe($this->company->id)
        ->and(app(FeePoster::class)->receipt(($this->receipt)(30, $rbse->id))->company_id)->toBe($this->company->id);
});

it('lets admin open every company and an accountant only the ticked ones', function () {
    $third = $this->makeCompany(['name' => 'Trust books']);
    $ids = fn ($user) => $this->ctx->allowedCompanies($user)->pluck('id')->all();

    $admin = $this->userWithRole('admin');
    expect($ids($admin))->toBe([$this->company->id, $this->companyB->id, $third->id])
        ->and($ids($this->admin))->toHaveCount(3);

    $accountant = $this->userWithRole('accountant');
    expect($ids($accountant))->toBe([]);

    $accountant->accountCompanies()->attach($this->companyB->id);
    expect($ids($accountant))->toBe([$this->companyB->id])
        ->and($this->ctx->canAccess($this->company->id, $accountant))->toBeFalse()
        ->and(fn () => $this->ctx->switchTo($accountant, $this->company->id))->toThrow(DomainRefusal::class);

    // On an Accounts screen the accountant lands in the one company they may open.
    $this->actingAs($accountant);
    $this->ctx->forget();
    $this->ctx->followUser();
    expect($this->ctx->companyId())->toBe($this->companyB->id);

    // A switched-off company is nobody's to open.
    app(AccountCompanyService::class)->deactivate($third);
    expect($ids($admin))->toBe([$this->company->id, $this->companyB->id]);

    // Outside Accounts screens nothing follows the user: the default company.
    $this->ctx->forget();
    expect($this->ctx->companyId())->toBe($this->company->id);
});

it('gives everyone the only company of a one-company school without ticks', function () {
    app(AccountCompanyService::class)->deactivate($this->companyB);
    $accountant = $this->userWithRole('accountant');

    expect($this->ctx->allowedCompanies($accountant)->pluck('id')->all())->toBe([$this->company->id]);
});

it('puts the previous company back after forCompany, also when it throws, and refuses a stranger', function () {
    expect(fn () => $this->inCompany($this->companyB, fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class)
        ->and($this->ctx->companyId())->toBe($this->company->id)
        ->and(fn () => $this->ctx->forCompany(999999, fn () => null))->toThrow(DomainRefusal::class);

    $inner = $this->inCompany($this->companyB, fn () => [$this->ctx->companyId(), $this->inCompany($this->company, fn () => $this->ctx->companyId()), $this->ctx->companyId()]);
    expect($inner)->toBe([$this->companyB->id, $this->company->id, $this->companyB->id]);
});

it('keeps one default company and refuses to switch it off', function () {
    $service = app(AccountCompanyService::class);

    expect(fn () => $service->deactivate($this->company))->toThrow(DomainRefusal::class)
        ->and(fn () => $service->create(['name' => 'RBSE School']))->toThrow(DomainRefusal::class);

    $service->setDefault($this->companyB);
    expect(AccountCompany::query()->where('is_default', true)->pluck('id')->all())->toBe([$this->companyB->id])
        ->and($this->ctx->defaultCompanyId())->toBe($this->companyB->id);
});

it('gives a Tally-chart company Tally’s groups and the essentials, and the rest on first use', function () {
    $tally = $this->makeCompany(['name' => 'Tally Trust', 'chart' => 'tally']);
    $rbse = ($this->student)($this->rbse);
    app(AccountCompanyService::class)->assignBoards($tally, [$this->rbse]);

    $this->inCompany($tally, function () {
        $primary = collect(ChartOfAccountsService::definition())->whereNotNull('tally')->count();

        expect(AccountGroup::query()->count())->toBe($primary)
            ->and(Ledger::query()->pluck('system_key')->sort()->values()->all())
            ->toBe(collect(ChartOfAccountsService::TALLY_ESSENTIALS)->sort()->values()->all());
    });

    // A fee receipt lays "Other income" (misc income) down on its own.
    $v = app(FeePoster::class)->receipt(($this->receipt)(40, $rbse->id));
    expect($v->company_id)->toBe($tally->id);

    $this->inCompany($tally, function () {
        expect(AccountGroup::query()->where('system_key', 'other_income')->exists())->toBeTrue()
            ->and(Ledger::query()->where('system_key', 'misc_income')->exists())->toBeTrue()
            ->and(Ledger::query()->where('system_key', 'electricity')->exists())->toBeFalse()
            ->and($this->chart->group('fee_income')->parent->system_key)->toBe('tally_direct_incomes');
    });
});

it('runs the company migrations again without changing a balance', function () {
    $this->posting->expense($this->ledger('water')->id, '700', $this->ledger('bank')->id, '2026-09-10');
    $this->posting->income($this->ledger('donation')->id, '900', $this->ledger('cash')->id, '2026-09-11');
    $this->inCompany($this->companyB, fn () => $this->posting->income($this->ledger('donation')->id, '50', $this->ledger('cash')->id, '2026-09-11'));

    $snapshot = fn () => [
        $this->balances->balances(),
        $this->inCompany($this->companyB, fn () => $this->balances->balances()),
        // scope-exempt: every voucher's company, before and after.
        Voucher::query()->withoutGlobalScope('company')->orderBy('id')->pluck('company_id', 'id')->all(),
    ];

    $before = $snapshot();

    // Resumable: every step checks first, so a second run changes nothing.
    foreach ([
        '2026_11_18_100500_create_default_account_companies',
        '2026_11_18_100600_add_company_id_to_accounts_tables',
        '2026_11_18_100700_swap_accounts_unique_keys_to_company',
    ] as $name) {
        (require database_path("migrations/{$name}.php"))->up();
    }

    expect($snapshot())->toBe($before)
        ->and(AccountCompany::query()->count())->toBe(2);
});
