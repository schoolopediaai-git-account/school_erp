<?php

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\ClassTeacher;
use App\Models\Enrollment;
use App\Models\ExamPaperRoom;
use App\Models\ExamSubject;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\AdmitCardService;
use App\Services\ExamService;
use App\Services\MarkDistributionService;
use App\Services\StudentService;
use App\Services\StudentSubjectService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
| Admit cards: a card a student for an exam, with the class's papers - each
| with this section's own day, times and room (exam_paper_rooms, saved class
| and section wise since 2026-12-21); a section not saved yet has the class's
| date (exam_subjects).
|
| Wednesday 9 September 2026. Class VIII, sections A (Aarav roll 2, Bela
| roll 1, Dev no roll) and B (Chirag). Half Yearly has English, Science and
| Mathematics for VIII, in that marksheet order. Asha is VIII A's class
| teacher and nothing else. Only Aarav has a photograph.
*/

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(TeachingScope::class)->forget();

    $structure = app(AcademicStructureService::class);
    $this->exams = app(ExamService::class);
    $this->admit = app(AdmitCardService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    $this->c = Section::create(['school_id' => $this->school->id, 'name' => 'C']);
    $structure->assignSection($this->eight, $this->a);
    $structure->assignSection($this->eight, $this->b);

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33, 'type' => 'THEORY']);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English']);
    $this->science = $subject(['code' => 'SCI', 'name' => 'Science']);
    $this->maths = $subject(['code' => 'MATH', 'name' => 'Mathematics']);
    $this->hindi = $subject(['code' => 'HIN', 'name' => 'Hindi']);

    foreach ([$this->english, $this->science, $this->maths, $this->hindi] as $s) {
        $structure->assignSubject($this->eight, $s);
    }

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'super_admin')->value('id')]);

    $this->exam = $this->exams->saveExam([
        'name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1,
        'classes' => [$this->eight->id],
    ], null, $this->admin->id);

    app(MarkDistributionService::class)->save($this->exam, [$this->eight->id], [
        ['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '100'],
    ]);

    // Hindi is run by the class but not in this exam.
    $this->paperEnglish = $this->exams->includePaper($this->exam, $this->eight, $this->english);
    $this->paperScience = $this->exams->includePaper($this->exam, $this->eight, $this->science);
    $this->paperMaths = $this->exams->includePaper($this->exam, $this->eight, $this->maths);

    $photo = app(LookupCatalogue::class)->firstMappedTo('student_document_type', 'PHOTO');

    $enrol = function (string $name, Section $section, ?int $roll, bool $withPhoto = false) use ($photo) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'middle_name' => null, 'last_name' => 'Rao', 'dob' => '2013-05-04']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $this->eight->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE',
        ]);

        if ($withPhoto) {
            app(StudentService::class)->attachDocument($student, $photo, UploadedFile::fake()->image('photo.jpg', 300, 375));
        }

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->a, 2, true);
    $this->bela = $enrol('Bela', $this->a, 1);
    $this->dev = $enrol('Dev', $this->a, null);
    $this->chirag = $enrol('Chirag', $this->b, 1);

    $family = app(StudentService::class)->newFamily($this->school->id);
    $this->aarav->update(['family_id' => $family->id]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $family->id, 'relationship' => 'FATHER', 'name' => 'Mohan Rao', 'mobile' => '9830000001']);

    $teacherRole = Role::where('code', 'teacher')->value('id');
    $this->teacher = User::factory()->create(['role_id' => $teacherRole]);
    $asha = Staff::factory()->create(['school_id' => $this->school->id, 'user_id' => $this->teacher->id, 'status' => 'ACTIVE']);
    ClassTeacher::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'school_class_id' => $this->eight->id, 'section_id' => $this->a->id, 'staff_id' => $asha->id,
    ]);
});

/** A row as the screen sends it. */
function admitRow(?string $on = null, ?string $from = null, ?string $to = null, ?string $room = null): array
{
    return ['exam_on' => $on, 'starts_at' => $from, 'ends_at' => $to, 'room' => $room];
}

/** The field a refusal names. */
function admitRefusal(callable $fn): ?string
{
    try {
        $fn();
    } catch (DomainRefusal $e) {
        return $e->field;
    }

    return null;
}

// -------------------------------------------------------------- schedule

it('offers only the exams the class has papers in', function () {
    $empty = $this->exams->saveExam(['name' => 'Unit Test', 'kind' => 'TERM', 'term' => 1, 'classes' => [$this->eight->id]], null, $this->admin->id);

    expect($this->admit->exams($this->eight)->pluck('id')->all())->toBe([$this->exam->id])
        ->and($this->admit->exams($this->eight)->pluck('id'))->not->toContain($empty->id);
});

it('lists the class’s papers in marksheet order, each with its section’s room', function () {
    $this->exams->orderPaper($this->exam, $this->eight, $this->maths, 1);
    $this->exams->orderPaper($this->exam, $this->eight, $this->english, 2);
    $this->exams->orderPaper($this->exam, $this->eight, $this->science, 3);

    ExamPaperRoom::create(['exam_subject_id' => $this->paperMaths->id, 'section_id' => $this->a->id, 'room' => 'Room 12']);
    ExamPaperRoom::create(['exam_subject_id' => $this->paperMaths->id, 'section_id' => $this->b->id, 'room' => 'Hall']);

    $a = $this->admit->schedule($this->exam, $this->eight, $this->a->id);

    expect($a->pluck('subject')->all())->toBe(['Mathematics', 'English', 'Science'])
        ->and($a->pluck('code')->all())->toBe(['MATH', 'ENG', 'SCI'])
        ->and($a[0])->toMatchArray(['paper_id' => $this->paperMaths->id, 'room' => 'Room 12', 'exam_on' => null, 'starts_at' => null])
        ->and($a[1]['room'])->toBeNull()
        ->and($this->admit->schedule($this->exam, $this->eight, $this->b->id)[0]['room'])->toBe('Hall')
        // No section: only a room saved without one.
        ->and($this->admit->schedule($this->exam, $this->eight, null)[0]['room'])->toBeNull();
});

it('saves the day, times and room per section, never moving another section (owner, 2026-12-21)', function () {
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow('2026-09-14', '10:00', '13:00', ' Room 12 '),
        $this->paperScience->id => admitRow('2026-09-15', '10:00', '13:00', ''),
    ], $this->admin);

    // Section B sits English on another day, in the hall.
    $this->admit->saveSchedule($this->exam, $this->eight, $this->b->id, [
        (string) $this->paperEnglish->id => admitRow('2026-09-16', '09:00', '12:00', 'Hall'),
    ], $this->admin);

    $a = $this->admit->schedule($this->exam, $this->eight, $this->a->id)->keyBy('paper_id');
    $b = $this->admit->schedule($this->exam, $this->eight, $this->b->id)->keyBy('paper_id');

    expect($a[$this->paperEnglish->id])->toMatchArray(['exam_on' => '2026-09-14', 'starts_at' => '10:00', 'ends_at' => '13:00', 'room' => 'Room 12'])
        ->and($b[$this->paperEnglish->id])->toMatchArray(['exam_on' => '2026-09-16', 'starts_at' => '09:00', 'ends_at' => '12:00', 'room' => 'Hall'])
        // B never saved Science: A's date is A's alone.
        ->and($b[$this->paperScience->id])->toMatchArray(['exam_on' => null, 'room' => null])
        // The class's paper is left as it was.
        ->and($this->paperEnglish->fresh()->exam_on)->toBeNull()
        ->and(ExamPaperRoom::query()->where('exam_subject_id', $this->paperEnglish->id)->pluck('updated_by')->unique()->all())->toBe([$this->admin->id])
        // The exam's days follow every section's dates.
        ->and($this->exam->fresh()->starts_on->toDateString())->toBe('2026-09-14')
        ->and($this->exam->fresh()->ends_on->toDateString())->toBe('2026-09-16');

    // A date and room cleared in A are gone from A only.
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow(),
    ], $this->admin);

    expect($this->admit->schedule($this->exam, $this->eight, $this->a->id)->keyBy('paper_id')[$this->paperEnglish->id])
        ->toMatchArray(['exam_on' => null, 'starts_at' => null, 'room' => null])
        ->and($this->admit->schedule($this->exam, $this->eight, $this->b->id)->keyBy('paper_id')[$this->paperEnglish->id])
        ->toMatchArray(['exam_on' => '2026-09-16', 'room' => 'Hall']);
});

it('prints the class’s date for a section not saved yet', function () {
    $this->exams->schedulePaper($this->exam, $this->eight, $this->english, '2026-09-14', '10:00', '13:00');
    ExamPaperRoom::create(['exam_subject_id' => $this->paperEnglish->id, 'section_id' => $this->b->id, 'room' => 'Hall']);

    // B's old row has only a room: the date is still the class's.
    expect($this->admit->schedule($this->exam, $this->eight, $this->b->id)->keyBy('paper_id')[$this->paperEnglish->id])
        ->toMatchArray(['exam_on' => '2026-09-14', 'starts_at' => '10:00', 'room' => 'Hall']);
});

it('refuses only the same class, section and subject twice at one time (owner, 2026-12-21)', function () {
    // Two different subjects at once in one section: saved.
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow('2026-09-14', '10:00', '13:00'),
        $this->paperScience->id => admitRow('2026-09-14', '10:00', '13:00'),
    ], $this->admin);

    $a = $this->admit->schedule($this->exam, $this->eight, $this->a->id)->keyBy('paper_id');
    expect($a[$this->paperScience->id]['exam_on'])->toBe('2026-09-14');

    // A Unit Test with English too.
    $unit = $this->exams->saveExam(['name' => 'Unit Test', 'kind' => 'TERM', 'term' => 1, 'classes' => [$this->eight->id]], null, $this->admin->id);
    app(MarkDistributionService::class)->save($unit, [$this->eight->id], [['title' => 'Theory', 'source' => 'WRITTEN', 'marks' => '20']]);
    $unitEnglish = $this->exams->includePaper($unit, $this->eight, $this->english);

    // Section B: English at the same time is another section - saved.
    $this->admit->saveSchedule($unit, $this->eight, $this->b->id, [
        $unitEnglish->id => admitRow('2026-09-14', '10:00', '11:00'),
    ], $this->admin);

    // Section A already sits English then: refused.
    expect(fn () => $this->admit->saveSchedule($unit, $this->eight, $this->a->id, [
        $unitEnglish->id => admitRow('2026-09-14', '11:00', '12:00'),
    ], $this->admin))->toThrow(DomainRefusal::class, 'Class VIII A already has English');

    // Another time is fine.
    $this->admit->saveSchedule($unit, $this->eight, $this->a->id, [
        $unitEnglish->id => admitRow('2026-09-15', '10:00', '11:00'),
    ], $this->admin);

    expect($this->admit->schedule($unit, $this->eight, $this->a->id)->keyBy('paper_id')[$unitEnglish->id]['exam_on'])->toBe('2026-09-15');
});

it('lets two papers swap their slots in one save', function () {
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow('2026-09-14', '10:00', '13:00'),
        $this->paperScience->id => admitRow('2026-09-15', '10:00', '13:00'),
    ], $this->admin);

    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow('2026-09-15', '10:00', '13:00'),
        $this->paperScience->id => admitRow('2026-09-14', '10:00', '13:00'),
    ], $this->admin);

    $a = $this->admit->schedule($this->exam, $this->eight, $this->a->id)->keyBy('paper_id');

    expect($a[$this->paperEnglish->id]['exam_on'])->toBe('2026-09-15')
        ->and($a[$this->paperScience->id]['exam_on'])->toBe('2026-09-14');
});

it('names the row and the box of every refusal, and saves nothing', function () {
    $id = $this->paperEnglish->id;
    $save = fn (array $rows) => fn () => $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, $rows, $this->admin);

    expect(admitRefusal($save([$id => admitRow('2026-09-14', '13:00', '10:00')])))->toBe("rows.{$id}.ends_at")
        // Sunday.
        ->and(admitRefusal($save([$id => admitRow('2026-09-13')])))->toBe("rows.{$id}.exam_on")
        ->and(admitRefusal($save([$id => admitRow(null, '10:00', '13:00')])))->toBe("rows.{$id}.exam_on")
        ->and(admitRefusal($save([$id => admitRow('2026-09-14', '10:00')])))->toBe("rows.{$id}.ends_at")
        ->and(admitRefusal($save([$id => admitRow('2026-09-14', null, null, str_repeat('R', 61))])))->toBe("rows.{$id}.room")
        // Hindi is not in the exam: not a paper of this class.
        ->and(admitRefusal($save([999999 => admitRow('2026-09-14')])))->toBe('rows.999999');

    // A refusal on one row saves none of them.
    expect(admitRefusal($save([
        $id => admitRow('2026-09-14', '10:00', '13:00', 'Room 12'),
        $this->paperScience->id => admitRow('2026-09-14', '13:00', '11:00'),
    ])))->toBe("rows.{$this->paperScience->id}.ends_at")
        ->and(ExamPaperRoom::query()->count())->toBe(0);

    // A room of 60 is fine.
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [$id => admitRow(null, null, null, str_repeat('R', 60))], $this->admin);
    expect(ExamPaperRoom::query()->value('room'))->toHaveLength(60);
});

it('dates only a paper the class has, with savePaper’s rules', function () {
    expect(fn () => $this->exams->schedulePaper($this->exam, $this->eight, $this->hindi, '2026-09-14', null, null))
        ->toThrow(DomainRefusal::class, 'add it on Exam subjects first');

    // Nothing was put into the exam.
    expect(ExamSubject::query()->where('subject_id', $this->hindi->id)->exists())->toBeFalse();

    $paper = $this->exams->schedulePaper($this->exam, $this->eight, $this->english, '2026-09-14', '09:30', '12:30');
    expect($paper->fresh()->whenLabel())->toContain('09:30–12:30');
});

it('refuses a section the class does not run, and one a teacher does not teach', function () {
    $rows = [$this->paperEnglish->id => admitRow('2026-09-14')];

    expect(admitRefusal(fn () => $this->admit->saveSchedule($this->exam, $this->eight, $this->c->id, $rows, $this->admin)))->toBe('section');

    // Asha teaches A, not B.
    expect(fn () => $this->admit->saveSchedule($this->exam, $this->eight, $this->b->id, $rows, $this->teacher))
        ->toThrow(DomainRefusal::class, 'section you teach');
    expect(ExamPaperRoom::query()->count())->toBe(0);

    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, $rows, $this->teacher);
    expect($this->admit->schedule($this->exam, $this->eight, $this->a->id)->keyBy('paper_id')[$this->paperEnglish->id]['exam_on'])->toBe('2026-09-14');
});

// ----------------------------------------------------------------- cards

it('prints the papers in date order, then by time, undated last (owner, 2026-12-07)', function () {
    // Marksheet order is English, Science, Mathematics; the dates run the other way.
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperMaths->id => admitRow('2026-09-14', '10:00', '13:00'),
        $this->paperScience->id => admitRow('2026-09-15', '11:00', '13:00'),
        $this->paperEnglish->id => admitRow('2026-09-15', '08:00', '10:00'),
    ], $this->admin);

    $card = $this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin, $this->aarav->id)[0];

    expect(collect($card['papers'])->pluck('subject')->all())->toBe(['Mathematics', 'English', 'Science'])
        ->and(collect($card['papers'])->pluck('date')->all())->toBe(['14/09/2026', '15/09/2026', '15/09/2026']);

    // The entry table keeps the marksheet order.
    expect($this->admit->schedule($this->exam, $this->eight, $this->a->id)->pluck('subject')->all())
        ->toBe(['English', 'Science', 'Mathematics']);

    // A paper with no date yet goes last.
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [$this->paperMaths->id => admitRow()], $this->admin);
    $card = $this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin, $this->aarav->id)[0];
    expect(collect($card['papers'])->pluck('subject')->all())->toBe(['English', 'Science', 'Mathematics']);
});

it('puts a section’s students on cards in roll order, each with the papers', function () {
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow('2026-09-14', '10:00', '13:00', 'Room 12'),
    ], $this->admin);

    $cards = $this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin);

    // Roll 1, roll 2, then no roll number.
    expect(collect($cards)->pluck('name')->all())->toBe(['Bela Rao', 'Aarav Rao', 'Dev Rao']);

    $aarav = $cards[1];
    expect($aarav)->toMatchArray([
        'exam' => 'Half Yearly', 'session' => '2026-27', 'class' => 'Class VIII', 'section' => 'A',
        'roll_no' => 2, 'father' => 'Mohan Rao', 'dob' => '04/05/2013', 'admission_no' => $this->aarav->admission_no,
    ])
        ->and($aarav['photo'])->toStartWith('data:image/png;base64,')
        ->and(collect($aarav['papers'])->pluck('subject')->all())->toBe(['English', 'Science', 'Mathematics'])
        ->and($aarav['papers'][0])->toBe(['subject' => 'English', 'date' => '14/09/2026', 'day' => 'Mon', 'time' => '10:00 AM – 01:00 PM', 'room' => 'Room 12'])
        ->and($aarav['papers'][1])->toMatchArray(['date' => '', 'day' => '', 'time' => '', 'room' => '']);

    // No photograph: still a card, with no picture.
    expect($cards[0]['photo'])->toBeNull();

    // The whole class: each student with their own section's room.
    $all = collect($this->admit->cards($this->exam, $this->eight, null, $this->admin))->keyBy('name');
    expect($all)->toHaveCount(4)
        ->and($all['Chirag Rao']['papers'][0]['room'])->toBe('')
        ->and($all['Aarav Rao']['papers'][0]['room'])->toBe('Room 12');

    // One student; one not on this list.
    expect($this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin, $this->dev->id))->toHaveCount(1)
        ->and(fn () => $this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin, $this->chirag->id))->toThrow(DomainRefusal::class);
});

it('gives a teacher cards only for the sections they teach', function () {
    expect(collect($this->admit->cards($this->exam, $this->eight, null, $this->teacher))->pluck('section')->unique()->all())->toBe(['A'])
        ->and($this->admit->cards($this->exam, $this->eight, $this->b->id, $this->teacher))->toBe([]);
});

it('prints two cards a page as a PDF', function () {
    $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [
        $this->paperEnglish->id => admitRow('2026-09-14', '10:00', '13:00', 'Room 12'),
    ], $this->admin);

    $cards = $this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin);
    $pdf = $this->admit->pdf($this->exam, $cards)->output();

    expect($pdf)->toStartWith('%PDF')
        // Three cards: two pages.
        ->and(preg_match_all('/\/Type\s*\/Page[^s]/', $pdf))->toBe(2);

    // Each card made as tall as half the A4 sheet (owner, 2026-12-06): its rows take the
    // space left over, and the cards still fit two a page.
    $filled = $this->admit->pdf($this->exam, $cards)->finish();
    $html = $this->admit->fill($filled->html(), 595.28, 841.89, null);
    expect($html)->toContain('<style id="ac-fill">.card-1 .papers tbody td { padding-top: ')
        ->and(substr_count($html, 'id="ac-fill"'))->toBe(1)
        ->and(preg_match_all('/\/Type\s*\/Page[^s]/', $filled->output()))->toBe(2);
});

it('opens the print view, streams the PDF from it, and 404s what is not there', function () {
    $this->actingAs($this->admin);

    // First the printable view every report uses (paper, Print, Download PDF).
    $this->get(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id]))
        ->assertOk()->assertHeader('content-type', 'text/html; charset=UTF-8')
        ->assertSee('Download PDF');

    $response = $this->get(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'pdf' => 1]));
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain('admit-cards-half-yearly-class-viii-a.pdf');

    // A section the class does not run; a student not on the list; no such exam.
    $this->get(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->c->id]))->assertNotFound();
    $this->get(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->a->id, 'student' => $this->chirag->id]))->assertNotFound();
    $this->get(route('exams.admit-cards.print', ['exam' => 999999, 'class' => $this->eight->id]))->assertNotFound();

    // A teacher asking for a section they do not teach gets no cards - or,
    // without the ability, not the page at all.
    $this->actingAs($this->teacher);
    $status = $this->get(route('exams.admit-cards.print', ['exam' => $this->exam->id, 'class' => $this->eight->id, 'section' => $this->b->id]))->status();
    expect($status)->toBeIn([403, 404]);
})->skip(fn () => ! Route::has('exams.admit-cards.print'), 'The print route is registered by the screen work.');

it('leaves a normal subject a student does not take off their card', function () {
    app(StudentSubjectService::class)->setNormal($this->aarav, $this->maths, false);

    $printed = collect($this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin))
        ->mapWithKeys(fn (array $card) => [explode(' ', $card['name'])[0] => collect($card['papers'])->pluck('subject')->all()]);

    expect($printed['Aarav'])->not->toContain('Mathematics')
        ->and($printed['Bela'])->toContain('Mathematics');
});

it('prints only the ticked subjects, and an optional one only for the students who take it', function () {
    $this->maths->update(['type' => 'BOTH']);
    $options = app(StudentSubjectService::class);
    $options->setOptional($this->eight, $this->science, true);
    $options->pick($this->aarav, $this->science);

    $printed = fn (string $type = 'all', ?int $optional = null) => collect($this->admit->cards($this->exam, $this->eight, $this->a->id, $this->admin, null, $type, $optional))
        ->mapWithKeys(fn (array $card) => [explode(' ', $card['name'])[0] => collect($card['papers'])->pluck('subject')->all()])->all();
    $save = fn (array $subjects, string $type = 'all', ?int $optional = null) => $this->admit->saveSchedule($this->exam, $this->eight, $this->a->id, [], $this->admin, ['type' => $type, 'optional' => $optional, 'subjects' => $subjects]);

    // Nothing saved: everything, but Science only for Aarav.
    expect($printed())->toBe(['Bela' => ['English', 'Mathematics'], 'Aarav' => ['English', 'Science', 'Mathematics'], 'Dev' => ['English', 'Mathematics']])
        ->and($printed('theory'))->toBe($printed())
        ->and($printed('practical'))->each->toBe(['Mathematics'])
        ->and($printed('all', $this->science->id))->toBe(['Aarav' => ['English', 'Science', 'Mathematics']]);

    // Two schedules of one section, kept apart.
    $save([$this->english->id]);
    $save([$this->english->id, $this->science->id], 'all', $this->science->id);
    expect($printed())->each->toBe(['English'])
        ->and($printed('all', $this->science->id))->toBe(['Aarav' => ['English', 'Science']])
        ->and($this->admit->savedSchedules($this->admin))->toHaveCount(2);

    // Saving again changes it; another section is left alone.
    $save([$this->maths->id]);
    expect($printed())->each->toBe(['Mathematics'])
        ->and($this->admit->savedSchedules($this->admin))->toHaveCount(2)
        ->and($this->admit->cards($this->exam, $this->eight, $this->b->id, $this->admin)[0]['papers'])->toHaveCount(2);

    expect(fn () => $save([]))->toThrow(DomainRefusal::class, 'at least one subject')
        ->and(fn () => $save([$this->english->id], 'practical'))->toThrow(DomainRefusal::class, 'at least one subject');

    // The teacher of A sees A's; removing one prints everything again.
    expect($this->admit->savedSchedules($this->teacher))->toHaveCount(2);
    $this->admit->deleteSchedule($this->admit->savedSchedule($this->exam, $this->eight, $this->a->id)->id, $this->admin);
    expect($printed()['Bela'])->toBe(['English', 'Mathematics']);
});
