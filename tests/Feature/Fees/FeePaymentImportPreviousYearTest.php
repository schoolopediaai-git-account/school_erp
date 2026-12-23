<?php

use App\Listeners\Accounts\FeePoster;
use App\Models\AcademicSession;
use App\Models\Accounts\Voucher;
use App\Models\Enrollment;
use App\Models\FeeBillingRule;
use App\Models\FeeDemand;
use App\Models\FeeFineRule;
use App\Models\FeeHead;
use App\Models\FeePlan;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeCollectionSummaryService;
use App\Services\FeeLedgerService;
use App\Services\FeePaymentImportService;
use App\Services\FeeStructureService;
use App\Services\PreviousYearDuesService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;

/*
| The 2025-26 fees in the fee payments sheet (owner, 2026-11-12): every row of
| last year's session - "Previous Year Fee" or an instalment of last year's
| tuition - is, per student, one "Previous year pending fees (2025-26)" line
| paid by normal receipts. The money credits "Previous year fees" in Accounts
| and shows on Fee collection and Fee collection summary.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-12 10:00:00'));
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2025-26',
        'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false,
    ]);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->lkg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'LKG', 'name' => 'LKG', 'sequence' => 20]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    // A late fee the counter would charge: the import must not work one out.
    FeeFineRule::create(['school_id' => $this->school->id, 'mode' => 'PER_DAY', 'grace_days' => 0, 'amount' => 10, 'percent' => 0, 'cap_percent' => 100]);
    FeeBillingRule::create(['school_id' => $this->school->id, 'mid_year_from' => 'SESSION_START', 'collect_in_order' => true]);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-10', graceDays: 7, names: [1 => 'April-June', 2 => 'July-Sept', 3 => 'Oct-Dec', 4 => 'Jan-Mar']);

    $structure = $fees->saveStructure(['code' => 'LKG', 'name' => 'LKG', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 21600]]);
    $fees->setScopes($version, [['school_class_id' => $this->lkg->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);

    foreach ([['889923', 'Sidharth', 'Yadav'], ['889924', 'Kartik', 'Sharma']] as [$adm, $first, $last]) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'admission_no' => $adm,
            'first_name' => $first, 'middle_name' => null, 'last_name' => $last,
        ]);

        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
            'student_id' => $student->id, 'school_class_id' => $this->lkg->id, 'status' => 'ACTIVE',
        ]);

        $ledger->raiseDemands($ledger->assign($student, $version), '2026-04-01');
    }

    $this->sidharth = Student::where('admission_no', '889923')->sole();
    $this->kartik = Student::where('admission_no', '889924')->sole();
    $this->import = app(FeePaymentImportService::class);
    $this->dues = app(PreviousYearDuesService::class);
});

afterEach(function () {
    if (isset($this->file) && is_file($this->file)) {
        unlink($this->file);
    }
});

/** A "Fee Payments" workbook with the full set of columns; returns its path. */
function previousYearFeesBook(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'feeprev').'.xlsx';

    Sheet::writeBook($path, [[
        'name' => 'Fee Payments',
        'headings' => ['Admission No.', 'Student Name', 'Date', 'Session / Year', 'Fee Category', 'Fees Type', 'Amount Paid', 'Fine (if Any)', 'Concession', 'Discount', 'Mode', 'Remarks'],
        'rows' => $rows,
    ]]);

    return $path;
}

/** The sheet line => why it is left out. */
function previousYearReasons(array $result): array
{
    return collect($result['rejected'])->mapWithKeys(fn ($r) => [$r['row'] => $r['reason']])->all();
}

/** Run the import for real, with "Enter previous year dues" ticked (the page's default). */
function importPreviousYearBook(object $test, array $rows): array
{
    $test->file = previousYearFeesBook($rows);

    return $test->import->import($test->import->read($test->file), true, $test->admin, false, true);
}

it('makes every 2025-26 row previous year fees, one dues line per student, paid by receipts that reach accounts and the reports', function () {
    $result = importPreviousYearBook($this, [
        // (a) "Previous Year Fee" in both columns, (e) with a fine.
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 2000, 100, '', '', 'cash', ''],
        // (b) last year's tuition instalment, (c) the same student another day.
        /* 3 */ ['889924', 'Kartik Sharma', '10/06/2026', '2025-26', 'Tuition Fee', '2nd Instalment (July-Sept)', 1500, '', '', '', 'cash', ''],
        // (b) another student, last year's first instalment.
        /* 4 */ ['889923', 'Sidharth Yadav', '15/05/2026', '2025-26', 'Tuition Fee', '1st Instalment (April-June)', 3000, '', '', '', 'cash', ''],
    ]);

    expect(previousYearReasons($result))->toBe([])
        ->and(collect($result['imported'])->pluck('row')->sort()->values()->all())->toBe([2, 3, 4])
        ->and($result['previous_dues'])->toHaveCount(2);

    // One dues line per student: the total of the student's 2025-26 rows (the fine is not dues).
    $kartikDue = FeePreviousYearDue::where('student_id', $this->kartik->id)->sole();
    $sidharthDue = FeePreviousYearDue::where('student_id', $this->sidharth->id)->sole();

    expect((float) $kartikDue->amount)->toBe(3500.0)
        ->and($kartikDue->for_year)->toBe('2025-26')
        ->and((float) $sidharthDue->amount)->toBe(3000.0)
        ->and($sidharthDue->for_year)->toBe('2025-26')
        ->and(FeeDemand::find($kartikDue->fee_demand_id)->balance())->toBe(0.0)
        ->and(FeeDemand::find($sidharthDue->fee_demand_id)->balance())->toBe(0.0);

    // This year's tuition is untouched.
    $tuitionPaid = FeeDemand::where('student_id', $this->kartik->id)->where('academic_session_id', $this->session->id)
        ->whereKeyNot($kartikDue->fee_demand_id)->get()->sum(fn (FeeDemand $d) => (float) $d->gross_amount - $d->balance());
    expect($tuitionPaid)->toBe(0.0);

    // Two receipts for Kartik, one per day, every line on the previous year dues.
    $receipts = FeeReceipt::with('lines')->where('student_id', $this->kartik->id)->orderBy('receipt_date')->get();

    expect($receipts)->toHaveCount(2)
        ->and($receipts->pluck('receipt_date')->map->toDateString()->all())->toBe(['2026-05-05', '2026-06-10'])
        ->and((float) $receipts[0]->total_amount)->toBe(2100.0)
        ->and((float) $receipts[0]->fine_amount)->toBe(100.0)
        ->and((float) $receipts[1]->total_amount)->toBe(1500.0)
        ->and((float) $receipts[1]->fine_amount)->toBe(0.0)
        ->and($receipts->flatMap->lines->pluck('fee_demand_id')->unique()->values()->all())->toBe([$kartikDue->fee_demand_id])
        ->and($receipts->flatMap->lines->pluck('head_name')->unique()->values()->all())->toBe([FeePreviousYearDue::HEAD_NAME])
        ->and(FeeDemand::find($kartikDue->fee_demand_id)->head->code)->toBe(FeePreviousYearDue::HEAD_CODE);

    // Accounts: Cr Previous year fees for the fee, Cr Late fine for the fine.
    $credits = function (FeeReceipt $receipt) {
        $voucher = Voucher::with('lines.ledger')->where('source_key', FeePoster::receiptKey($receipt->id))->sole();

        return $voucher->lines->filter(fn ($l) => (float) $l->credit_amount > 0)
            ->mapWithKeys(fn ($l) => [$l->ledger->system_key => (float) $l->credit_amount])->all();
    };

    expect($credits($receipts[0]))->toBe(['previous_year_fees' => 2000.0, 'late_fine' => 100.0])
        ->and($credits($receipts[1]))->toBe(['previous_year_fees' => 1500.0]);

    // Fee collection report: both receipts, named as previous year fees.
    $report = app(FeeCollectionReportService::class);
    $filters = ['from' => '2026-04-01', 'to' => '2026-11-12', 'show' => FeeCollectionReportService::SHOW_RECEIPTS, 'search' => '889924'];
    $lines = $report->linesFor($report->lines($filters)->get(), $filters);

    expect($lines)->toHaveCount(2)
        ->and(collect($lines)->pluck('receipt_no')->all())->toBe($receipts->pluck('receipt_no')->all())
        ->and(collect($lines)->pluck('fees')->all())->toBe([2000.0, 1500.0])
        ->and(collect($lines)->pluck('fine')->all())->toBe([100.0, 0.0])
        ->and(collect($lines)->pluck('head')->unique()->all())->toBe([FeePreviousYearDue::HEAD_NAME])
        ->and($report->summary(['from' => '2026-04-01', 'to' => '2026-11-12'])['total'])->toBe(6600.0);

    // Fee collection summary: the previous year fees head has its column, paid in full.
    $summary = app(FeeCollectionSummaryService::class)->report($this->session);
    $headId = (int) FeeHead::withTrashed()->where('code', FeePreviousYearDue::HEAD_CODE)->value('id');
    $row = collect($summary['rows'])->first(fn ($r) => $r['student']->id === $this->kartik->id);

    expect(collect($summary['heads'])->pluck('id')->all())->toContain($headId)
        ->and($row['heads'][$headId]['fee'])->toBe(3500.0)
        ->and($row['heads'][$headId]['paid'])->toBe(3600.0)
        ->and($row['heads'][$headId]['fine'])->toBe(100.0)
        // Balance = fee + late fee - what came in for it (FeeStandingFigures).
        ->and($row['heads'][$headId]['balance'])->toBe(0.0);
});

it('raises dues entered on Collect fees when the sheet pays more, while nothing is paid on them', function () {
    $this->dues->add($this->kartik, ['amount' => '1000', 'for_year' => '2025-26'], $this->admin->id);

    $result = importPreviousYearBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 2000, '', '', '', 'cash', ''],
        /* 3 */ ['889924', 'Kartik Sharma', '10/06/2026', '2025-26', 'Tuition Fee', '2nd Instalment (July-Sept)', 1500, '', '', '', 'online', ''],
    ]);

    $old = FeePreviousYearDue::where('student_id', $this->kartik->id)->whereNotNull('removed_at')->sole();
    $new = FeePreviousYearDue::where('student_id', $this->kartik->id)->whereNull('removed_at')->sole();

    expect(previousYearReasons($result))->toBe([])
        ->and($old->removed_reason)->toBe('Raised from ₹1,000 to ₹3,500 to match the fee payments sheet, rows 2, 3')
        ->and(FeeDemand::find($old->fee_demand_id)->status)->toBe(FeeDemand::CANCELLED)
        ->and((float) $new->amount)->toBe(3500.0)
        ->and($new->for_year)->toBe('2025-26')
        ->and($new->note)->toBe('Entered from the fee payments sheet, rows 2, 3 (in place of the ₹1,000 entered before)')
        ->and(FeeDemand::find($new->fee_demand_id)->balance())->toBe(0.0)
        ->and(FeeReceipt::where('student_id', $this->kartik->id)->sum('total_amount'))->toEqual(3500);
});

it('only shows the raise on Check, and leaves the dues as they were', function () {
    $demandId = $this->dues->add($this->kartik, ['amount' => '1000', 'for_year' => '2025-26'], $this->admin->id);
    $this->file = previousYearFeesBook([
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 2000, '', '', '', 'cash', ''],
    ]);

    $dry = $this->import->import($this->import->read($this->file), false, null, false, true);

    expect(collect($dry['imported'])->pluck('row')->all())->toBe([2])
        ->and($dry['previous_dues'][0]['amount'])->toBe(2000.0)
        ->and(FeePreviousYearDue::where('student_id', $this->kartik->id)->sole()->removed_at)->toBeNull()
        ->and(FeeDemand::find($demandId)->status)->toBe(FeeDemand::OPEN)
        ->and(FeeReceipt::count())->toBe(0);
});

it('leaves dues alone when they already cover the sheet', function () {
    $this->dues->add($this->kartik, ['amount' => '5000', 'for_year' => '2025-26'], $this->admin->id);

    $result = importPreviousYearBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 2000, '', '', '', 'cash', ''],
    ]);

    $due = FeePreviousYearDue::where('student_id', $this->kartik->id)->sole();

    expect(previousYearReasons($result))->toBe([])
        ->and($result['previous_dues'])->toBe([])
        ->and((float) $due->amount)->toBe(5000.0)
        ->and(FeeDemand::find($due->fee_demand_id)->balance())->toBe(3000.0);
});

it('does not change dues part paid at the counter, and says why the rows that do not fit are left out', function () {
    $demandId = $this->dues->add($this->kartik, ['amount' => '1000', 'for_year' => '2025-26'], $this->admin->id);
    app(FeeCollectionService::class)->collect($this->kartik, 400, ['mode_code' => 'CASH', 'demand_ids' => [$demandId], 'on' => '2026-04-20']);

    $result = importPreviousYearBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 500, '', '', '', 'cash', ''],
        /* 3 */ ['889924', 'Kartik Sharma', '10/06/2026', '2025-26', 'Tuition Fee', '2nd Instalment (July-Sept)', 1500, '', '', '', 'cash', ''],
    ]);

    $reason = 'Previous year fee: only ₹600 is still owed on the previous year dues entered for this student, but the sheet pays ₹2,000. Part of those dues is already paid or was brought forward, so the import does not change them. Change them on Collect fees -> Previous year dues, then import again.';

    // Row 2 still fits in what is owed; row 3 does not.
    expect(collect($result['imported'])->pluck('row')->all())->toBe([2])
        ->and(previousYearReasons($result))->toBe([3 => $reason])
        ->and(FeePreviousYearDue::where('student_id', $this->kartik->id)->count())->toBe(1)
        ->and(FeeDemand::find($demandId)->balance())->toBe(100.0);
});

it('enters the dues of a row fixed and imported again, when the first run paid the first dues', function () {
    importPreviousYearBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 2000, '', '', '', 'cash', ''],
        /* 3 */ ['889924', 'Kartik Sharma', '10/06/2026', '2025-26', 'Tuition Fee', '2nd Instalment (July-Sept)', 1500, '', '', '', 'cheque book', ''],
    ]);

    expect((float) FeePreviousYearDue::where('student_id', $this->kartik->id)->sole()->amount)->toBe(2000.0);

    // The mode is fixed and the sheet run again: row 2 is already in, row 3 comes in.
    unlink($this->file);
    $again = importPreviousYearBook($this, [
        /* 2 */ ['889924', 'Kartik Sharma', '05/05/2026', '2025-26', 'Previous Year Fee', 'Previous Year Fee', 2000, '', '', '', 'cash', ''],
        /* 3 */ ['889924', 'Kartik Sharma', '10/06/2026', '2025-26', 'Tuition Fee', '2nd Instalment (July-Sept)', 1500, '', '', '', 'cash', ''],
    ]);

    expect(collect($again['imported'])->pluck('row')->all())->toBe([3])
        ->and(previousYearReasons($again)[2])->toStartWith('Already imported as receipt')
        ->and(FeePreviousYearDue::where('student_id', $this->kartik->id)->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all())->toBe([1500.0, 2000.0])
        ->and(FeeReceipt::where('student_id', $this->kartik->id)->sum('total_amount'))->toEqual(3500);
});

it('does not enter dues for a previous-year row it leaves out for a concession', function () {
    $result = importPreviousYearBook($this, [
        /* 2 */ ['889923', 'Sidharth Yadav', '02/05/2026', '2025-26', 'Tuition Fee', '1st Instalment (April-June)', 1000, '', 200, '', 'cash', ''],
    ]);

    expect(previousYearReasons($result)[2])->toBe('A concession cannot be given on previous year fees. Put what was let off in the Discount column.')
        ->and(FeePreviousYearDue::count())->toBe(0);
});
