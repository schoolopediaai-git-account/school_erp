<?php

use App\Listeners\Accounts\FeePoster;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeHead;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeEntryRemovalService;
use App\Services\FeeLedgerService;
use App\Services\FeePaymentImportService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Fees\FeeRules;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;

/*
| A school's sheet of fees already taken, brought in as receipts through the
| counter's own collect(): matched by admission number and fee type, never
| more than the bill has left, no late fee, one receipt per student, day and
| mode - and every row left out says why.
*/

beforeEach(function () {
    $this->startedAt = time();
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $lkg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'LKG', 'name' => 'LKG', 'sequence' => 20]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    // A late fee the counter would charge, and the order rule on: the import must use neither.
    FeeFineRule::create(['school_id' => $this->school->id, 'mode' => 'PER_DAY', 'grace_days' => 0, 'amount' => 10, 'percent' => 0, 'cap_percent' => 100]);
    FeeBillingRule::create(['school_id' => $this->school->id, 'mid_year_from' => 'SESSION_START', 'collect_in_order' => true]);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-10', graceDays: 7, names: [1 => 'April-June', 2 => 'July-Sept', 3 => 'Oct-Dec', 4 => 'Jan-Mar']);

    $structure = $fees->saveStructure(['code' => 'LKG', 'name' => 'LKG', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 21600]]);
    $fees->setScopes($version, [['school_class_id' => $lkg->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);

    foreach ([['889923', 'Sidharth', 'Yadav'], ['889924', 'Kartik', 'Sharma']] as [$adm, $first, $last]) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm,
            'first_name' => $first, 'middle_name' => null, 'last_name' => $last,
        ]);

        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $lkg->id, 'status' => 'ACTIVE',
        ]);

        $ledger->raiseDemands($ledger->assign($student, $version), '2026-04-01');
    }

    $this->sidharth = Student::where('admission_no', '889923')->sole();
    $this->kartik = Student::where('admission_no', '889924')->sole();
    $this->import = app(FeePaymentImportService::class);
});

afterEach(function () {
    if (isset($this->file) && is_file($this->file)) {
        unlink($this->file);
    }

    // The command's report workbooks made by this test.
    foreach (glob(storage_path('app/imports/fee-payments-dry-run-*.xlsx')) ?: [] as $report) {
        if (filemtime($report) >= $this->startedAt) {
            unlink($report);
        }
    }
});

/** A workbook with a decoy first sheet and the "Fee Payments" sheet; returns its path. */
function feePaymentsBook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'feepay').'.xlsx';

    Sheet::writeBook($path, [
        ['name' => 'Sheet1', 'headings' => ['Note'], 'rows' => [['left the school']]],
        [
            'name' => 'Fee Payments',
            'headings' => ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Mode'],
            'rows' => $rows,
        ],
    ]);

    return $path;
}

/** The sheet line (header is line 1) => why it is left out. */
function reasons(array $result): array
{
    return collect($result['rejected'])->mapWithKeys(fn ($r) => [$r['row'] => $r['reason']])->all();
}

function goodAndBadRows(): array
{
    return [
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5400, '', 'cash'],
        /* 3 */ ['889923', 'SIDHARTH  YADAV', '15/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 2000, ' ', 'cash'],
        /* 4 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '3rd Instalment (Oct-Dec)', 1000, '', 'online'],
        /* 5 */ ['889923', 'Sidharth Yadav', '20/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 5000, '', 'cash'],
        /* 6 */ ['999999', 'Nobody', '20/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 100, '', 'cash'],
        /* 7 */ ['889923', 'Bhuvi Mangal', '20/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 100, '', 'cash'],
        /* 8 */ ['889924', 'Kartik', '29/04/2026', '2025-26', 'Instalment Fee', '1st Instalment (April-June)', 100, '', 'cash'],
        /* 9 */ ['889924', 'Kartik', '01/04/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 6800, '', 'online'],
        /* 10 */ ['889924', 'Kartik', '01/05/2026', '2026-27', 'Instalment Fee', 'Annual charges', 500, '', 'cash'],
        /* 11 */ ['889924', 'Kartik', '01/05/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 500, '', 'barter'],
        /* 12 */ ['889924', 'Kartik', '01/05/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 500, 'abc', 'cash'],
        /* 13 */ ['889924', 'Kartik Sharma', '01/05/2026', '2026-27', 'Instalment Fee', '2nd Instalment (April-June)', 500, '', 'cash'],
        // Part of the 1st and part of the 2nd on one day: one receipt would spread it oldest first.
        /* 14 */ ['889924', 'Kartik Sharma', '02/05/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 1000, '', 'cash'],
        /* 15 */ ['889924', 'Kartik Sharma', '02/05/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 1000, '', 'cash'],
    ];
}

it('imports the matching rows as receipts and says why every other row is left out', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $result = $this->import->import($this->import->read($this->file), true, $this->admin);

    expect(collect($result['imported'])->pluck('row')->all())->toBe([2, 3, 4, 14, 15])
        ->and(reasons($result))->toBe([
            5 => 'Paid ₹5,000 but only ₹3,400 is left on Tuition Fee July-Sept.',
            6 => 'Admission no 999999 is not in the ERP.',
            7 => 'Admission no 889923 is Sidharth Yadav in the ERP, but the sheet says Bhuvi Mangal.',
            // A 2025-26 row is last year's fee taken this year (owner, 2026-11-01).
            8 => 'Previous year fee: no previous-year dues are entered for this student in the ERP. Add them on Collect fees -> Previous year dues first.',
            9 => 'Previous year fee: no previous-year dues are entered for this student in the ERP. Add them on Collect fees -> Previous year dues first.',
            10 => 'Fees Type "Annual charges" is not in the form "1st Instalment (April-June)".',
            11 => reasons($result)[11],
            12 => 'Fine "abc" is not an amount.',
            13 => 'Fees Type says instalment 2, but April-June is instalment 1 in the ERP.',
        ])
        ->and(reasons($result)[11])->toStartWith('Mode "barter" is not one of the school\'s payment modes (Cash');
});

it('groups one student\'s day and mode into one receipt, posts it to accounts, and charges no late fee', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $this->import->import($this->import->read($this->file), true, $this->admin);

    $receipts = FeeReceipt::with('lines', 'mode')->orderBy('id')->get();
    $sidharthCash = $receipts->first(fn ($r) => $r->student_id === $this->sidharth->id && $r->mode->code === 'CASH');
    $sidharthOnline = $receipts->first(fn ($r) => $r->student_id === $this->sidharth->id && $r->mode->code === 'ONLINE');

    // Rows 2 + 3 (cash) are one receipt; row 4 (online) its own; rows 14 and 15 split.
    expect($receipts)->toHaveCount(4)
        ->and((float) $sidharthCash->total_amount)->toBe(7400.0)
        ->and($sidharthCash->lines)->toHaveCount(2)
        ->and($sidharthCash->lines->pluck('instalment_seq')->all())->toBe([1, 2])
        ->and($sidharthCash->lines->pluck('principal_amount')->map(fn ($a) => (float) $a)->all())->toBe([5400.0, 2000.0])
        ->and($sidharthCash->receipt_date->toDateString())->toBe('2026-07-15')
        ->and($sidharthCash->remark)->toBe('Fee payments sheet rows 2, 3')
        ->and($sidharthCash->collected_by)->toBe($this->admin->id)
        ->and((float) $sidharthOnline->total_amount)->toBe(1000.0)
        ->and($sidharthOnline->lines->sole()->instalment_seq)->toBe(3);

    $kartik = $receipts->where('student_id', $this->kartik->id)->values();
    expect($kartik)->toHaveCount(2)
        ->and($kartik->map(fn ($r) => $r->lines->sole()->instalment_seq)->all())->toBe([1, 2]);

    // Two months late, yet no late fee anywhere.
    expect(FeeLedgerEntry::where('type', FeeLedgerEntry::FINE)->count())->toBe(0)
        ->and((float) FeeReceipt::sum('fine_amount'))->toBe(0.0);

    // Each receipt is a voucher on its own day: Dr cash / bank, Cr the fee head.
    foreach ($receipts as $receipt) {
        $voucher = Voucher::with('lines')->where('source_key', FeePoster::receiptKey($receipt->id))->sole();
        expect($voucher->voucher_date->toDateString())->toBe($receipt->receipt_date->toDateString())
            ->and((float) $voucher->lines->sum('debit_amount'))->toBe((float) $receipt->total_amount)
            ->and((float) $voucher->lines->sum('credit_amount'))->toBe((float) $receipt->total_amount);
    }
});

it('notes a row that leaves an earlier instalment unpaid, instead of refusing it', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $result = $this->import->import($this->import->read($this->file), true, $this->admin);

    $notes = collect($result['imported'])->mapWithKeys(fn ($r) => [$r['row'] => $r['note']])->all();

    expect($notes[4])->toBe('Earlier instalment still unpaid: Tuition Fee July-Sept.')
        ->and($notes[2])->toBeNull()
        ->and($notes[15])->toBe('Earlier instalment still unpaid: Tuition Fee April-June.');
});

it('writes nothing on a dry run, and says the same', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $dry = $this->import->import($this->import->read($this->file), false);

    expect(FeeReceipt::count())->toBe(0)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::PAYMENT)->count())->toBe(0)
        ->and(Voucher::count())->toBe(0)
        ->and(collect($dry['imported'])->pluck('row')->all())->toBe([2, 3, 4, 14, 15])
        ->and(count($dry['receipts']))->toBe(4);
});

it('does not bring a row in twice', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $this->import->import($this->import->read($this->file), true, $this->admin);
    $again = $this->import->import($this->import->read($this->file), true, $this->admin);

    expect($again['imported'])->toBe([])
        ->and(reasons($again)[2])->toStartWith('Already imported as receipt ')
        ->and(FeeReceipt::count())->toBe(4);
});

it('runs from the command, dry, and writes the report workbook', function () {
    $this->file = feePaymentsBook(goodAndBadRows());

    $this->artisan('fees:import-payments', ['file' => $this->file, '--dry-run' => true])
        ->expectsOutputToContain('Dry run: nothing was changed')
        ->assertSuccessful();

    expect(FeeReceipt::count())->toBe(0)
        ->and(FeeDemand::count())->toBe(8);
});

it('enters previous-year dues for a "Previous Year Fee" row and imports its payment, credited to previous year fees', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $result = $this->import->import($this->import->read($this->file), true, $this->admin, false, true);

    // Row 9 ("Previous Year Fee", 6,800) and row 8 (an "Instalment Fee" row of
    // session 2025-26, 100) are both last year's fee: one dues line of 6,900.
    $due = FeePreviousYearDue::sole();
    $receipt = FeeReceipt::with('lines')->whereHas('lines', fn ($q) => $q->where('fee_demand_id', $due->fee_demand_id))->orderBy('id')->first();
    $voucher = Voucher::with('lines.ledger')->where('source_key', FeePoster::receiptKey($receipt->id))->sole();

    expect($result['previous_dues'])->toHaveCount(1)
        ->and($due->student_id)->toBe($this->kartik->id)
        ->and((float) $due->amount)->toBe(6900.0)
        ->and($due->for_year)->toBe('2025-26')
        ->and(collect($result['imported'])->pluck('row')->all())->toContain(8, 9)
        ->and((float) $receipt->total_amount)->toBe(6800.0)
        ->and($receipt->receipt_date->toDateString())->toBe('2026-04-01')
        ->and($voucher->lines->firstWhere('credit_amount', '>', 0)->ledger->system_key)->toBe('previous_year_fees')
        ->and(FeeDemand::find($due->fee_demand_id)->balance())->toBe(0.0);
});

it('takes the previous-year dues back after a dry run', function () {
    $this->file = feePaymentsBook(goodAndBadRows());
    $dry = $this->import->import($this->import->read($this->file), false, null, false, true);

    expect($dry['previous_dues'])->toHaveCount(1)
        ->and(collect($dry['imported'])->pluck('row')->all())->toContain(9)
        ->and(FeePreviousYearDue::count())->toBe(0)
        ->and(FeeReceipt::count())->toBe(0);
});

it('turns the late fee off on the school\'s own rule, keeping the rest of it', function () {
    $overdue = $this->sidharth;
    $before = app(FeeCalculationService::class)->quote($overdue, '2026-10-31', $this->session->id)['lines'][0]['fine'];

    $switch = $this->import->turnLateFeeOff();
    $rule = FeeFineRule::sole();

    expect($before)->toBeGreaterThan(0.0)
        ->and($switch['before']['mode'])->toBe('PER_DAY')
        ->and($rule->mode)->toBe(FeeRules::FINE_NONE)
        ->and($rule->amount)->toBe(10.0)
        ->and($rule->grace_days)->toBe(0)
        ->and(app(FeeCalculationService::class)->quote($overdue, '2026-10-31', $this->session->id)['lines'][0]['fine'])->toBe(0.0);
});

it('carries money over the named instalment to the next ones, then to earlier ones still owing (owner, 2026-11-01)', function () {
    // 5,400 a quarter.
    $this->file = feePaymentsBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 8000, '', 'cash'],
        /* 3 */ ['889924', 'Kartik Sharma', '15/07/2026', '2026-27', 'Instalment Fee', '4th Instalment (Jan-Mar)', 12000, '', 'cash'],
        /* 4 */ ['889924', 'Kartik Sharma', '20/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 20000, '', 'cash'],
    ]);

    // Without --carry-over, both are too much for the instalment they name.
    $plain = $this->import->import($this->import->read($this->file), false);
    expect(reasons($plain))->toHaveKeys([2, 3]);

    $result = $this->import->import($this->import->read($this->file), true, $this->admin, false, false, true);
    $left = fn (Student $s) => FeeDemand::where('student_id', $s->id)->orderBy('due_date')->get()
        ->map(fn (FeeDemand $d) => round((float) $d->gross_amount - app(FeeCalculationService::class)->paidSoFar($d), 2))->all();

    // Sidharth: 5,400 on April-June, 2,600 on July-Sept.
    // Kartik: Jan-Mar, then the oldest still owing, are the lines chosen (Jan-Mar,
    // April-June, July-Sept); the counter spreads the 12,000 over them oldest
    // first, as it does every receipt - so Jan-Mar keeps 4,200 owing.
    // His 20,000 for April-June is more than the 9,600 left in the whole year: left out, with the reason.
    expect(collect($result['imported'])->pluck('row')->all())->toBe([2, 3])
        ->and(reasons($result)[4])->toContain('but only ₹9,600 is left')
        ->and(collect($result['imported'])->firstWhere('row', 2)['note'])->toContain('Paid in order:')
        ->and($left($this->sidharth))->toBe([0.0, 2800.0, 5400.0, 5400.0])
        ->and($left($this->kartik))->toBe([0.0, 0.0, 5400.0, 4200.0]);
});

it('never puts more on an instalment than its assigned fee, even with a late fee the ERP charged on it (owner, 2026-11-25)', function () {
    // 5,400 a quarter; the ERP charged a 300 late fee on April-June.
    $first = FeeDemand::where('student_id', $this->sidharth->id)->orderBy('due_date')->first();
    app(FeeLedgerService::class)->fine($first, 300, '2026-07-01', 'Late fee');

    $this->file = feePaymentsBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5700, '', 'cash'],
    ]);

    // Without --carry-over the 300 over the fee has nowhere to go.
    $plain = $this->import->import($this->import->read($this->file), false);
    expect(reasons($plain)[2])->toContain('but only ₹5,400 is left');

    $result = $this->import->import($this->import->read($this->file), true, $this->admin, false, false, true);
    $paid = FeeDemand::where('student_id', $this->sidharth->id)->orderBy('due_date')->get()
        ->map(fn (FeeDemand $d) => app(FeeCalculationService::class)->paidSoFar($d))->all();

    // 5,400 on April-June, 300 on July-Sept - no advance.
    expect(collect($result['imported'])->pluck('row')->all())->toBe([2])
        ->and($paid)->toBe([5400.0, 300.0, 0.0, 0.0])
        ->and((float) FeeReceipt::where('student_id', $this->sidharth->id)->sole()->advance_amount)->toBe(0.0);
});

it('says who imported a payment and when, on the receipt, the discount and the voucher, and lets it be deleted like any other (owner, 2026-12-30)', function () {
    $this->travelTo('2026-12-30 16:20:00');
    $this->file = feePaymentsFullBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5000, '', '', 400, 'cash', 'Settled'],
    ]);
    $this->import->import($this->import->read($this->file), true, $this->admin);

    $receipt = FeeReceipt::sole();
    $voucher = Voucher::where('source_key', FeePoster::receiptKey($receipt->id))->sole();
    $discount = FeeLedgerEntry::where('type', FeeLedgerEntry::WAIVER)->sole();

    // Dated the sheet's day, entered now by the person importing.
    expect($receipt->receipt_date->toDateString())->toBe('2026-07-15')
        ->and($receipt->created_at->format('Y-m-d H:i'))->toBe('2026-12-30 16:20')
        ->and($receipt->collected_by)->toBe($this->admin->id)
        ->and($voucher->voucher_date->toDateString())->toBe('2026-07-15')
        ->and($voucher->created_at->format('Y-m-d H:i'))->toBe('2026-12-30 16:20')
        ->and($voucher->created_by)->toBe($this->admin->id)
        ->and($discount->value_date->toDateString())->toBe('2026-07-15')
        ->and($discount->posted_at->format('Y-m-d H:i'))->toBe('2026-12-30 16:20')
        ->and($discount->created_by)->toBe($this->admin->id);

    // It is on Fee transactions, and Delete there takes it out of Accounts too.
    $lines = app(FeeCollectionReportService::class);
    $filters = ['from' => '2026-07-15', 'to' => '2026-07-15', 'show' => 'both'];
    expect($lines->lines($filters)->get())->toHaveCount(2);

    $removal = app(FeeEntryRemovalService::class);
    $removal->receipt($receipt, 'Wrong entry', $this->admin);
    $removal->relief($discount, 'Wrong entry', $this->admin);

    expect(FeeReceipt::count())->toBe(0)
        ->and(Voucher::where('source_key', FeePoster::receiptKey($receipt->id))->count())->toBe(0)
        ->and($lines->lines($filters)->get())->toHaveCount(0)
        ->and((float) FeeLedgerEntry::where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe(0.0);
});

it('takes off the late fee the ERP had charged once the sheet clears the fee, and only then (owner, 2026-12-30)', function () {
    $calc = app(FeeCalculationService::class);
    $ledger = app(FeeLedgerService::class);
    [$q1, $q2, $q3] = FeeDemand::where('student_id', $this->sidharth->id)->orderBy('due_date')->get()->all();
    [$k1, $k2] = FeeDemand::where('student_id', $this->kartik->id)->orderBy('due_date')->get()->all();

    // The ERP charged these before the old payments came in.
    foreach ([$q1, $q2, $q3, $k1, $k2] as $demand) {
        $ledger->fine($demand, 200, '2026-12-04', 'Late fee');
        $ledger->fine($demand, 100, '2026-12-23', 'Late fee');
    }

    $this->file = feePaymentsFullBook([
        // Cleared by money alone, by money + discount in two receipts, by discount alone.
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5400, '', '', '', 'cash', ''],
        /* 3 */ ['889923', 'Sidharth Yadav', '16/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 5000, '', '', '', 'cash', ''],
        /* 4 */ ['889923', 'Sidharth Yadav', '17/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', '', '', '', 400, '', 'Settled'],
        /* 5 */ ['889923', 'Sidharth Yadav', '17/07/2026', '2026-27', 'Instalment Fee', '3rd Instalment (Oct-Dec)', '', '', '', 5400, '', 'Settled'],
        // Cleared with a fine of its own on the sheet; and a fee still owing.
        /* 6 */ ['889924', 'Kartik Sharma', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5400, 50, '', '', 'cash', ''],
        /* 7 */ ['889924', 'Kartik Sharma', '16/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 1000, '', '', '', 'cash', ''],
    ]);
    $sheet = $this->import->read($this->file);

    // Check changes nothing.
    $this->import->import($sheet, false, $this->admin);
    expect($calc->postedFine($q1))->toBe(300.0);

    $result = $this->import->import($sheet, true, $this->admin);

    expect(reasons($result))->toBe([]);

    foreach ([$q1, $q2, $q3] as $demand) {
        expect($calc->postedFine($demand))->toBe(0.0)->and($demand->fresh()->balance())->toBe(0.0);
    }

    // The sheet's own 50 stays, paid; the unpaid 300 is off.
    expect($calc->postedFine($k1))->toBe(50.0)
        ->and($calc->finePaidSoFar($k1))->toBe(50.0)
        ->and($k1->fresh()->balance())->toBe(0.0)
        // Fee still owing: its late fee stays.
        ->and($calc->postedFine($k2))->toBe(300.0)
        ->and($k2->fresh()->balance())->toBe(4700.0);

    // Undone today, not on the sheet's day; and no later run puts it back.
    $undone = FeeLedgerEntry::where('fee_demand_id', $q1->id)->where('type', 'reversal')->get();
    expect($undone)->toHaveCount(2)
        ->and($undone[0]->value_date->toDateString())->toBe(now()->toDateString());

    $calc->refresh($this->sidharth, '2026-12-31', $this->session->id);
    expect($calc->postedFine($q1))->toBe(0.0)->and($calc->postedFine($q2))->toBe(0.0);
});

it('brings a corrected sheet in again by admission number, deleting what the earlier import wrote for its students (owner, 2026-11-25)', function () {
    $quarters = fn (Student $s) => FeeDemand::where('student_id', $s->id)->orderBy('due_date')->get();

    // First run: Sidharth 5,400 + a 300 discount on July-Sept, Kartik 2,000.
    $this->file = feePaymentsFullBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5400, '', '', '', 'cash', ''],
        /* 3 */ ['889923', 'Sidharth Yadav', '16/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 1000, '', '', 300, 'online', 'Typo'],
        /* 4 */ ['889924', 'Kartik Sharma', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 2000, '', '', '', 'cash', ''],
    ]);
    $this->import->import($this->import->read($this->file), true, $this->admin);
    unlink($this->file);

    $old = FeeReceipt::where('student_id', $this->sidharth->id)->pluck('id')->all();
    $oldVouchers = Voucher::whereIn('source_key', array_map(fn ($id) => FeePoster::receiptKey($id), $old))->pluck('id')->all();
    expect($old)->toHaveCount(2)->and($oldVouchers)->toHaveCount(2);

    // A receipt taken at the counter afterwards: never touched.
    $counter = app(FeeCollectionService::class)->collect($this->sidharth, 500, ['mode_code' => 'CASH', 'on' => '2026-08-01', 'fines' => false]);

    // The corrected sheet: Sidharth's April-June was 5,000, and no July row. Kartik is not in it.
    $this->file = feePaymentsFullBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 5000, '', '', '', 'cash', ''],
    ]);
    $sheet = $this->import->read($this->file);

    // Off: as before, the row is already in.
    expect(reasons($this->import->import($sheet, false))[2])->toStartWith('Already imported as receipt ');

    // A check with Replace deletes nothing, and says what Import would.
    $check = $this->import->import($sheet, false, $this->admin, replace: true);
    expect($check['imported'])->toHaveCount(1)
        ->and($check['replaced'])->toMatchArray(['students' => 1, 'receipts' => 2, 'amount' => 6400.0])
        ->and(FeeReceipt::whereKey($old)->count())->toBe(2);

    $result = $this->import->import($sheet, true, $this->admin, replace: true);
    $calc = app(FeeCalculationService::class);
    [$first, $second] = $quarters($this->sidharth)->all();

    // The earlier import is gone outright - receipts, lines, ledger, vouchers, the discount.
    expect(collect($result['imported'])->pluck('row')->all())->toBe([2])
        ->and(FeeReceipt::whereKey($old)->count())->toBe(0)
        ->and(DB::table('fee_receipt_lines')->whereIn('fee_receipt_id', $old)->count())->toBe(0)
        ->and(Voucher::whereKey($oldVouchers)->count())->toBe(0)
        ->and(FeeLedgerEntry::where('student_id', $this->sidharth->id)->where('reason', 'like', '%(Fee payments sheet row %')->count())->toBe(0)
        // April-June: the corrected 5,000; July-Sept keeps only the counter's 500 (taken when April-June was full).
        ->and($calc->paidSoFar($first))->toBe(5000.0)
        ->and($calc->paidSoFar($second))->toBe(500.0)
        ->and($second->fresh()->balance())->toBe(4900.0)
        // The counter's receipt and Kartik's import stay.
        ->and(FeeReceipt::whereKey($counter->id)->exists())->toBeTrue()
        ->and(FeeReceipt::where('student_id', $this->kartik->id)->count())->toBe(1)
        ->and(FeeReceipt::where('student_id', $this->sidharth->id)->count())->toBe(2);
});

/*
| Fine, concession and discount on a row (owner, 2026-11-06): the fine the
| school took is charged on the fee and paid on the same receipt; what was let
| off comes off first - a concession as one typed at the counter, a discount as
| a waiver - and a row that only let fees off writes no receipt.
*/

/** The full sheet the ERP's own template has. */
function feePaymentsFullBook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'feepay').'.xlsx';

    Sheet::writeBook($path, [[
        'name' => 'Fee Payments',
        'headings' => ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Concession', 'Discount', 'Mode', 'Remarks'],
        'rows' => $rows,
    ]]);

    return $path;
}

function reliefRows(): array
{
    return [
        // 5,400 a quarter: 600 concession + 400 discount + 4,400 paid, and a 50 fine.
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 4400, 50, 600, 400, 'cash', 'Sibling'],
        // Let off only: no money, no mode.
        /* 3 */ ['889924', 'Kartik Sharma', '01/05/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', '', '', 5400, '', '', 'Staff ward'],
        /* 4 */ ['889924', 'Kartik Sharma', '10/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 4400, '', '', 1000, 'online', ''],
        // More than is left once the relief is counted.
        /* 5 */ ['889923', 'Sidharth Yadav', '16/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 5000, '', 600, '', 'cash', ''],
        /* 6 */ ['889923', 'Sidharth Yadav', '16/07/2026', '2026-27', 'Instalment Fee', '3rd Instalment (Oct-Dec)', '', '', '', '', 'cash', ''],
        /* 7 */ ['889923', 'Sidharth Yadav', '16/07/2026', '2026-27', 'Instalment Fee', '3rd Instalment (Oct-Dec)', 100, '', 'ten', '', 'cash', ''],
    ];
}

it('brings in the fine, the concession and the discount on a row, each where the counter would put it', function () {
    $this->file = feePaymentsFullBook(reliefRows());
    $result = $this->import->import($this->import->read($this->file), true, $this->admin);
    $calc = app(FeeCalculationService::class);

    expect(collect($result['imported'])->pluck('row')->all())->toBe([2, 3, 4])
        ->and(reasons($result))->toBe([
            5 => 'Paid ₹5,000 with ₹600 let off (concession ₹600, discount ₹0) but only ₹5,400 is left on Tuition Fee July-Sept.',
            6 => 'Nothing on the row: Amount Paid, Fine, Concession and Discount are all blank or 0.',
            7 => 'Concession "ten" is not an amount.',
        ]);

    $sidharth = FeeReceipt::with('lines')->where('student_id', $this->sidharth->id)->sole();
    $first = FeeDemand::where('student_id', $this->sidharth->id)->orderBy('due_date')->first();

    // One receipt of fee + fine; the line is cleared.
    expect((float) $sidharth->total_amount)->toBe(4450.0)
        ->and((float) $sidharth->fine_amount)->toBe(50.0)
        ->and($calc->counterConcession($first))->toBe(600.0)
        ->and((float) FeeLedgerEntry::where('fee_demand_id', $first->id)->where('type', FeeLedgerEntry::WAIVER)->sum('amount'))->toBe(-400.0)
        ->and(FeeLedgerEntry::where('fee_demand_id', $first->id)->where('type', FeeLedgerEntry::CONCESSION)->value('reason'))->toBe('Sibling (Fee payments sheet row 2)')
        ->and($first->fresh()->balance())->toBe(0.0);

    // The receipt is the voucher: fee and fine in, nothing for what was let off.
    $voucher = Voucher::with('lines')->where('source_key', FeePoster::receiptKey($sidharth->id))->sole();
    expect((float) $voucher->lines->sum('debit_amount'))->toBe(4450.0);

    // Kartik: April-June let off in full with no receipt; July-Sept 1,000 discount + 4,400 online.
    $kartik = FeeReceipt::where('student_id', $this->kartik->id)->get();
    $lines = FeeDemand::where('student_id', $this->kartik->id)->orderBy('due_date')->get();

    expect($kartik)->toHaveCount(1)
        ->and((float) $kartik->sole()->total_amount)->toBe(4400.0)
        ->and($calc->counterConcession($lines[0]))->toBe(5400.0)
        ->and([$lines[0]->balance(), $lines[1]->balance()])->toBe([0.0, 0.0])
        ->and(collect($result['imported'])->firstWhere('row', 3)['receipt_no'])->toBeNull();

    // The import's own fine only - no late fee worked out.
    expect((float) FeeLedgerEntry::where('type', FeeLedgerEntry::FINE)->sum('amount'))->toBe(50.0);

    // Run again: nothing twice, the let-off-only row too.
    $again = $this->import->import($this->import->read($this->file), true, $this->admin);

    expect($again['imported'])->toBe([])
        ->and(reasons($again)[2])->toStartWith('Already imported as receipt ')
        ->and(reasons($again)[3])->toStartWith('Already imported as a concession or discount on 01/05/2026')
        ->and(FeeReceipt::count())->toBe(2)
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::CONCESSION)->count())->toBe(2);
});

it('says the totals of what comes in', function () {
    $this->file = feePaymentsFullBook(reliefRows());
    $totals = FeePaymentImportService::totals($this->import->import($this->import->read($this->file), false));

    expect($totals)->toMatchArray([
        'rows_in' => 3, 'rows_out' => 3, 'receipts' => 2,
        'paid' => 8800.0, 'fine' => 50.0, 'concession' => 6000.0, 'discount' => 1400.0, 'received' => 8850.0,
    ]);
});

it('leaves out a concession or a discount whoever imports could not give at the counter', function () {
    $teacher = User::factory()->create(['role_id' => Role::where('code', 'teacher')->value('id')]);
    $this->file = feePaymentsFullBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 4800, '', 600, '', 'cash', ''],
        /* 3 */ ['889924', 'Kartik Sharma', '15/07/2026', '2026-27', 'Instalment Fee', '1st Instalment (April-June)', 4400, '', '', 1000, 'cash', ''],
        /* 4 */ ['889924', 'Kartik Sharma', '16/07/2026', '2026-27', 'Instalment Fee', '2nd Instalment (July-Sept)', 1000, '', '', '', 'cash', ''],
    ]);

    $result = $this->import->import($this->import->read($this->file), false, $teacher);

    expect(collect($result['imported'])->pluck('row')->all())->toBe([4])
        ->and(reasons($result)[2])->toStartWith('A concession is on the row, but you may not give concessions')
        ->and(reasons($result)[3])->toStartWith('A discount is on the row, but you may not waive fees');
});

it('enters previous-year dues of what was paid and what was let off, and lets the discount off', function () {
    $this->file = feePaymentsFullBook([
        /* 2 */ ['889924', 'Kartik Sharma', '02/04/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 3000, '', '', 500, 'cash', 'Old dues settled'],
        /* 3 */ ['889923', 'Sidharth Yadav', '02/04/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 1000, '', 200, '', 'cash', ''],
    ]);

    $result = $this->import->import($this->import->read($this->file), true, $this->admin, false, true);
    $due = FeePreviousYearDue::where('student_id', $this->kartik->id)->sole();

    expect((float) $due->amount)->toBe(3500.0)
        ->and((float) FeeReceipt::where('student_id', $this->kartik->id)->sole()->total_amount)->toBe(3000.0)
        ->and(FeeDemand::find($due->fee_demand_id)->balance())->toBe(0.0)
        ->and(reasons($result)[3])->toBe('A concession cannot be given on previous year fees. Put what was let off in the Discount column.');
});

it('leaves out a row whose Fee Category is a fee the ERP does not have, never putting it on another fee (owner, 2026-11-16)', function () {
    $this->file = feePaymentsBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'CBSE Registration Fee', '1st Instalment (April-June)', 350, '', 'cash'],
        /* 3 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 1000, '', 'cash'],
    ]);
    $result = $this->import->import($this->import->read($this->file), false, $this->admin);

    expect(collect($result['imported'])->pluck('row')->all())->toBe([3])
        ->and(reasons($result))->toBe([
            2 => 'The ERP has no fee head called "CBSE Registration Fee", so this row is not imported. Add the fee head on Fee setup first.',
        ]);
});

it('finds a fee head whose name only adds a note in brackets, like the session (Barrage, 2026-11-20)', function () {
    FeeHead::where('code', 'TUI')->update(['name' => 'Tuition Fee (2026-27)']);

    $this->file = feePaymentsBook([
        /* 2 */ ['889923', 'Sidharth Yadav', '15/07/2026', '2026-27', 'Tuition Fee', '1st Instalment (April-June)', 1000, '', 'cash'],
    ]);
    $result = $this->import->import($this->import->read($this->file), false, $this->admin);

    expect(collect($result['imported'])->pluck('row')->all())->toBe([2])
        ->and(reasons($result))->toBe([]);
});
