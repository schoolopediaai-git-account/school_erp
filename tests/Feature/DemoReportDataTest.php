<?php

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\FeeLedgerEntry;
use App\Models\FeePlan;
use App\Models\FeeReceipt;
use App\Models\Library\LibraryBook;
use App\Models\Library\LibraryIssue;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Services\AcademicStructureService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\Concerns\SetsUpAccounts;

/*
| demo:report-data on a small school: Classes V and VI (section A), 20
| students, English and Maths marked, Art graded, Tuition billed quarterly
| from 20 Apr. Today is 20 Aug 2026, so two instalments have fallen due.
*/

uses(SetsUpAccounts::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-08-20 10:00:00'));
    $this->setUpAccounts();

    $this->session = AcademicSession::query()->where('school_id', $this->school->id)->firstOrFail();
    $this->manifest = sys_get_temp_dir().DIRECTORY_SEPARATOR.'demo-report-data-test-'.uniqid().'.json';

    $structure = app(AcademicStructureService::class);
    $five = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'V', 'name' => 'Class V', 'sequence' => 50]);
    $six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $subjects = [
        $structure->saveSubject(['code' => 'ENG', 'name' => 'English', 'pass_percent' => 33]),
        $structure->saveSubject(['code' => 'MATH', 'name' => 'Maths', 'pass_percent' => 33]),
        $structure->saveSubject(['code' => 'ART', 'name' => 'Art', 'category' => 'CO_SCHOLASTIC']),
    ];

    foreach ([$five, $six] as $class) {
        foreach ($subjects as $subject) {
            $structure->assignSubject($class, $subject);
        }
    }

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);
    $version = $fees->draftVersion($fees->saveStructure(['code' => 'ALL', 'name' => 'All classes', 'fee_plan_id' => $plan->id]), '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 24000]]);
    $fees->setScopes($version, [['school_class_id' => $five->id], ['school_class_id' => $six->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);

    foreach (range(1, 20) as $i) {
        $student = Student::factory()->create([
            'school_id' => $this->school->id, 'first_name' => 'Demo'.$i, 'last_name' => 'Pupil',
            'admission_date' => '2020-04-01', 'status' => 'ACTIVE',
        ]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $i <= 10 ? $five->id : $six->id, 'section_id' => $a->id, 'roll_no' => (string) $i, 'status' => 'ACTIVE',
        ]);
        $ledger->raiseDemands($ledger->assign($student, $version), '2026-04-01');
    }

    app(SchoolContext::class)->forget();

    $this->run = fn (array $extra = []) => $this->artisan('demo:report-data', [
        '--school' => $this->school->id,
        '--user' => $this->admin->id,
        '--manifest' => $this->manifest,
    ] + $extra);
});

afterEach(function () {
    File::delete($this->manifest);
});

/** @return array<string, int> */
function demoCounts(): array
{
    return [
        'attendance' => StudentAttendance::query()->count(),
        'exams' => Exam::query()->count(),
        'marks' => ExamMark::query()->count(),
        'results' => Result::query()->count(),
        'receipts' => FeeReceipt::query()->count(),
        'ledger' => FeeLedgerEntry::query()->count(),
        'books' => LibraryBook::query()->count(),
        'issues' => LibraryIssue::query()->count(),
    ];
}

it('refuses to run outside local and testing', function () {
    $this->app['env'] = 'production';

    try {
        ($this->run)()->expectsOutputToContain('only runs where APP_ENV is local or testing')->assertFailed();
    } finally {
        $this->app['env'] = 'testing';
    }

    // Only the bill lines' own ledger entries (raised in the fixture) are there.
    expect(collect(demoCounts())->except('ledger')->all())->each->toBe(0)
        ->and(File::exists($this->manifest))->toBeFalse();
});

it('fills attendance, an exam with a published result, fee receipts and library lending', function () {
    ($this->run)()->assertSuccessful();

    // Every school day from 1 Apr to today (Sundays out), for every student.
    $days = 0;
    for ($d = Carbon::parse('2026-04-01'); $d->lte(today()); $d->addDay()) {
        $days += $d->isSunday() ? 0 : 1;
    }
    expect(StudentAttendance::query()->count())->toBe($days * 20)
        ->and(StudentAttendance::query()->whereRaw('DAYOFWEEK(`date`) = 1')->count())->toBe(0);

    $present = StudentAttendance::query()->whereIn('status', ['P', 'L'])->count() / StudentAttendance::query()->count();
    expect($present)->toBeGreaterThan(0.80)->toBeLessThan(0.99);

    // One exam, every student marked in every subject, results made and published.
    $exam = Exam::query()->sole();
    expect($exam->name)->toBe('Half Yearly 2026')
        ->and(ExamMark::query()->where('exam_id', $exam->id)->distinct()->count('student_id'))->toBe(20);

    $setup = ResultSetup::query()->sole();
    expect($setup->isPublished())->toBeTrue()
        ->and(Result::query()->where('result_setup_id', $setup->id)->count())->toBe(20)
        // Papers out of 100, so the subjects' 33 pass marks are 33%: most pass.
        ->and(Result::query()->where('status', 'PASS')->count())->toBeGreaterThan(12);

    // Receipts through the collection service: ledger payments behind each one.
    $receipts = FeeReceipt::query()->get();
    expect($receipts)->not->toBeEmpty()
        ->and($receipts->every(fn (FeeReceipt $r) => $r->status === FeeReceipt::ISSUED))->toBeTrue()
        ->and($receipts->max('receipt_date')->lte(today()))->toBeTrue()
        ->and(FeeLedgerEntry::query()->where('type', FeeLedgerEntry::PAYMENT)->count())->toBeGreaterThanOrEqual($receipts->count());

    // A library was made (there was none), with books and some lending.
    expect(LibraryBook::query()->count())->toBe(40)
        ->and(LibraryIssue::query()->count())->toBeGreaterThan(0);

    $manifest = json_decode((string) File::get($this->manifest), true);
    expect($manifest['schools'][(string) $this->school->id])->toHaveKeys(['attendance_id_ranges', 'exam_ids', 'fee_receipt_ids', 'library_issue_ids']);
});

it('adds nothing when run a second time', function () {
    ($this->run)()->assertSuccessful();
    $first = demoCounts();

    ($this->run)()->assertSuccessful();

    expect(demoCounts())->toBe($first);
});

it('takes away only what it made with --fresh, cancelling receipts rather than deleting them', function () {
    ($this->run)()->assertSuccessful();
    $receipts = FeeReceipt::query()->count();

    ($this->run)(['--fresh' => true, '--only' => ['attendance', 'exams', 'fees', 'library']])->assertSuccessful();

    // Made again after the clean-up: the same amount of everything, the old receipts cancelled.
    expect(StudentAttendance::query()->count())->toBeGreaterThan(0)
        ->and(Exam::query()->withTrashed()->count())->toBe(1)
        ->and(ResultSetup::query()->withTrashed()->count())->toBe(1)
        ->and(Result::query()->count())->toBe(20)
        ->and(FeeReceipt::query()->where('status', FeeReceipt::CANCELLED)->count())->toBe($receipts)
        ->and(FeeReceipt::query()->where('status', FeeReceipt::ISSUED)->count())->toBe($receipts);
});
