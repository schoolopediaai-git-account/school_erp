<?php

use App\Livewire\Students\StudentHistory;
use App\Models\AcademicSession;
use App\Models\CharacterCertificate;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\Family;
use App\Models\FeeDemand;
use App\Models\FeeHead;
use App\Models\FeePreviousYearDue;
use App\Models\FeeReceipt;
use App\Models\Result;
use App\Models\ResultSetup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Services\StudentHistoryService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Livewire\Livewire;

/*
| Students -> Student history (owner, 2026-12-06): one student's every year -
| class and promotion, results, fees, attendance, certificates - across
| sessions, and the same as a print view.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);

    $this->y1 = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2024-25', 'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false]);
    $this->y2 = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2025-26', 'starts_on' => '2025-04-01', 'ends_on' => '2026-03-31', 'is_current' => false]);
    $this->y3 = AcademicSession::create(['school_id' => $this->school->id, 'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();
    app(TeachingScope::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 60]);
    $this->seven = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VII', 'name' => 'Class VII', 'sequence' => 70]);
    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    $this->enrol = fn (Student $s, AcademicSession $y, SchoolClass $c, ?int $roll = null, string $status = 'ACTIVE') => Enrollment::create([
        'school_id' => $this->school->id, 'academic_session_id' => $y->id, 'student_id' => $s->id,
        'school_class_id' => $c->id, 'section_id' => $this->a->id, 'roll_no' => $roll, 'status' => $status,
    ]);

    // Riya: VI in 2024-25, VII in 2025-26, VIII now.
    $this->riya = Student::factory()->admittedOn('2024-04-05')->create(['school_id' => $this->school->id, 'first_name' => 'Riya', 'last_name' => 'Sharma', 'admission_no' => 'HIS-001']);
    ($this->enrol)($this->riya, $this->y1, $this->six, 4);
    ($this->enrol)($this->riya, $this->y2, $this->seven, 7);
    ($this->enrol)($this->riya, $this->y3, $this->eight, 9);

    // Results: one a year for the first two.
    foreach ([[$this->y1, $this->six, 410, 500, 82.00, 'A1'], [$this->y2, $this->seven, 360, 500, 72.00, 'B1']] as [$year, $class, $got, $max, $pct, $grade]) {
        $setup = ResultSetup::create(['school_id' => $this->school->id, 'academic_session_id' => $year->id, 'name' => 'Annual '.$year->name, 'generated_at' => now()]);
        Result::create([
            'school_id' => $this->school->id, 'result_setup_id' => $setup->id, 'student_id' => $this->riya->id,
            'school_class_id' => $class->id, 'section_id' => $this->a->id, 'obtained' => $got, 'max' => $max,
            'percent' => $pct, 'grade' => $grade, 'status' => Result::PASS, 'subjects' => [],
        ]);
    }

    // Attendance in 2025-26: 3 present, 1 absent, 1 half day = 3.5 of 5.
    foreach (['2025-07-01' => 'P', '2025-07-02' => 'P', '2025-07-03' => 'A', '2025-07-04' => 'H', '2025-07-05' => 'L'] as $day => $status) {
        StudentAttendance::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->y2->id, 'student_id' => $this->riya->id,
            'school_class_id' => $this->seven->id, 'section_id' => $this->a->id, 'date' => $day, 'status' => $status,
        ]);
    }

    // Fees.
    app(FeeStructureService::class)->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $tuition = FeeHead::where('code', 'TUI')->value('id');
    $ledger = app(FeeLedgerService::class);
    $demand = function (AcademicSession $year, float $gross, int $seq = 1) use ($tuition): FeeDemand {
        return FeeDemand::create([
            'school_id' => $this->school->id, 'academic_session_id' => $year->id, 'student_id' => $this->riya->id,
            'fee_head_id' => $tuition, 'instalment_seq' => $seq, 'due_date' => $year->starts_on->copy()->addDays(20)->toDateString(),
            'gross_amount' => $gross, 'status' => FeeDemand::OPEN,
        ]);
    };

    // 2024-25: 8,000 billed, all paid.
    $d1 = $demand($this->y1, 8000);
    $ledger->charge($d1, 8000, '2024-04-21');
    $ledger->payment($d1, 8000, '2024-05-01');

    // 2025-26: 10,000 billed, 1,000 concession, 200 late fee, 6,000 paid,
    // and a 500 payment made by mistake and reversed - 3,200 still due.
    $d2 = $demand($this->y2, 10000);
    $ledger->charge($d2, 10000, '2025-04-21');
    $ledger->concession($d2, 1000, '2025-04-21');
    $ledger->fine($d2, 200, '2025-06-01');
    $ledger->payment($d2, 6000, '2025-06-05');
    $ledger->reverse($ledger->payment($d2, 500, '2025-06-06'), 'Typed twice');

    // 2026-27: 12,000 billed, 2,000 paid; 1,500 brought in from an older year.
    $d3 = $demand($this->y3, 12000);
    $ledger->charge($d3, 12000, '2026-04-21');
    $ledger->payment($d3, 2000, '2026-05-01');
    $prev = $demand($this->y3, 1500, 9);
    $ledger->charge($prev, 1500, '2026-04-01');
    FeePreviousYearDue::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->y3->id, 'student_id' => $this->riya->id,
        'fee_demand_id' => $prev->id, 'for_year' => '2023-24', 'amount' => 1500,
    ]);

    $this->receipt = FeeReceipt::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->y2->id, 'student_id' => $this->riya->id,
        'receipt_no' => 'HIS/25-26/0001', 'receipt_date' => '2025-06-05',
        'mode_id' => app(LookupCatalogue::class)->find('payment_mode', 'CASH'), 'total_amount' => 6000,
    ]);

    // Character certificate in 2024-25.
    $this->cc = CharacterCertificate::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->y1->id, 'student_id' => $this->riya->id,
        'school_class_id' => $this->six->id, 'serial' => 1, 'number' => 'CC/0001', 'status' => CharacterCertificate::ISSUED,
        'issue_date' => '2025-03-20', 'data' => [],
    ]);

    // Kabir: only in 2024-25, took a TC that year.
    $this->kabir = Student::factory()->admittedOn('2024-04-05')->create(['school_id' => $this->school->id, 'first_name' => 'Kabir', 'last_name' => 'Oldfield', 'admission_no' => 'HIS-002']);
    ($this->enrol)($this->kabir, $this->y1, $this->six, 5, 'LEFT');
    $this->tc = TransferCertificate::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->y1->id, 'student_id' => $this->kabir->id,
        'school_class_id' => $this->six->id, 'format' => 'CBSE', 'serial' => 1, 'number' => 'TC/0001',
        'status' => TransferCertificate::ISSUED, 'issue_date' => '2025-02-10', 'data' => [],
    ]);
});

function historyUser(string $role): User
{
    return User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
}

it('builds a block per year, newest first, with promotion, results, attendance, fees and certificates', function () {
    $history = app(StudentHistoryService::class)->history($this->riya);

    expect(collect($history['years'])->pluck('session.name')->all())->toBe(['2026-27', '2025-26', '2024-25']);

    [$now, $last, $first] = $history['years'];

    // Promotion.
    expect($first['outcome']['label'])->toBe('Promoted to Class VII')
        ->and($first['change'])->toBeNull()
        ->and($last['outcome']['label'])->toBe('Promoted to Class VIII')
        ->and($last['change'])->toBe('VI → VII')
        ->and((string) $last['roll_no'])->toBe('7')
        ->and($now['outcome']['label'])->toBe('Studying')
        ->and($now['change'])->toBe('VII → VIII');

    // Results.
    expect($first['results'])->toHaveCount(1)
        ->and($first['results'][0]->grade)->toBe('A1')
        ->and($last['results'][0]->grade)->toBe('B1')
        ->and($now['results'])->toHaveCount(0);

    // Attendance: P, P, A, H, L = 1 + 1 + 0 + 0.5 + 1 of 5.
    expect($last['attendance'])->toMatchArray(['days' => 5, 'present' => 3.5, 'absent' => 1, 'percent' => 70.0])
        ->and($first['attendance'])->toBeNull();

    // Fees, each year on its own; the reversed payment counts nowhere.
    expect($first['fees'])->toMatchArray(['billed' => 8000.0, 'paid' => 8000.0, 'balance' => 0.0])
        ->and($last['fees'])->toMatchArray(['billed' => 10000.0, 'relief' => 1000.0, 'fine' => 200.0, 'paid' => 6000.0, 'balance' => 3200.0, 'carried_in_total' => 0.0])
        // Payable = fees + late fee - concession - waive off (FeeStandingFigures, owner 2026-12-15).
        ->and($last['fees'])->toMatchArray(['concession' => 1000.0, 'waiver' => 0.0, 'payable' => 9200.0])
        ->and($last['fees']['receipts']->pluck('receipt_no')->all())->toBe(['HIS/25-26/0001'])
        ->and($now['fees'])->toMatchArray(['billed' => 12000.0, 'paid' => 2000.0, 'carried_in_total' => 1500.0, 'balance' => 11500.0])
        ->and($now['fees']['carried_in'])->toBe([['for_year' => '2023-24', 'amount' => 1500.0]]);

    // Certificates.
    expect($first['certificates']->pluck('number')->all())->toBe(['CC/0001']);

    // Summary.
    expect($history['summary'])->toMatchArray([
        'admission_class' => 'Class VI',
        'current_class' => 'VIII / A',
        'current_session' => '2026-27',
        'years' => 3,
        'first_year' => '2024-25',
        'due' => 14700.0,
    ])->and($history['summary']['admitted_on']->toDateString())->toBe('2024-04-05');
});

it('shows a student who took a TC in an old session, found by name from the current one', function () {
    $component = Livewire::test(StudentHistory::class)
        ->set('search', 'oldf')
        ->assertSee('Kabir Oldfield')
        ->assertSee('2024-25');

    $component->call('choose', $this->kabir->id)
        ->assertSet('studentId', $this->kabir->id)
        ->assertSee('Left with TC TC/0001')
        ->assertSee(route('students.tc.print', $this->tc));
});

it('finds students by admission number and Parent ID', function () {
    expect(app(StudentHistoryService::class)->search('HIS-00', $this->admin)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->riya->id, $this->kabir->id])->sort()->values()->all());

    $family = Family::create(['school_id' => $this->school->id, 'code' => 'HIS-PAR-77']);
    $this->riya->update(['family_id' => $family->id]);

    expect(app(StudentHistoryService::class)->search('PAR-77', $this->admin)->pluck('id')->all())->toBe([$this->riya->id]);
});

it('opens a student straight from ?student= with every block and the print links', function () {
    Livewire::withQueryParams(['student' => $this->riya->id])
        ->test(StudentHistory::class)
        ->assertSee('Riya Sharma')
        ->assertSee('Promoted to Class VII')
        ->assertSee('Carried from previous year (2023-24)')
        ->assertSee(route('exams.results.card', Result::where('student_id', $this->riya->id)->first()))
        ->assertSee(route('fees.receipt', $this->receipt))
        ->assertSee(route('students.character.print', $this->cc))
        ->assertSee(route('students.history.print', $this->riya));

    $this->get(route('students.history', ['student' => $this->riya->id]))->assertOk()->assertSee('Riya Sharma');
});

it('refuses a role without students.history on the screen and the print view', function () {
    $this->actingAs(historyUser('security'));

    $this->get(route('students.history'))->assertForbidden();
    $this->get(route('students.history.print', $this->riya))->assertForbidden();
});

it('gives the page to the office and the teachers by default, not to parents', function () {
    expect(Abilities::defaults('clerk'))->toContain('students.history')
        ->and(Abilities::defaults('principal'))->toContain('students.history')
        ->and(Abilities::defaults('teacher'))->toContain('students.history')
        ->and(Abilities::defaults('class_teacher'))->toContain('students.history')
        ->and(Abilities::defaults('parent'))->not->toContain('students.history');
});

it('lets a teacher see only students once in a class they were class teacher of that year', function () {
    $teacher = historyUser('teacher');
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id, 'status' => 'ACTIVE']);

    // Class teacher of VI-A in 2024-25 only.
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->y1->id,
        'school_class_id' => $this->six->id, 'section_id' => $this->a->id, 'staff_id' => $staff->id,
    ]);

    // Meera: only in VIII-A this year - never in that teacher's class.
    $meera = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Meera', 'last_name' => 'Sen']);
    ($this->enrol)($meera, $this->y3, $this->eight);

    // VI-A in 2025-26 is somebody else's class: does not count.
    $tara = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Tara', 'last_name' => 'Sen']);
    ($this->enrol)($tara, $this->y2, $this->six);

    $this->actingAs($teacher);
    app(TeachingScope::class)->forget();

    $service = app(StudentHistoryService::class);
    expect($service->canSee($teacher, $this->riya))->toBeTrue()
        ->and($service->canSee($teacher, $this->kabir))->toBeTrue()
        ->and($service->canSee($teacher, $meera))->toBeFalse()
        ->and($service->canSee($teacher, $tara))->toBeFalse()
        ->and($service->search('Sen', $teacher))->toHaveCount(0);

    $this->get(route('students.history', ['student' => $this->riya->id]))->assertOk();
    $this->get(route('students.history', ['student' => $meera->id]))->assertForbidden();
    $this->get(route('students.history.print', $meera))->assertForbidden();

    Livewire::test(StudentHistory::class)->call('choose', $meera->id)->assertSet('studentId', null);
});

it('opens the history as a print view, and as a PDF', function () {
    $this->get(route('students.history.print', $this->riya))
        ->assertOk()
        ->assertSee('Student history')
        ->assertSee('Riya Sharma')
        ->assertSee('Promoted to Class VIII');

    $pdf = $this->get(route('students.history.print', ['student' => $this->riya->id, 'pdf' => 1]));
    $pdf->assertOk();
    expect($pdf->headers->get('Content-Type'))->toContain('application/pdf');
});

it('says so when nobody matches, and asks for two letters first', function () {
    Livewire::test(StudentHistory::class)
        ->assertSee('Type at least two letters to find a student.')
        ->set('search', 'zzqx')
        ->assertSee('Nobody matches');
});

it('lets a subject teacher see students of a class-section they taught that year', function () {
    $teacher = historyUser('teacher');
    $staff = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $teacher->id, 'status' => 'ACTIVE']);
    $maths = Subject::create(['school_id' => $this->school->id, 'code' => 'MAT', 'name' => 'Maths', 'category' => 'SCHOLASTIC']);

    // Maths in VIII-A this year (owner, 2026-12-06: subject teachers count too).
    SubjectTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->y3->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id,
        'subject_id' => $maths->id, 'staff_id' => $staff->id,
    ]);

    $meera = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Meera', 'last_name' => 'Sen']);
    ($this->enrol)($meera, $this->y3, $this->eight);
    // VIII-A last year was not this teacher's subject class.
    $tara = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Tara', 'last_name' => 'Sen']);
    ($this->enrol)($tara, $this->y2, $this->eight);

    $this->actingAs($teacher);
    app(TeachingScope::class)->forget();

    $service = app(StudentHistoryService::class);
    expect($service->canSee($teacher, $meera))->toBeTrue()
        ->and($service->canSee($teacher, $tara))->toBeFalse();
});

it('adds what an LWTC student still owes to the fees still due', function () {
    $service = app(StudentHistoryService::class);
    $before = $service->history($this->riya)['summary']['due'];

    $row = DB::table('lwtc_students')->insertGetId([
        'school_id' => $this->school->id, 'student_id' => $this->riya->id, 'marked_on' => '2026-10-01',
        'due_amount' => 5000, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('lwtc_receipts')->insert([
        'school_id' => $this->school->id, 'lwtc_student_id' => $row, 'student_id' => $this->riya->id,
        'academic_session_id' => $this->y3->id, 'receipt_no' => 'LWTC/T/0001', 'received_at' => '2026-10-02 10:00:00',
        'amount' => 1200, 'mode_code' => 'CASH', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $summary = $service->history($this->riya->fresh())['summary'];
    expect((float) $summary['lwtc_due'])->toBe(3800.0)
        ->and(round((float) $summary['due'] - (float) $before, 2))->toBe(3800.0);
});
