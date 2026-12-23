<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\FeeDemand;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\OldErpReceiptImportService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;

/*
| The old ERP's Fee Master Roll brought in as this session's receipts: linked
| to the student and the student's own bills by id, last year's dues left out,
| no late fee worked out for a back-dated payment.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->session = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->lkg = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'LKG', 'name' => 'LKG', 'sequence' => 20]);

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition Fee', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-10', graceDays: 10);

    $structure = $fees->saveStructure(['code' => 'LKG', 'name' => 'LKG', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 21600]]);
    $fees->setScopes($version, [['school_class_id' => $this->lkg->id]]);
    $fees->publish($version);

    $this->student = Student::factory()->create([
        'school_id' => $this->school->id, 'admission_no' => '889923',
        'first_name' => 'Sidharth', 'middle_name' => null, 'last_name' => 'Yadav',
    ]);

    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $this->student->id, 'school_class_id' => $this->lkg->id, 'status' => 'ACTIVE',
    ]);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assign($this->student, $version), '2026-04-01');

    $this->import = app(OldErpReceiptImportService::class);
});

/** One payment row as read() gives it: LKG, April to September, ₹5,400 a quarter. */
function oldErpRow(array $overrides = []): array
{
    return $overrides + [
        'sno' => 1, 'txn' => '2592', 'receipt' => '2522', 'date' => '2026-07-15',
        'admission_no' => '889923', 'name' => 'SIDHARTH   YADAV', 'class' => 'LKG A',
        'start' => '2026-04-01', 'end' => '2026-09-30', 'fine' => 0.0, 'total' => 5400.0,
        'mode' => 'cash', 'remarks' => null, 'collected_by' => null,
        'admission_fee' => 0.0, 'instalments' => 10800.0, 'dues' => 0.0, 'balance' => 5400.0,
    ];
}

it('pays the student\'s own bills, by id, oldest first and with no late fee', function () {
    $result = $this->import->import([oldErpRow(['dues' => 2000.0, 'total' => 7400.0, 'mode' => 'online'])], true);

    expect($result['rows'][0])->toMatchArray(['result' => 'Imported', 'student_id' => $this->student->id, 'last_year' => 2000.0, 'this_year' => 5400.0]);

    $receipt = FeeReceipt::with('lines')->sole();
    $first = FeeDemand::where('student_id', $this->student->id)->where('instalment_seq', 1)->sole();

    expect((float) $receipt->total_amount)->toBe(5400.0)
        ->and($receipt->receipt_date->toDateString())->toBe('2026-07-15')
        ->and($receipt->remark)->toBe('Old ERP receipt 2522 (txn 2592)')
        ->and($receipt->lines->pluck('fee_demand_id')->all())->toBe([$first->id])
        ->and(FeeLedgerEntry::where('type', FeeLedgerEntry::FINE)->count())->toBe(0);
});

it('leaves out a row whose admission number belongs to another child', function () {
    $result = $this->import->import([oldErpRow(['name' => 'Bhuvi Mangal'])], true);

    expect($result['rows'][0]['result'])->toBe('Not imported')
        ->and($result['rows'][0]['note'])->toBe('Admission number belongs to Sidharth Yadav')
        ->and(FeeReceipt::count())->toBe(0);
});

it('leaves out a payment that only cleared last year\'s dues', function () {
    $result = $this->import->import([oldErpRow(['dues' => 6000.0, 'total' => 5000.0])], true);

    expect($result['rows'][0]['result'])->toBe('Not imported')
        ->and(FeeReceipt::count())->toBe(0);
});

it('carries last year\'s months once, though the old ERP lists them on every row', function () {
    $rows = [
        // January to May: Installment IV is last year's January to March.
        oldErpRow(['sno' => 1, 'receipt' => '2601', 'date' => '2026-07-03', 'start' => '2026-01-01', 'end' => '2026-05-31', 'instalments' => 3600.0 + 5400.0, 'total' => 6000.0]),
        // January to September again: the same January to March listed a second time.
        oldErpRow(['sno' => 2, 'receipt' => '2602', 'date' => '2026-09-12', 'start' => '2026-01-01', 'end' => '2026-09-30', 'instalments' => 1800.0 + 5400.0 + 5400.0, 'total' => 5000.0]),
    ];

    $result = $this->import->import($rows, true);

    expect(array_column($result['rows'], 'last_year'))->toBe([5400.0, 0.0])
        ->and(array_column($result['rows'], 'this_year'))->toBe([600.0, 5000.0]);
});

it('charges the fine the old ERP charged, and nothing more', function () {
    $this->import->import([oldErpRow(['fine' => 200.0, 'total' => 5600.0])], true);

    expect((float) FeeLedgerEntry::where('type', FeeLedgerEntry::FINE)->sum('amount'))->toBe(200.0)
        ->and((float) FeeReceipt::sole()->fine_amount)->toBe(200.0);
});

it('writes the receipt as whoever took the money, when they are a user here', function () {
    $rahnuma = User::factory()->create(['name' => 'Rahnuma Khan']);

    $this->import->import([oldErpRow(['collected_by' => 'Rahnuma  Khan'])], true);

    expect(FeeReceipt::sole()->collected_by)->toBe($rahnuma->id)
        ->and(auth()->id())->toBe($this->admin->id);
});

it('changes nothing when run again', function () {
    $this->import->import([oldErpRow()], true);
    $again = $this->import->import([oldErpRow()], true);

    expect($again['rows'][0]['result'])->toBe('Already imported')
        ->and(FeeReceipt::count())->toBe(1);
});

it('changes nothing without commit', function () {
    $result = $this->import->import([oldErpRow()], false);

    expect($result['rows'][0]['result'])->toBe('Will import')
        ->and(FeeReceipt::count())->toBe(0);
});

it('reads the report below its title lines and stops at the total', function () {
    $file = tempnam(sys_get_temp_dir(), 'roll').'.xlsx';
    $headings = ['SNo.', 'Transaction Id', 'Receipt No.', 'Transaction Date', 'Admission No.', 'Student Name', 'Father Name', 'Class',
        'Admit Session', 'Start Date', 'End Date', 'Fine', 'Total Amount', 'Payment Mode', 'Payment Det.', 'Remarks', 'Collected By',
        'Admission Fee', 'Installment I', 'Installment II', 'Installment III', 'Installment IV', 'Discount', 'Dues Clear', 'Bal. Rem.'];

    Sheet::write($file, 'Roll', ['Fee Masterroll Report'], [
        ['FROM DATE : 01-04-2026'],
        $headings,
        [2, 2593, 2523, '09-04-2026', 889923, 'SIDHARTH YADAV', 'LOKESH YADAV', 'LKG A', '2026-27', '01-04-2026', '30-06-2026', null, 2500, 'Cash', null, null, 'Rahnuma Khan', null, 5400, null, null, null, null, -400, 2500],
        [1, 2592, 2522, '07-04-2026', 889923, 'SIDHARTH YADAV', 'LOKESH YADAV', 'LKG A', '2026-27', '01-04-2026', '30-06-2026', 0, 2500, 'Online', '(,)', null, 'Rahnuma Khan', 3000, 3600, null, null, null, null, null, 4100],
        [null, 'TOTAL', null, null, null, null, null, null, null, null, null, 0, 5000],
    ]);

    $rows = $this->import->read($file);
    @unlink($file);

    expect(array_column($rows, 'receipt'))->toBe(['2522', '2523'])
        ->and($rows[0])->toMatchArray(['date' => '2026-04-07', 'admission_no' => '889923', 'mode' => 'online', 'admission_fee' => 3000.0, 'instalments' => 3600.0])
        ->and($rows[1]['dues'])->toBe(-400.0);
});
