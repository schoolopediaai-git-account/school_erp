<?php

use App\Livewire\Exams\MarksEntry;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\GradeScaleService;
use App\Services\MarkDistributionService;
use App\Services\MarkEntryService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| The marks grid against its SLOs (M11-10, PROJECT_PLAN 8.2, R-9).
|
| A full class the way a term looks: forty students in one section, eight
| subjects - seven marked, one graded - and a Half Yearly with the periodic
| test carried in, laid out twice: two parts typed, and CBSE's three
| (notebook, subject enrichment, term exam). A teacher opens each list, types
| the whole class, and hands it in.
|
| The budgets:
|
|   - Livewire payload per request   < 100 KB  (what goes back to the browser)
|   - marks grid save, 40 students   < 2 s
|   - Livewire action round-trip     < 400 ms  (p95 - one row's autosave, opening a list)
|
| The payload is what /livewire/update would send: the component's snapshot
| and its effects, HTML included. Timings are in-process, so they leave out
| the network and the browser - they are the server's share of the budget,
| which is the part the code decides.
|
| PERF_REPORT=1 prints what was measured.
*/

const GRID_STUDENTS = 40;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-25 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);
    $this->entry = app(MarkEntryService::class);

    $this->class = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->section = Section::create(['school_id' => $this->school->id, 'name' => 'A']);

    // Seven marked subjects and one graded, as a CBSE class VIII has.
    $this->subjects = collect([
        ['ENG', 'English'], ['HIN', 'Hindi'], ['MATH', 'Mathematics'], ['SCI', 'Science'],
        ['SST', 'Social Science'], ['SANS', 'Sanskrit'], ['COMP', 'Computer Science'],
    ])->map(fn ($s) => $structure->saveSubject(['code' => $s[0], 'name' => $s[1], 'source' => 'BOARD', 'category' => 'SCHOLASTIC', 'type' => 'THEORY', 'pass_percent' => 33]))
        ->push($structure->saveSubject(['code' => 'ART', 'name' => 'Art Education', 'source' => 'BOARD', 'category' => 'CO_SCHOLASTIC', 'type' => 'PRACTICAL']));

    foreach ($this->subjects as $subject) {
        $structure->assignSubject($this->class, $subject);
    }

    $grades = app(GradeScaleService::class);
    $grades->createFromTemplate('percentage-five');
    $grades->setUses($grades->createFromTemplate('cbse-coscholastic-3'), [], []);

    for ($i = 1; $i <= GRID_STUDENTS; $i++) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Student '.$i]);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => app(SchoolContext::class)->sessionId(),
            'student_id' => $student->id, 'school_class_id' => $this->class->id, 'section_id' => $this->section->id,
            'roll_no' => $i, 'status' => 'ACTIVE',
        ]);
    }

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    // Periodic Test 1, sat and marked: the Half Yearly carries it.
    $pt = $exams->saveExam(['name' => 'Periodic Test 1', 'kind' => 'PERIODIC_TEST', 'term' => 1, 'starts_on' => '2026-07-20', 'ends_on' => '2026-07-31', 'classes' => [$this->class->id]]);
    $marks->save($pt, [$this->class->id], [['title' => 'Test paper', 'source' => 'WRITTEN', 'marks' => '40']], null, '14');
    foreach ($this->subjects as $i => $subject) {
        $exams->savePaper($pt, $this->class, $subject, ['exam_on' => Carbon::parse('2026-07-20')->addWeekdays($i)->toDateString()]);
    }
    $exams->publish($pt);

    foreach ($this->subjects->reject(fn (Subject $s) => $s->isGraded()) as $subject) {
        $this->entry->saveRows($pt, $this->class, $this->section, $subject, gridRows($pt, $subject, $this->principal, $this->class, $this->section), $this->principal);
    }

    $this->pt = $pt;
});

/**
 * The Half Yearly, laid out as the case says: its parts, the periodic test
 * carried in first.
 *
 * @param  list<array{0: string, 1: string, 2: string}>  $parts  [title, source, marks]
 */
function halfYearly(array $parts): Exam
{
    $exams = app(ExamService::class);
    $class = test()->class;

    $exam = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-24', 'classes' => [$class->id]]);
    app(MarkDistributionService::class)->save($exam, [$class->id], array_merge(
        [['title' => 'Periodic test', 'source' => 'CARRIED', 'marks' => '10', 'from' => [test()->pt->id]]],
        array_map(fn ($p) => ['title' => $p[0], 'source' => $p[1], 'marks' => $p[2]], $parts),
    ));

    foreach (test()->subjects as $i => $subject) {
        $exams->savePaper($exam, $class, $subject, ['exam_on' => Carbon::parse('2026-09-10')->addWeekdays($i)->toDateString()]);
    }

    return $exams->publish($exam);
}

/** Every student's boxes for a list: made-up marks, the same on every run. */
function gridRows(Exam $exam, Subject $subject, User $user, SchoolClass $class, Section $section): array
{
    $sheet = app(MarkEntryService::class)->sheet($exam, $class, $section, $subject, $user);
    $rows = [];

    foreach ($sheet['rows'] as $row) {
        $sid = $row['student']->id;

        if ($sheet['graded']) {
            $rows[$sid] = [MarkEntryService::GRADE => $sheet['bands']->pluck('grade')->values()[$sid % max(1, $sheet['bands']->count())] ?? 'A'];

            continue;
        }

        foreach ($sheet['entry'] as $part) {
            $max = $sheet['max'][$part->id];
            $rows[$sid][$part->id] = (string) round($max * (0.4 + (($sid * 7 + $part->id) % 55) / 100) * 2) / 2;
        }
    }

    return $rows;
}

/** What /livewire/update would send back for this component, in bytes. */
function gridPayload(Testable $screen): int
{
    return strlen(json_encode([
        'components' => [['snapshot' => json_encode($screen->snapshot), 'effects' => $screen->effects]],
    ]));
}

/**
 * Milliseconds a call takes, how many queries it ran, and how often the
 * most repeated query ran - a query run once per student is an N+1.
 */
function gridMeasure(callable $work): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $start = hrtime(true);
    $work();
    $ms = (hrtime(true) - $start) / 1e6;
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    // The same statement with different ids is the same query.
    $shapes = collect($log)->map(fn ($q) => preg_replace('/[0-9]+/', '?', $q['query']))->countBy();
    $repeat = $shapes->max() ?? 0;

    return [$ms, count($log), $repeat];
}

function p95(array $values): float
{
    sort($values);

    return $values[(int) ceil(0.95 * count($values)) - 1];
}

it('opens, fills and hands in a class of forty inside the budgets', function (array $parts) {
    $this->exam = halfYearly($parts);
    $this->rowsFor = fn (Exam $exam, Subject $subject) => gridRows($exam, $subject, $this->principal, $this->class, $this->section);

    $screen = Livewire::actingAs($this->principal)
        ->withQueryParams(['exam' => $this->exam->id, 'show' => 'all'])
        ->test(MarksEntry::class);

    // One list opened and closed first, so what is timed is the code and not
    // the first compile of the Blade views.
    $screen->call('open', $this->class->id, $this->section->id, $this->subjects->first()->id)->call('close');

    $seen = ['open' => [], 'open_kb' => [], 'save40' => [], 'save40_kb' => [], 'save40_q' => [], 'save40_repeat' => [], 'save1' => [], 'save1_q' => [], 'submit' => [], 'submit_kb' => []];

    foreach ($this->subjects as $subject) {
        [$ms] = gridMeasure(fn () => $screen->call('open', $this->class->id, $this->section->id, $subject->id));
        $seen['open'][] = $ms;
        $seen['open_kb'][] = gridPayload($screen) / 1024;

        $rows = ($this->rowsFor)($this->exam, $subject);
        expect($rows)->toHaveCount(GRID_STUDENTS);

        // The whole class at once: a paste, or autosave catching up.
        [$ms, $q, $repeat] = gridMeasure(fn () => $screen->call('saveRows', $rows));
        $seen['save40'][] = $ms;
        $seen['save40_q'][] = $q;
        $seen['save40_repeat'][] = $repeat;
        $seen['save40_kb'][] = gridPayload($screen) / 1024;
        expect($screen->effects['returns'][0]['ok'] ?? false)->toBeTrue()
            ->and($screen->effects['returns'][0]['errors'] ?? null)->toBe([]);

        // One row changed: the everyday autosave.
        $one = array_slice($rows, 5, 1, true);
        $sid = array_key_first($one);
        $one[$sid] = $subject->isGraded() ? $one[$sid] : array_map(fn ($v) => (string) max(0, (float) $v - 1), $one[$sid]);
        [$ms, $q] = gridMeasure(fn () => $screen->call('saveRows', $one));
        $seen['save1'][] = $ms;
        $seen['save1_q'][] = $q;

        [$ms] = gridMeasure(fn () => $screen->call('submit'));
        $seen['submit'][] = $ms;
        $seen['submit_kb'][] = gridPayload($screen) / 1024;

        $screen->call('close');
    }

    // Every list is in.
    expect($this->entry->sheets($this->exam, $this->principal)->pluck('status')->unique()->values()->all())->toBe(['SUBMITTED']);

    if (getenv('PERF_REPORT')) {
        $line = fn (string $k) => sprintf('%-10s max %8.1f  p95 %8.1f', $k, max($seen[$k]), p95($seen[$k]));
        fwrite(STDERR, "\n".implode("\n", array_map($line, array_keys($seen)))."\n");
    }

    // Payload: every response under 100 KB.
    expect(max($seen['open_kb']))->toBeLessThan(100)
        ->and(max($seen['save40_kb']))->toBeLessThan(100)
        ->and(max($seen['submit_kb']))->toBeLessThan(100);

    // A whole class saved inside 2 s; one row and opening a list inside 400 ms.
    expect(max($seen['save40']))->toBeLessThan(2000)
        ->and(p95($seen['save1']))->toBeLessThan(400)
        ->and(p95($seen['open']))->toBeLessThan(400);

    // No query runs once per student: saving forty rows is a handful of
    // statements, not one a box (it was 260 before the upsert).
    expect(max($seen['save40_repeat']))->toBeLessThan(GRID_STUDENTS / 4)
        ->and(max($seen['save40_q']))->toBeLessThan(150);
})->with([
    'notebook and term exam' => [[['Notebook', 'INTERNAL', '10'], ['Term exam', 'WRITTEN', '80']]],
    'CBSE: notebook, subject enrichment, term exam' => [[['Notebook', 'INTERNAL', '5'], ['Subject enrichment', 'INTERNAL', '5'], ['Term exam', 'WRITTEN', '80']]],
]);
