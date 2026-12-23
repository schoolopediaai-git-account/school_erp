<?php

use App\Exceptions\DomainRefusal;
use App\Livewire\StudentList;
use App\Livewire\Students\TransferCertificates;
use App\Models\AcademicSession;
use App\Models\ActivityLog;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\ExamSubject;
use App\Models\FeePlan;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\DocumentNumberService;
use App\Services\ExamService;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\PermissionService;
use App\Services\StudentService;
use App\Services\StudentSubjectService;
use App\Services\TransferCertificateService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Fees\Money;
use App\Support\Lookups\LookupCatalogue;
use App\Support\Text\Words;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
| Transfer certificates (M14-02, M14-03, M14-07). A TC is a legal document:
| the office picks a student and everything the system knows arrives filled
| in - the subjects above all, which nobody should have to select - and once
| issued it is numbered, frozen, and prints the same bytes a year later.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-01 10:00'));
    Storage::fake('local');

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE', 'affiliation_no' => '2130456', 'code' => '04521']);
    $this->last = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31']);
    $this->session = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $structure = app(AcademicStructureService::class);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    foreach ([$this->seven, $this->eight, $this->nine] as $class) {
        $structure->assignSection($class, $this->a);
    }

    // Class VIII: three core subjects, a choice of third language, and the
    // school's own Moral Science - which stays off the TC.
    $subject = fn (array $d) => $structure->saveSubject($d + ['pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'sort_order' => 1]);
    $this->hindi = $subject(['code' => 'HIN', 'name' => 'Hindi', 'sort_order' => 2]);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Mathematics', 'sort_order' => 3]);
    $this->sanskrit = $subject(['code' => 'SANS', 'name' => 'Sanskrit', 'sort_order' => 4]);
    $this->french = $subject(['code' => 'FR', 'name' => 'French', 'sort_order' => 5]);
    $this->moral = $subject(['code' => 'MORAL', 'name' => 'Moral Science', 'source' => 'SCHOOL', 'sort_order' => 6]);

    foreach ([$this->english, $this->hindi, $this->maths, $this->sanskrit, $this->french, $this->moral] as $s) {
        $structure->assignSubject($this->eight, $s);
    }
    app(StudentSubjectService::class)->setOptional($this->eight, $this->sanskrit, true, 'Third language');
    app(StudentSubjectService::class)->setOptional($this->eight, $this->french, true, 'Third language');

    $this->riya = app(StudentService::class)->admit([
        'admission_date' => '2019-04-12', 'admission_type_code' => 'NEW',
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id,
        'first_name' => 'Riya', 'last_name' => 'Sharma', 'dob' => '2012-06-26', 'gender' => 'F',
        'category_code' => 'SC', 'nationality' => 'IN', 'pen' => '21345678901',
        'father_name' => 'Mohan Sharma', 'father_mobile' => '9804349062', 'mother_name' => 'Geeta Sharma',
        'permanent_address' => '12 Lake Road', 'permanent_city' => 'Kolkata', 'permanent_district' => 'Kolkata',
        'permanent_state_code' => 'WB', 'permanent_pin' => '700029',
        'emergency_name' => 'Mohan Sharma', 'emergency_relationship' => 'FATHER', 'emergency_mobile' => '9804349062',
        'status' => 'ACTIVE',
    ], $this->admin->id);

    // Last year in Class VII: her first enrolment.
    Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->last->id, 'student_id' => $this->riya->id,
        'school_class_id' => $this->seven->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE',
    ]);

    app(StudentSubjectService::class)->pick($this->riya, $this->french);

    $this->tcs = app(TransferCertificateService::class);
});

/** Last year's annual result, published: Class VII, passed. */
function publishLastYearResult(string $status = 'PASS'): Result
{
    $setup = ResultSetup::create([
        'school_id' => test()->school->id, 'academic_session_id' => test()->last->id,
        'name' => 'Annual', 'report_title' => 'Annual Examination', 'published_at' => '2026-03-25 10:00:00',
        'generated_at' => '2026-03-24 10:00:00',
    ]);

    return Result::create([
        'school_id' => test()->school->id, 'result_setup_id' => $setup->id, 'student_id' => test()->riya->id,
        'school_class_id' => test()->seven->id, 'section_id' => test()->a->id,
        'status' => $status, 'obtained' => 400, 'max' => 500, 'percent' => 80, 'subjects' => [],
    ]);
}

/** Class VIII's latest exam, its papers placed: Maths, English, French - Hindi not placed yet. */
function placeMarksheet(): void
{
    $exams = app(ExamService::class);
    $exam = $exams->saveExam(['name' => 'Term 1', 'kind' => 'TERM', 'starts_on' => '2026-08-10', 'ends_on' => '2026-08-20', 'classes' => [test()->eight->id]]);

    foreach ([test()->english, test()->hindi, test()->maths, test()->sanskrit, test()->french, test()->moral] as $s) {
        $exams->savePaper($exam, test()->eight, $s, []);
    }

    $place = fn ($subject, ?int $n) => ExamSubject::query()->where('exam_id', $exam->id)->where('subject_id', $subject->id)->update(['sort_order' => $n]);
    foreach ([test()->english, test()->hindi, test()->maths, test()->sanskrit, test()->french, test()->moral] as $s) {
        $place($s, null);
    }
    $place(test()->maths, 1);
    $place(test()->english, 2);
    $place(test()->french, 3);
}

/** A quarterly fee of ₹40,000 for Class VIII, billed to Riya. */
function billRiya(): void
{
    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, test()->session, '2026-04-20', graceDays: 7);
    $structure = $fees->saveStructure(['code' => 'MID', 'name' => 'Middle school', 'fee_plan_id' => $plan->id]);
    $version = $fees->draftVersion($structure, '2026-04-01');
    $fees->setLines($version, [['head_code' => 'TUI', 'amount' => 40000]]);
    $fees->setScopes($version, [['school_class_id' => test()->eight->id]]);
    $fees->publish($version);

    $ledger = app(FeeLedgerService::class);
    $ledger->raiseDemands($ledger->assignByScope(test()->riya, '2026-04-01'), '2026-04-01');
}

function payRiyasDues(): void
{
    $due = app(FeeCalculationService::class)->dueBy(test()->riya, today())['total'];
    app(FeeCollectionService::class)->collect(test()->riya, $due, ['mode_code' => 'CASH', 'on' => today()->toDateString()]);
}

// ============================================================== words

it('says numbers, ordinals, dates and classes in words, the Indian way', function () {
    expect(Words::cardinal(2012))->toBe('Two Thousand Twelve')
        ->and(Words::cardinal(125000))->toBe('One Lakh Twenty Five Thousand')
        ->and(Words::ordinal(8))->toBe('Eighth')
        ->and(Words::ordinal(21))->toBe('Twenty First')
        ->and(Words::ordinal(12))->toBe('Twelfth')
        ->and(Words::ordinal(30))->toBe('Thirtieth')
        ->and(Words::date(Carbon::parse('2012-06-26')))->toBe('Twenty Sixth June Two Thousand Twelve')
        ->and(Words::date(Carbon::parse('2009-01-01')))->toBe('First January Two Thousand Nine')
        ->and(Words::classNumber('VIII'))->toBe(8)
        ->and(Words::classNumber('8'))->toBe(8)
        ->and(Words::classNumber('XII'))->toBe(12)
        ->and(Words::classNumber('IIII'))->toBeNull()
        ->and(Words::classNumber('LKG'))->toBeNull()
        ->and(Words::roman(9))->toBe('IX');

    // The fee receipt's words come from the same helper and did not change.
    expect(Money::words(11374.5))->toBe('Rupees Eleven Thousand Three Hundred Seventy Four and Fifty Paise only');
});

// ============================================================== auto-fill

it('orders the subjects as Exam subjects does across the session, the latest exam winning', function () {
    // Term 1 places Maths 1, English 2, French 3; Hindi is left unplaced there.
    placeMarksheet();

    // A later exam places only Hindi - first. The rest keep Term 1's places.
    $exams = app(ExamService::class);
    $later = $exams->saveExam(['name' => 'Term 2', 'kind' => 'TERM', 'classes' => [$this->eight->id]]);
    $exams->includePaper($later, $this->eight, $this->hindi);
    ExamSubject::query()->where('exam_id', $later->id)->update(['sort_order' => 0]);

    $v = $this->tcs->prepare($this->riya, $this->admin)->data['values'];

    expect($v['subjects'])->toBe(['Hindi', 'Mathematics', 'English', 'French']);
});

it('fills every item it can from the record, the subjects included', function () {
    publishLastYearResult();
    placeMarksheet();

    // Attendance this session: four days marked, three present and a half day.
    foreach (['2026-07-01' => 'P', '2026-07-02' => 'P', '2026-07-03' => 'A', '2026-07-04' => 'H'] as $day => $status) {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->riya->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'date' => $day, 'status' => $status,
        ]);
    }

    $tc = $this->tcs->prepare($this->riya, $this->admin);
    $v = $tc->data['values'];

    expect($tc->status)->toBe('DRAFT')
        ->and($tc->number)->toBeNull()
        ->and($tc->format)->toBe('standard')
        ->and($tc->school_class_id)->toBe($this->eight->id)
        ->and($v['pen'])->toBe('21345678901')
        ->and($v['pupil_name'])->toBe('Riya Sharma')
        ->and($v['mother_name'])->toBe('Geeta Sharma')
        ->and($v['father_name'])->toBe('Mohan Sharma')
        ->and($v['nationality'])->toBe(app(LookupCatalogue::class)->labelFor('nationality', 'IN'))
        ->and($v['category'])->toBe(app(LookupCatalogue::class)->labelFor('category', 'SC'))
        // First admitted in Class VII, last year - her earliest enrolment.
        ->and($v['first_admission'])->toBe('12/04/2019, Class VII')
        ->and($v['dob'])->toBe('2012-06-26')
        ->and($v['last_class'])->toBe('VIII (Eighth)')
        ->and($v['last_exam'])->toBe('Annual Examination 2025-26 — Passed')
        ->and($v['failed'])->toBe('No')
        // Core + her own choice (French, not Sanskrit), Moral Science left
        // off, in the marksheet's order: placed papers first, then Hindi.
        ->and($v['subjects'])->toBe(['Mathematics', 'English', 'French', 'Hindi'])
        ->and($v['promotion'])->toBe('Yes, to VIII (Eighth)')
        ->and($v['dues_paid_upto'])->toBe('No fees charged')
        ->and($v['concession'])->toBe('No')
        ->and($v['working_days'])->toBe('4')
        ->and($v['days_present'])->toBe('2.5')
        ->and($v['ncc'])->toBe('Nil')
        ->and($v['conduct'])->toBe('Good')
        ->and($v['reason'])->toBe('Parent’s request')
        ->and($v['application_date'])->toBe('2026-09-01')
        ->and($v['issue_date'])->toBe('2026-09-01');
});

it('lists the subjects without a marksheet in the subjects list order, and a class with no choice yet as its core', function () {
    $sid = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Kabir']);
    Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $sid->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);

    $v = $this->tcs->prepare($sid, $this->admin)->data['values'];

    // No exam yet, no optional chosen: the core, by the Subjects order.
    expect($v['subjects'])->toBe(['English', 'Hindi', 'Mathematics'])
        ->and($v['last_exam'])->toBe('')
        ->and($v['promotion'])->toBe('');
});

it('counts a failed year and a repeated class, and a compartment is not a promotion', function () {
    // Failed VIII last year and is in VIII again.
    Enrollment::query()->where('student_id', $this->riya->id)->where('academic_session_id', $this->last->id)->update(['school_class_id' => $this->eight->id]);
    $result = publishLastYearResult('FAIL');
    $result->update(['school_class_id' => $this->eight->id]);

    $v = $this->tcs->prepare($this->riya, $this->admin)->data['values'];

    expect($v['failed'])->toBe('Yes, once')
        ->and($v['last_exam'])->toBe('Annual Examination 2025-26 — Failed')
        ->and($v['promotion'])->toBe('No');

    $result->update(['status' => 'COMPARTMENT']);
    $v = $this->tcs->refill(TransferCertificate::first())->data['values'];
    expect($v['promotion'])->toBe('Subject to passing the compartment examination');
});

it('reads the month the fees are paid up to, and the concession', function () {
    billRiya();

    expect($this->tcs->prepare($this->riya, $this->admin)->data['values']['dues_paid_upto'])->toBe('Nil');

    payRiyasDues();
    $tc = $this->tcs->refill(TransferCertificate::first());

    // Paid the April and July quarters: covered to the end of September.
    expect($tc->data['values']['dues_paid_upto'])->toBe('September 2026');

    $this->riya->update(['concession_type_code' => 'SIBLING']);
    expect($this->tcs->refill($tc)->data['values']['concession'])->toBe(app(LookupCatalogue::class)->labelFor('concession_type', 'SIBLING'));
});

it('keeps what the office typed when filling again from the record', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);
    $this->tcs->saveDraft($tc, ['conduct' => 'Very good', 'reason' => 'Change of residence', 'pupil_name' => 'Typed over'] + $tc->data['values']);

    $v = $this->tcs->refill($tc->fresh())->data['values'];

    expect($v['conduct'])->toBe('Very good')
        ->and($v['reason'])->toBe('Change of residence')
        ->and($v['pupil_name'])->toBe('Riya Sharma');
});

// ============================================================== issue

it('issues: numbers it, freezes it, and takes the pupil off the roll', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);
    $values = ['subjects' => ['English', 'Hindi']] + $tc->data['values'];

    $issued = $this->tcs->issue($tc, $values, $this->admin);

    expect($issued->status)->toBe('ISSUED')
        ->and($issued->number)->toBe('0001')
        ->and($issued->issued_by)->toBe($this->admin->id)
        ->and($issued->data['print']['number'])->toBe('0001')
        ->and(collect($issued->data['print']['items'])->firstWhere('no', 11)['list'])->toBe(['English', 'Hindi'])
        ->and(collect($issued->data['print']['items'])->firstWhere('no', 7)['words'])->toBe('in words: Twenty Sixth June Two Thousand Twelve')
        ->and(collect($issued->data['print']['header'])->pluck('value')->all())->toBe(['2130456', '04521', '0001', $this->riya->admission_no, '21345678901'])
        ->and($issued->pdf_sha256)->toHaveLength(64);

    expect($this->riya->fresh()->status)->toBe('TRANSFERRED')
        ->and(Enrollment::query()->where('student_id', $this->riya->id)->where('academic_session_id', $this->session->id)->value('status'))->toBe('LEFT');

    expect(ActivityLog::query()->where('action', 'tc.issued')->exists())->toBeTrue();

    // Frozen: the model refuses to change what was printed.
    expect(fn () => $issued->update(['data' => ['values' => []]]))->toThrow(LogicException::class);
    expect(fn () => $issued->delete())->toThrow(LogicException::class);
    expect(fn () => $this->tcs->saveDraft($issued, $values))->toThrow(DomainRefusal::class);
});

it('refuses an issue with a missing item or a date in the future', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);

    expect(fn () => $this->tcs->issue($tc, ['reason' => ''] + $tc->data['values'], $this->admin))
        ->toThrow(DomainRefusal::class, 'Fill in the reason for leaving before issuing.');

    expect(fn () => $this->tcs->issue($tc, ['issue_date' => '2026-12-01'] + $tc->data['values'], $this->admin))
        ->toThrow(DomainRefusal::class, 'This date cannot be in the future.');

    expect(fn () => $this->tcs->issue($tc, ['application_date' => '2026-09-01', 'issue_date' => '2026-08-01'] + $tc->data['values'], $this->admin))
        ->toThrow(DomainRefusal::class, 'The date of issue cannot be before the date of application.');

    expect($tc->fresh()->status)->toBe('DRAFT')
        ->and(DB::table('document_sequences')->value('last_value'))->toBeNull();
});

it('refuses to issue while fees are due, and says how much', function () {
    billRiya();
    $clerk = userWith(['students.tc', 'students.tc:add', 'students.tc:edit']);
    $tc = $this->tcs->prepare($this->riya, $clerk);
    $due = $this->tcs->duesFor($this->riya);

    expect($due)->toBeGreaterThan(20000.0);

    expect(fn () => $this->tcs->issue($tc, $tc->data['values'], $clerk))
        ->toThrow(DomainRefusal::class, Money::rupees($due));

    // Nothing moved: no number taken, still a draft, still on the roll.
    expect($tc->fresh()->status)->toBe('DRAFT')
        ->and($this->riya->fresh()->status)->toBe('ACTIVE')
        ->and((int) DB::table('document_sequences')->value('last_value'))->toBe(0);

    // Back-dating the certificate does not slip past a quarter due since.
    expect(fn () => $this->tcs->issue($tc, ['application_date' => '2026-04-02', 'issue_date' => '2026-04-02'] + $tc->data['values'], $clerk))
        ->toThrow(DomainRefusal::class);

    payRiyasDues();

    expect($this->tcs->issue($tc->fresh(), $tc->data['values'], $clerk)->status)->toBe('ISSUED');
});

it('lets the dues be overridden only with its own permission and a reason, and records it', function () {
    billRiya();
    $tc = $this->tcs->prepare($this->riya, $this->admin);
    $due = $this->tcs->duesFor($this->riya);

    expect(fn () => $this->tcs->issue($tc, $tc->data['values'], $this->admin, ''))
        ->toThrow(DomainRefusal::class, 'Write why you are issuing the TC anyway.');

    $issued = $this->tcs->issue($tc, $tc->data['values'], $this->admin, 'Parent transferred; board directive');

    expect($issued->status)->toBe('ISSUED')
        ->and((float) $issued->dues_at_issue)->toBe($due)
        ->and($issued->dues_override_reason)->toBe('Parent transferred; board directive')
        ->and(ActivityLog::query()->where('action', 'tc.issued')->value('summary'))->toContain('outstanding');
});

it('numbers from one register, in order, and never gives a cancelled number again', function () {
    $others = collect(['Aman', 'Bina'])->map(function (string $name) {
        $s = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name]);
        Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $s->id,
            'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);

        return $s;
    });

    $first = $this->tcs->issue($t = $this->tcs->prepare($this->riya, $this->admin), $t->data['values'], $this->admin);
    $this->tcs->cancel($first, 'Wrong date of birth printed', $this->admin);
    $second = $this->tcs->issue($t = $this->tcs->prepare($others[0], $this->admin), $t->data['values'], $this->admin);
    // Riya gets a new TC after the cancel - with a new number.
    $again = $this->tcs->issue($t = $this->tcs->prepare($this->riya->fresh(), $this->admin), $t->data['values'], $this->admin);

    expect([$first->number, $second->number, $again->number])->toBe(['0001', '0002', '0003'])
        ->and($first->fresh()->status)->toBe('CANCELLED')
        ->and($first->fresh()->number)->toBe('0001');

    expect((int) DB::table('document_sequences')->where('series', 'TC')->value('last_value'))->toBe(3)
        ->and(app(DocumentNumberService::class)->peek(DocumentNumberService::TC))->toBe(4);
});

it('cancels with a reason and puts the pupil back where they were', function () {
    $tc = $this->tcs->issue($t = $this->tcs->prepare($this->riya, $this->admin), $t->data['values'], $this->admin);

    expect(fn () => $this->tcs->cancel($tc, '', $this->admin))->toThrow(DomainRefusal::class);

    $this->tcs->cancel($tc, 'Parents changed their mind', $this->admin);

    expect($tc->fresh()->status)->toBe('CANCELLED')
        ->and($tc->fresh()->cancel_reason)->toBe('Parents changed their mind')
        ->and($this->riya->fresh()->status)->toBe('ACTIVE')
        ->and(Enrollment::query()->where('student_id', $this->riya->id)->where('academic_session_id', $this->session->id)->value('status'))->toBe('ACTIVE');

    expect(fn () => $this->tcs->printFor($tc->fresh(), $this->admin))->toThrow(DomainRefusal::class);
    expect(fn () => $this->tcs->cancel($tc->fresh(), 'Again please', $this->admin))->toThrow(DomainRefusal::class, 'already cancelled');
});

it('keeps one live TC a student', function () {
    $draft = $this->tcs->prepare($this->riya, $this->admin);

    // A second Prepare opens the same draft.
    expect($this->tcs->prepare($this->riya, $this->admin)->id)->toBe($draft->id)
        ->and(TransferCertificate::count())->toBe(1);

    // And the database itself refuses a second live row.
    expect(fn () => TransferCertificate::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->riya->id,
        'format' => 'standard', 'status' => 'DRAFT', 'data' => ['values' => []],
    ]))->toThrow(QueryException::class);

    $this->tcs->issue($draft, $draft->data['values'], $this->admin);

    expect(fn () => $this->tcs->prepare($this->riya->fresh(), $this->admin))
        ->toThrow(DomainRefusal::class, 'already has TC 0001');
});

// ============================================================== printing

it('prints the same bytes every time, whatever changes after the issue', function () {
    $tc = $this->tcs->issue($t = $this->tcs->prepare($this->riya, $this->admin), $t->data['values'], $this->admin);

    $first = $this->tcs->printFor($tc->fresh(), $this->admin);
    expect(substr($first, 0, 5))->toBe('%PDF-');

    // A year on: the pupil renamed, the school renamed, a new letterhead.
    $this->travel(400)->days();
    $this->riya->update(['first_name' => 'Renamed', 'dob' => '2011-01-01']);
    $this->school->update(['name' => 'A New Name School', 'affiliation_no' => '999']);

    $reprint = $this->tcs->printFor($tc->fresh(), $this->admin);
    expect($reprint)->toBe($first);

    // Made again from its snapshot - as if the kept file were lost - it is
    // still the same document, byte for byte (M14-07).
    expect($this->tcs->render($tc->fresh()))->toBe($first)
        ->and(hash('sha256', $first))->toBe($tc->fresh()->pdf_sha256);

    Storage::disk('local')->delete($tc->fresh()->pdf_path);
    expect($this->tcs->printFor($tc->fresh(), $this->admin))->toBe($first)
        ->and(ActivityLog::query()->where('action', 'tc.pdf_remade')->value('summary'))->toContain('identical to the original');

    $tc = $tc->fresh();
    expect($tc->reprint_count)->toBe(2)
        ->and(ActivityLog::query()->where('action', 'tc.reprinted')->count())->toBe(2)
        ->and(ActivityLog::query()->where('action', 'tc.printed')->count())->toBe(1);
});

it('previews a draft as a draft, and never counts it', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);

    $this->get(route('students.tc.print', $tc))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    expect($tc->fresh()->first_printed_at)->toBeNull();
});

// ============================================================== screens

it('opens the page with the counts, each linking to its list', function () {
    $this->tcs->prepare($this->riya, $this->admin);

    Livewire::test(TransferCertificates::class)
        ->assertOk()
        ->assertSee(route('students.tc', ['status' => 'DRAFT']), false)
        ->assertSee(route('students.tc', ['status' => 'ISSUED']), false)
        ->assertSee(route('students.tc', ['status' => 'CANCELLED']), false)
        ->assertSee('Riya Sharma');

    Livewire::test(TransferCertificates::class, ['status' => 'ISSUED'])
        ->assertDontSee('Riya Sharma');
});

it('marks an RTE student with a badge beside the name in the TC list', function () {
    $this->tcs->prepare($this->riya, $this->admin);

    $plain = Livewire::test(TransferCertificates::class)->html();
    expect($plain)->toContain('Riya Sharma')
        ->and($plain)->not->toContain('data-rte');

    $this->riya->update(['is_rte' => true]);

    expect(preg_replace('/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '', Livewire::test(TransferCertificates::class)->html()))
        ->toMatch('/Riya Sharma\s*<\/button>\s*<span data-rte/');
});

it('prepares from the student’s record and issues from the screen', function () {
    Livewire::withQueryParams(['student' => $this->riya->id])
        ->test(TransferCertificates::class)
        ->assertSet('values.pupil_name', 'Riya Sharma')
        ->assertSet('values.subjects', ['English', 'Hindi', 'Mathematics', 'French'])
        ->assertSee('Gets no. 0001 when issued')
        ->call('removeSubject', 1)
        ->set('newSubject', 'Computer Science')
        ->call('addSubject')
        ->assertSet('values.subjects', ['English', 'Mathematics', 'French', 'Computer Science'])
        ->call('save')
        ->call('confirmIssue')
        ->assertSet('confirmingIssue', true)
        ->call('issue')
        ->assertHasNoErrors()
        ->assertSee('TC no. 0001');

    $tc = TransferCertificate::sole();
    expect($tc->status)->toBe('ISSUED')
        ->and($tc->data['values']['subjects'])->toBe(['English', 'Mathematics', 'French', 'Computer Science']);
});

it('shows the dues on the screen and refuses the issue there too', function () {
    billRiya();
    $clerk = userWith(['students.tc', 'students.tc:add', 'students.tc:edit', 'fees.collect', 'students.all']);
    $this->actingAs($clerk);

    Livewire::withQueryParams(['student' => $this->riya->id])
        ->test(TransferCertificates::class)
        ->assertSee('in fees is due')
        ->assertSee(route('fees.collect', ['student' => $this->riya->id, 'view' => 'collect']))
        ->call('confirmIssue')
        ->call('issue')
        ->assertDispatched('toast');

    expect(TransferCertificate::sole()->status)->toBe('DRAFT');
});

it('cancels from the register with a reason', function () {
    $tc = $this->tcs->issue($t = $this->tcs->prepare($this->riya, $this->admin), $t->data['values'], $this->admin);

    Livewire::test(TransferCertificates::class)
        ->call('confirmCancel', $tc->id)
        ->call('cancelTc')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Issued to the wrong student')
        ->call('cancelTc')
        ->assertHasNoErrors();

    expect($tc->fresh()->status)->toBe('CANCELLED');
});

// ============================================================== permissions

/** A clerk whose role has exactly these abilities. */
function userWith(array $abilities): User
{
    $role = Role::where('code', 'clerk')->firstOrFail();
    $permissions = app(PermissionService::class);
    $permissions->setMany($role, array_values(array_diff(Abilities::all(), $abilities)), false);
    $permissions->setMany($role, $abilities, true);
    app(RoleAbilities::class)->forget();

    return User::factory()->create(['role_id' => $role->id]);
}

it('turns away anybody without the page, on the screen and the PDF', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);
    $this->actingAs(userWith(['students.view']));

    $this->get(route('students.tc'))->assertForbidden();
    $this->get(route('students.tc.print', $tc))->assertForbidden();
});

it('shows a View-only role the register and print, and no button that changes anything', function () {
    $tc = $this->tcs->issue($t = $this->tcs->prepare($this->riya, $this->admin), $t->data['values'], $this->admin);
    $viewer = userWith(['students.tc', 'students.view', 'students.all']);
    $this->actingAs($viewer);

    Livewire::test(TransferCertificates::class)
        ->assertSee('Riya Sharma')
        ->assertDontSee('Make a TC')
        ->assertDontSee('confirmCancel(', false)
        ->call('open', $tc->id)
        ->assertSee('Print')
        ->assertDontSee('Cancel TC')
        // Pressed from the browser console anyway: refused, nothing moves.
        ->call('confirmCancel', $tc->id)
        ->assertSet('cancellingId', null)
        ->call('prepare', $this->riya->id)
        ->assertDispatched('toast');

    expect($tc->fresh()->status)->toBe('ISSUED');

    $this->get(route('students.tc.print', $tc))->assertOk();
});

it('offers the TC from the student register only to those who may open it', function () {
    Livewire::test(StudentList::class)->assertSee(route('students.tc', ['student' => $this->riya->id]), false);

    $this->actingAs(userWith(['students.view', 'students.all']));
    Livewire::test(StudentList::class)->assertDontSee(route('students.tc', ['student' => $this->riya->id]), false);
});

it('gives the page and its actions to the roles that should have them', function () {
    $defaults = fn (string $code) => Abilities::defaults($code);

    expect($defaults('principal'))->toContain('students.tc', 'students.tc:add', 'students.tc:edit', 'students.tc:delete', 'students.tc.dues')
        ->and($defaults('clerk'))->toContain('students.tc')
        ->and($defaults('clerk'))->not->toContain('students.tc:edit')
        ->and($defaults('clerk'))->not->toContain('students.tc.dues')
        ->and($defaults('teacher'))->not->toContain('students.tc');
});

// ============================================================== the API

it('does the same over the API: prepare, the dues refusal, issue, the same PDF, cancel', function () {
    billRiya();
    Sanctum::actingAs($this->admin, ['students.tc', 'students.tc:add', 'students.tc:edit', 'students.tc:delete']);

    $id = $this->postJson('/api/v1/students/'.$this->riya->id.'/transfer-certificate')
        ->assertCreated()
        ->assertJsonPath('data.status', 'DRAFT')
        ->assertJsonPath('data.values.subjects', ['English', 'Hindi', 'Mathematics', 'French'])
        ->json('data.id');

    // The same draft again, not a second one.
    $this->postJson('/api/v1/students/'.$this->riya->id.'/transfer-certificate')->assertOk()->assertJsonPath('data.id', $id);

    $values = TransferCertificate::find($id)->data['values'];

    // A user without the dues action is refused with the amount - the
    // super admin here holds every action, so a clerk's token is used.
    $clerk = userWith(['students.tc', 'students.tc:edit', 'students.all']);
    Sanctum::actingAs($clerk, ['students.tc', 'students.tc:edit']);
    $this->postJson('/api/v1/transfer-certificates/'.$id.'/issue', ['values' => $values])
        ->assertStatus(422)
        ->assertJson(['code' => 'tc_dues']);

    payRiyasDues();

    $this->postJson('/api/v1/transfer-certificates/'.$id.'/issue', ['values' => $values])
        ->assertOk()
        ->assertJsonPath('data.status', 'ISSUED')
        ->assertJsonPath('data.number', '0001')
        ->assertJsonPath('data.items.10.list', ['English', 'Hindi', 'Mathematics', 'French']);

    $api = $this->get('/api/v1/transfer-certificates/'.$id.'/pdf')->assertOk()->getContent();
    $this->actingAs($this->admin);
    $web = $this->get(route('students.tc.print', $id))->assertOk()->getContent();
    expect($api)->toBe($web);

    // Cancelling is the page's Delete: the clerk's token has no such thing.
    Sanctum::actingAs($clerk, ['students.tc', 'students.tc:edit']);
    $this->postJson('/api/v1/transfer-certificates/'.$id.'/cancel', ['reason' => 'Wrong student'])->assertForbidden();

    Sanctum::actingAs($this->admin, ['students.tc', 'students.tc:delete']);
    $this->postJson('/api/v1/transfer-certificates/'.$id.'/cancel', ['reason' => 'Wrong student'])
        ->assertOk()
        ->assertJsonPath('data.status', 'CANCELLED')
        ->assertJsonPath('data.pdf_url', null);

    $this->getJson('/api/v1/transfer-certificates?status=cancelled')->assertOk()->assertJsonPath('data.0.number', '0001');
});

it('keeps the API register to the page’s holders', function () {
    Sanctum::actingAs($this->admin, ['students.view']);

    $this->getJson('/api/v1/transfer-certificates')->assertForbidden();
    $this->postJson('/api/v1/students/'.$this->riya->id.'/transfer-certificate')->assertForbidden();
});

it('ends the enrolment the pupil has when the TC is issued, even after a promotion since the draft', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);

    // Promoted into next year after the draft was made.
    $next = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2027-28', 'starts_on' => '2027-04-01', 'ends_on' => '2028-03-31']);
    $moved = Enrollment::create(['school_id' => $this->school->id, 'academic_session_id' => $next->id, 'student_id' => $this->riya->id,
        'school_class_id' => $this->nine->id, 'section_id' => $this->a->id, 'status' => 'ACTIVE']);

    $issued = $this->tcs->issue($tc, $tc->data['values'], $this->admin);

    expect($moved->fresh()->status)->toBe('LEFT')
        ->and($issued->enrollment_id)->toBe($moved->id)
        ->and($issued->school_class_id)->toBe($this->nine->id);

    $this->tcs->cancel($issued, 'Promotion came first', $this->admin);
    expect($moved->fresh()->status)->toBe('ACTIVE');
});

it('keeps the register, its counts and the API to the session picked in the top bar', function () {
    // Session rule (owner, 2026-12-06).
    $tc = $this->tcs->prepare($this->riya, $this->admin);
    expect((int) $tc->academic_session_id)->toBe($this->session->id);

    Livewire::actingAs($this->admin)->test(TransferCertificates::class)
        ->assertViewHas('register', fn ($page) => $page->total() === 1)
        ->assertViewHas('counts', fn (array $c) => $c['DRAFT'] === 1);

    // Last year picked: this year's TC is not on its register.
    $this->admin->forceFill(['academic_session_id' => $this->last->id])->save();
    app(SchoolContext::class)->forget();

    Livewire::actingAs($this->admin)->test(TransferCertificates::class)
        ->assertViewHas('register', fn ($page) => $page->total() === 0)
        ->assertViewHas('counts', fn (array $c) => array_sum($c) === 0);

    Sanctum::actingAs($this->admin, ['students.tc']);
    expect($this->getJson('/api/v1/transfer-certificates')->assertOk()->json('data'))->toBe([]);

    // Opening one is judged in the TC's own session, so a print link keeps working.
    expect($this->tcs->allows($this->admin, $tc))->toBeTrue();
});

it('shows a class teacher only the TCs of the class-sections they teach in the TC’s own session', function () {
    $tc = $this->tcs->prepare($this->riya, $this->admin);

    $role = Role::firstOrCreate(['code' => 'class_teacher'], ['name' => 'Class teacher']);
    $teacher = User::factory()->create(['role_id' => $role->id]);
    $staff = Staff::factory()->create([
        'school_id' => $this->school->id, 'status' => 'ACTIVE', 'joined_on' => '2020-06-01', 'role_id' => $role->id, 'user_id' => $teacher->id,
    ]);
    // Class teacher of VIII A last year only - Riya's class now, not then.
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->last->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    expect($this->tcs->visibleTo($teacher)->count())->toBe(0)
        ->and($this->tcs->allows($teacher, $tc))->toBeFalse();

    // Made class teacher of VIII A this year: now it is theirs.
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);
    app(TeachingScope::class)->forget();

    expect($this->tcs->visibleTo($teacher)->count())->toBe(1)
        ->and($this->tcs->allows($teacher, $tc))->toBeTrue();
});
