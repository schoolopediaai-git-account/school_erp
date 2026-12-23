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
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use App\Services\FeeCollectionReportService;
use App\Services\FeeCollectionService;
use App\Services\FeeConcessionReportService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use App\Support\Imports\Sheet;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
| The fee collection report: receipts over a range of days, by class, section
| and mode, with totals over issued receipts only, and the same rows in Excel.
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
    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->five->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->five->sections()->attach($this->b->id, ['school_id' => $this->school->id, 'is_active' => true]);
    $this->six->sections()->attach($this->a->id, ['school_id' => $this->school->id, 'is_active' => true]);

    $this->admin = User::factory()->create(['name' => 'Accounts Clerk', 'role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'JUNIOR', 'name' => 'Junior school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => $this->five->id], ['school_class_id' => $this->six->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);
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

    $collect = app(FeeCollectionService::class);

    // 20/04, cash, on time: no fine.
    $this->cash = $collect->collect($this->asha, 10000, ['mode_code' => 'CASH', 'on' => '2026-04-20']);
    // 25/04, cash, cancelled afterwards.
    $this->cancelled = $collect->collect($this->bina, 2000, ['mode_code' => 'CASH', 'on' => '2026-04-25']);
    $collect->cancel($this->cancelled, 'Wrong student');
    // 10/05, cheque, late: carries a fine.
    $this->cheque = $collect->collect($this->bina, 10000, [
        'mode_code' => 'CHEQUE', 'on' => '2026-05-10', 'instrument_no' => '004512', 'bank_code' => 'SBI',
    ]);
    // 02/06, online, more than the year owes: the rest is held as advance.
    $this->online = $collect->collect($this->chandu, 50000, ['mode_code' => 'ONLINE', 'on' => '2026-06-02']);

    $this->report = app(FeeCollectionReportService::class);
    $this->all = ['from' => '2026-04-01', 'to' => '2026-06-30'];
});

/** @return list<string> receipt numbers in the order the report lists them */
function fcrReceiptNos(array $filters): array
{
    return app(FeeCollectionReportService::class)->query($filters)->pluck('receipt_no')->all();
}

it('lists the receipts in the date range, oldest first, issued only by default', function () {
    expect(fcrReceiptNos($this->all))->toBe([$this->cash->receipt_no, $this->cheque->receipt_no, $this->online->receipt_no])
        ->and(fcrReceiptNos(['from' => '2026-04-01', 'to' => '2026-04-30']))->toBe([$this->cash->receipt_no])
        // Both ends inclusive.
        ->and(fcrReceiptNos(['from' => '2026-05-10', 'to' => '2026-06-02']))->toBe([$this->cheque->receipt_no, $this->online->receipt_no])
        ->and(fcrReceiptNos(['from' => '2026-07-01', 'to' => '2026-07-31']))->toBe([]);
});

it('defaults to the current month when no dates are given', function () {
    Carbon::setTestNow('2026-05-15');

    expect(fcrReceiptNos([]))->toBe([$this->cheque->receipt_no]);

    Carbon::setTestNow();
});

it('filters by the class and section of the enrolment in the receipt session', function () {
    expect(fcrReceiptNos($this->all + ['class_id' => $this->five->id]))->toBe([$this->cash->receipt_no, $this->cheque->receipt_no])
        ->and(fcrReceiptNos($this->all + ['class_id' => $this->six->id]))->toBe([$this->online->receipt_no])
        ->and(fcrReceiptNos($this->all + ['class_id' => $this->five->id, 'section_id' => $this->b->id]))->toBe([$this->cheque->receipt_no])
        ->and(fcrReceiptNos($this->all + ['section_id' => $this->a->id]))->toBe([$this->cash->receipt_no, $this->online->receipt_no]);
});

it('filters by payment mode code, and an unknown mode matches nothing', function () {
    expect(fcrReceiptNos($this->all + ['mode_code' => 'CHEQUE']))->toBe([$this->cheque->receipt_no])
        ->and(fcrReceiptNos($this->all + ['mode_code' => 'cash']))->toBe([$this->cash->receipt_no])
        ->and(fcrReceiptNos($this->all + ['mode_code' => 'NOPE']))->toBe([]);
});

it('shows cancelled receipts only when asked', function () {
    expect(fcrReceiptNos($this->all + ['include_cancelled' => true]))->toBe([
        $this->cash->receipt_no, $this->cancelled->receipt_no, $this->cheque->receipt_no, $this->online->receipt_no,
    ]);
});

it('totals issued receipts only, by mode and by class', function () {
    $cheque = $this->cheque->refresh();
    $online = $this->online->refresh();

    // A part payment goes to the fee, never the late fee (owner, 2026-11-17);
    // the payment that clears everything takes the fine with it.
    expect((float) $cheque->fine_amount)->toBe(0.0)
        ->and((float) $online->fine_amount)->toBeGreaterThan(0.0)
        ->and((float) $online->advance_amount)->toBeGreaterThan(0.0);

    $fine = (float) $cheque->fine_amount + (float) $online->fine_amount;
    $advance = (float) $online->advance_amount;

    foreach ([false, true] as $includeCancelled) {
        $summary = $this->report->summary($this->all + ['include_cancelled' => $includeCancelled]);

        expect($summary['receipts'])->toBe(3)
            ->and($summary['total'])->toBe(70000.0)
            ->and($summary['fine'])->toBe(round($fine, 2))
            ->and($summary['advance'])->toBe(round($advance, 2))
            ->and($summary['fees'])->toBe(round(70000 - $fine - $advance, 2))
            ->and($summary['cancelled'])->toBe(1)
            ->and(array_map(fn ($line) => Illuminate\Support\Arr::except($line, 'id'), $summary['by_mode']))->toBe([
                ['mode' => 'Online (gateway)', 'count' => 1, 'total' => 50000.0],
                ['mode' => 'Cash', 'count' => 1, 'total' => 10000.0],
                ['mode' => 'Cheque', 'count' => 1, 'total' => 10000.0],
            ])
            ->and(array_map(fn ($line) => Illuminate\Support\Arr::except($line, 'id'), $summary['by_class']))->toBe([
                ['class' => 'V', 'count' => 2, 'total' => 20000.0],
                ['class' => 'VI', 'count' => 1, 'total' => 50000.0],
            ]);
    }

    $april = $this->report->summary(['from' => '2026-04-01', 'to' => '2026-04-30', 'class_id' => $this->five->id]);
    expect($april['receipts'])->toBe(1)
        ->and($april['total'])->toBe(10000.0)
        ->and($april['cancelled'])->toBe(1);

    $empty = $this->report->summary(['from' => '2026-08-01', 'to' => '2026-08-31']);
    expect($empty)->toMatchArray(['receipts' => 0, 'total' => 0.0, 'fees' => 0.0, 'cancelled' => 0, 'by_mode' => [], 'by_class' => []]);
});

it('shapes one row for the screen and the workbook', function () {
    $receipts = $this->report->query($this->all + ['include_cancelled' => true])->get()->keyBy('receipt_no');

    $row = $this->report->row($receipts[$this->cheque->receipt_no]);
    $cheque = $this->cheque->refresh();

    expect(array_keys($row))->toBe([
        'date', 'receipt_no', 'student', 'admission_no', 'class', 'mode', 'reference',
        'fees', 'fine', 'advance', 'total', 'collected_by', 'status',
    ])
        ->and($row['date'])->toBeInstanceOf(Carbon::class)
        ->and($row['date']->toDateString())->toBe('2026-05-10')
        ->and($row['student'])->toBe('Bina Das')
        ->and($row['admission_no'])->toBe($this->bina->admission_no)
        ->and($row['class'])->toBe('V / B')
        ->and($row['mode'])->toBe('Cheque')
        ->and($row['reference'])->toBe('004512, State Bank of India')
        ->and($row['total'])->toBe(10000.0)
        ->and($row['fine'])->toBe((float) $cheque->fine_amount)
        ->and($row['fees'])->toBe(round(10000 - (float) $cheque->fine_amount, 2))
        ->and($row['collected_by'])->toBe('Accounts Clerk')
        ->and($row['status'])->toBe('ISSUED');

    expect($this->report->row($receipts[$this->cancelled->receipt_no])['status'])->toBe('CANCELLED')
        ->and($this->report->row($receipts[$this->cash->receipt_no])['reference'])->toBe('');

    // A receipt fetched elsewhere, without the report's eager loads, reads the same.
    expect($this->report->row(FeeReceipt::find($this->cheque->id))['class'])->toBe('V / B');
});

it('loads a page of rows without a query per receipt', function () {
    DB::enableQueryLog();
    DB::flushQueryLog();

    $receipts = $this->report->query($this->all + ['include_cancelled' => true])->get();
    $receipts->each(fn ($r) => $this->report->row($r));

    // receipts, students, enrolments, classes, sections, modes, banks, users.
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(8);
});

it('exports every receipt with its type, then a blank line and a total of issued receipts', function () {
    $filters = $this->all + ['include_cancelled' => true, 'show' => 'receipts'];
    $rows = iterator_to_array($this->report->rows($filters), false);

    expect($rows)->toHaveCount(6)
        ->and($rows[0][0])->toBe('20/04/2026')
        ->and($rows[0][1])->toBe('Receipt')
        ->and($rows[1][18])->toBe('Cancelled')
        ->and($rows[2][10])->toBe('004512, State Bank of India')
        ->and($rows[4])->toBe([])
        ->and($rows[5][0])->toBe('Total collected')
        // The cancelled ₹2,000 is listed but not added in.
        ->and($rows[5][14])->toBe(70000.0)
        ->and(round($rows[5][11] + $rows[5][12] + $rows[5][13], 2))->toBe(70000.0);

    $file = tempnam(sys_get_temp_dir(), 'fcr').'.xlsx';
    Sheet::write($file, 'Fee collection', $this->report->headings(), $this->report->rows($this->all));
    $read = iterator_to_array(Sheet::rows($file), false);
    @unlink($file);

    expect($read[0])->toBe([
        'Date', 'Type', 'Receipt no', 'Student', 'Adm. no', 'Board', 'Class', 'Fee head', 'Instalment', 'Mode', 'Reference',
        'Fees', 'Fine', 'Advance', 'Collected', 'Relief (not cash)', 'Reason', 'Collected / given by', 'Status',
    ])
        ->and($read[1][2])->toBe($this->cash->receipt_no);
});

// ------------------------------------------------------------------- relief

/**
 * Relief over the report's range, posted by the clerk: one of each kind, a
 * waiver that was reversed (so it no longer stands), and an RTE shortfall.
 */
function fcrGiveRelief(object $t): void
{
    $ledger = app(FeeLedgerService::class);
    $line = fn (Student $s, int $seq) => FeeDemand::where('student_id', $s->id)->where('instalment_seq', $seq)->firstOrFail();

    $ledger->concession($line($t->asha, 2), 1000, '2026-04-22', 'Sibling discount');
    $ledger->post(FeeLedgerEntry::CONCESSION, $line($t->bina, 3), 1500, '2026-05-05', 'Hardship', FeeLedgerEntry::REF_COUNTER_CONCESSION);
    // The same day as the cheque: the day's receipts come first.
    $ledger->waive($line($t->asha, 3), 2500, 'Flood in the village', '2026-05-10');
    $ledger->waive($line($t->bina, 4), 300, 'Fine waived: Parent unwell', '2026-06-01');
    $reversed = $ledger->waive($line($t->asha, 4), 700, 'Wrong student', '2026-06-02');
    $ledger->reverse($reversed, 'Posted against the wrong student');
    // The government's RTE shortfall is not relief anybody gave.
    $ledger->post(FeeLedgerEntry::CONCESSION, $line($t->asha, 4), 200, '2026-06-03', 'RTE short', FeeLedgerEntry::REF_RTE_SHORTFALL);
}

/** @return list<array<string, mixed>> the report's lines, in order */
function fcrLines(array $filters): array
{
    $report = app(FeeCollectionReportService::class);

    return $report->linesFor($report->lines($filters)->get(), $filters);
}

it('lists each kind of relief beside the receipts, by date, as its own type', function () {
    fcrGiveRelief($this);

    $lines = fcrLines($this->all);

    expect(array_column($lines, 'type'))->toBe([
        'RECEIPT', FeeConcessionReportService::LIST, FeeConcessionReportService::COUNTER,
        'RECEIPT', FeeConcessionReportService::WAIVER_FEE, FeeConcessionReportService::WAIVER_FINE, 'RECEIPT',
    ])
        ->and(array_column($lines, 'type_label'))->toBe([
            'Receipt', 'Concession', 'Concession at counter', 'Receipt', 'Waive off — fee', 'Waive off — late fee', 'Receipt',
        ]);

    $relief = collect($lines)->where('relief', true)->keyBy('type');

    expect($relief[FeeConcessionReportService::LIST]['relief_amount'])->toBe(1000.0)
        ->and($relief[FeeConcessionReportService::COUNTER]['relief_amount'])->toBe(1500.0)
        ->and($relief[FeeConcessionReportService::COUNTER]['by'])->toBe('Accounts Clerk')
        ->and($relief[FeeConcessionReportService::COUNTER]['reason'])->toBe('Hardship')
        ->and($relief[FeeConcessionReportService::WAIVER_FEE]['relief_amount'])->toBe(2500.0)
        ->and($relief[FeeConcessionReportService::WAIVER_FEE]['student'])->toBe('Asha Das')
        ->and($relief[FeeConcessionReportService::WAIVER_FEE]['class'])->toBe('V / A')
        ->and($relief[FeeConcessionReportService::WAIVER_FEE]['head'])->toBe('Tuition')
        ->and($relief[FeeConcessionReportService::WAIVER_FINE]['relief_amount'])->toBe(300.0)
        // The "Fine waived:" marker is the engine's, not the reason.
        ->and($relief[FeeConcessionReportService::WAIVER_FINE]['reason'])->toBe('Parent unwell');

    // A relief line carries no money and no mode; a receipt carries no relief.
    foreach ($relief as $line) {
        expect($line['total'])->toBeNull()
            ->and($line['fees'])->toBeNull()
            ->and($line['mode'])->toBe('—')
            ->and($line['receipt_no'])->toBe('')
            ->and($line['status'])->toBeNull();
    }

    expect(collect($lines)->where('relief', false)->pluck('relief_amount')->unique()->values()->all())->toBe([null]);
});

it('nets out a reversed relief and leaves out the RTE shortfall', function () {
    fcrGiveRelief($this);

    $amounts = collect(fcrLines($this->all + ['show' => 'relief']))->pluck('relief_amount')->all();

    expect($amounts)->toBe([1000.0, 1500.0, 2500.0, 300.0])
        ->and($this->report->reliefSummary($this->all)['total'])->toBe(5300.0);
});

it('shows receipts only, relief only, or both - both when it is told nonsense', function () {
    fcrGiveRelief($this);

    $types = fn (array $f) => array_values(array_unique(array_column(fcrLines($f), 'type')));

    expect($types($this->all + ['show' => 'receipts']))->toBe(['RECEIPT'])
        ->and(count(fcrLines($this->all + ['show' => 'receipts'])))->toBe(3)
        ->and(collect(fcrLines($this->all + ['show' => 'relief']))->pluck('relief')->unique()->values()->all())->toBe([true])
        ->and(count(fcrLines($this->all + ['show' => 'relief'])))->toBe(4)
        ->and(count(fcrLines($this->all)))->toBe(7)
        ->and(count(fcrLines($this->all + ['show' => 'everything'])))->toBe(7)
        ->and($this->report->lines($this->all + ['show' => 'relief'])->count())->toBe(4);
});

it('never adds relief into what was collected', function () {
    $before = $this->report->summary($this->all);
    fcrGiveRelief($this);
    $after = $this->report->summary($this->all);

    expect($after)->toBe($before)
        ->and($after['total'])->toBe(70000.0);

    expect($this->report->reliefSummary($this->all))->toMatchArray([
        'LIST' => 1000.0, 'COUNTER' => 1500.0, 'WAIVER_FEE' => 2500.0, 'WAIVER_FINE' => 300.0,
        'concessions' => 2500.0, 'waive_off' => 2800.0, 'total' => 5300.0, 'entries' => 4,
    ]);
});

it('narrows relief by class, section and dates, and by mode not at all', function () {
    fcrGiveRelief($this);

    $relief = fn (array $f) => collect(fcrLines($f))->where('relief', true)->pluck('type')->values()->all();

    expect($relief($this->all + ['class_id' => $this->six->id]))->toBe([])
        ->and($relief($this->all + ['class_id' => $this->five->id, 'section_id' => $this->b->id]))
        ->toBe([FeeConcessionReportService::COUNTER, FeeConcessionReportService::WAIVER_FINE])
        ->and($relief(['from' => '2026-05-01', 'to' => '2026-05-31']))
        ->toBe([FeeConcessionReportService::COUNTER, FeeConcessionReportService::WAIVER_FEE])
        // A mode narrows receipts; relief has none, so it stays.
        ->and(count($relief($this->all + ['mode_code' => 'CHEQUE'])))->toBe(4)
        ->and(collect(fcrLines($this->all + ['mode_code' => 'CHEQUE']))->where('relief', false)->pluck('receipt_no')->values()->all())
        ->toBe([$this->cheque->receipt_no]);

    expect($this->report->reliefSummary($this->all + ['class_id' => $this->five->id, 'section_id' => $this->b->id])['total'])->toBe(1800.0);
});

it('pages the combined list in the database without losing a line', function () {
    fcrGiveRelief($this);

    $page1 = $this->report->lines($this->all)->paginate(4, ['*'], 'page', 1);
    $page2 = $this->report->lines($this->all)->paginate(4, ['*'], 'page', 2);

    expect($page1->total())->toBe(7)
        ->and(count($this->report->linesFor($page1->getCollection(), $this->all)))->toBe(4)
        ->and(count($this->report->linesFor($page2->getCollection(), $this->all)))->toBe(3);
});

it('exports relief in its own column, totalled apart, with a summary sheet that keeps them apart', function () {
    fcrGiveRelief($this);

    $rows = iterator_to_array($this->report->rows($this->all), false);

    $counter = collect($rows)->first(fn ($r) => ($r[1] ?? null) === 'Concession at counter');
    expect($counter[0])->toBe('05/05/2026')
        ->and($counter[3])->toBe('Bina Das')
        ->and($counter[9])->toBe('—')
        ->and($counter[14])->toBeNull()
        ->and($counter[15])->toBe(1500.0)
        ->and($counter[16])->toBe('Hardship')
        ->and($counter[17])->toBe('Accounts Clerk');

    $foot = collect($rows)
        ->filter(fn ($r) => $r !== [] && ($r[1] ?? null) === null)
        ->keyBy(0);
    expect($foot['Total collected'][14])->toBe(70000.0)
        ->and($foot['Total collected'][15])->toBeNull()
        ->and($foot['Concession'][15])->toBe(1000.0)
        ->and($foot['Waive off — late fee'][15])->toBe(300.0)
        ->and($foot['Total relief'][15])->toBe(5300.0)
        ->and($foot['Total relief'][14])->toBeNull();

    // Relief only: no collected total at the foot; receipts only: no relief.
    $reliefOnly = iterator_to_array($this->report->rows($this->all + ['show' => 'relief']), false);
    expect(collect($reliefOnly)->pluck(0)->all())->not->toContain('Total collected')
        ->and(collect($reliefOnly)->pluck(1)->all())->not->toContain('Receipt');
    $receiptsOnly = iterator_to_array($this->report->rows($this->all + ['show' => 'receipts']), false);
    expect(collect($receiptsOnly)->pluck(0)->all())->not->toContain('Total relief')
        ->and(collect($receiptsOnly)->pluck(1)->filter()->unique()->values()->all())->toBe(['Receipt']);

    $summary = collect($this->report->summaryRows($this->all))->filter(fn ($r) => $r !== [])->keyBy(0);
    expect($summary['Total collected'][1])->toBe(70000.0)
        ->and($summary['Total relief'][1])->toBe(5300.0)
        ->and($summary['Concessions'][1])->toBe(2500.0)
        ->and($summary['Waive off'][1])->toBe(2800.0)
        ->and($summary['Fees settled (collected + relief)'][1])->toBe(75300.0)
        ->and($summary['Filters'][1])->toContain('Receipts and relief');

    // The workbook itself: the Type column and the relief lines on the first sheet.
    $file = tempnam(sys_get_temp_dir(), 'fcr').'.xlsx';
    $this->report->writeWorkbook($file, $this->all);
    $read = iterator_to_array(Sheet::rows($file), false);
    @unlink($file);

    expect($read[0][1])->toBe('Type')
        ->and($read[0][15])->toBe('Relief (not cash)')
        ->and(collect($read)->pluck(1)->all())->toContain('Waive off — fee', 'Concession at counter', 'Receipt');
});

it('keeps another school\'s relief out', function () {
    fcrGiveRelief($this);

    $other = School::create(['name' => 'Other School', 'board_code' => 'CBSE']);
    $otherSession = AcademicSession::create([
        'school_id' => $other->id, 'name' => '2026-27',
        'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    $stranger = Student::factory()->create(['school_id' => $other->id, 'first_name' => 'Zoya', 'last_name' => 'Outsider', 'category_code' => 'GEN']);
    FeeLedgerEntry::create([
        'school_id' => $other->id, 'academic_session_id' => $otherSession->id, 'student_id' => $stranger->id,
        'type' => FeeLedgerEntry::WAIVER, 'amount' => -999, 'posted_at' => now(), 'value_date' => '2026-05-01',
        'reason' => 'Other school waiver', 'created_by' => $this->admin->id,
    ]);
    app(SchoolContext::class)->forget();

    expect(collect(fcrLines($this->all))->pluck('student')->all())->not->toContain('Zoya Outsider')
        ->and($this->report->reliefSummary($this->all)['total'])->toBe(5300.0);
});

it('streams an xlsx download', function () {
    $response = $this->report->download($this->all, 'fee-collection.xlsx');

    expect($response)->toBeInstanceOf(StreamedResponse::class)
        ->and($response->headers->get('Content-Type'))->toContain('spreadsheetml')
        ->and($response->headers->get('Content-Disposition'))->toContain('fee-collection.xlsx');

    ob_start();
    $response->sendContent();
    $body = ob_get_clean();

    // An xlsx is a zip.
    expect(substr($body, 0, 2))->toBe('PK');
});
