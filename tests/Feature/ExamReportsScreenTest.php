<?php

use App\Http\Controllers\ExamCardController;
use App\Livewire\Exams\ExamReports;
use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\ExamReportNote;
use App\Models\Lookup;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\AcademicStructureService;
use App\Services\ExamService;
use App\Services\ExamSheetService;
use App\Services\MarkDistributionService;
use App\Services\ReportLayoutService;
use App\Support\Access\Abilities;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Examination → Exam reports, the screen (ExamReports) - a page a report in
| the sidebar. The figures are ExamSheetService's and have their own tests;
| these are what the screen adds: who may open each page, which criteria each
| report asks for, the address each Open button carries (the query contract
| of the report controllers), report cards from the class's layout, and
| saving notes and rules through it.
|
| Class VIII, sections A (Aarav 1, Bela 2) and B (Dev 1); Class IX, section A
| (Isha 1, a Science student). The Half Yearly is Notebook 20 + Term exam 80
| for VIII and a written paper alone for IX; the Annual is the same for VIII
| only. English is marked, Art graded ("Co-scholastic").
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-30 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $structure = app(AcademicStructureService::class);
    $exams = app(ExamService::class);
    $marks = app(MarkDistributionService::class);

    $this->eight = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VIII', 'name' => 'Class VIII', 'sequence' => 80]);
    $this->nine = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'IX', 'name' => 'Class IX', 'sequence' => 90]);
    $this->a = Section::create(['school_id' => $this->school->id, 'name' => 'A']);
    $this->b = Section::create(['school_id' => $this->school->id, 'name' => 'B']);
    // VIII runs A and B; IX runs A only.
    foreach ([[$this->eight, $this->a], [$this->eight, $this->b], [$this->nine, $this->a]] as [$class, $section]) {
        $class->sections()->attach($section->id, ['school_id' => $this->school->id, 'is_active' => true]);
    }

    $subject = fn (array $data) => $structure->saveSubject($data + ['source' => 'BOARD', 'category' => 'SCHOLASTIC', 'pass_percent' => 33]);
    $this->english = $subject(['code' => 'ENG', 'name' => 'English', 'type' => 'THEORY']);
    $this->art = $subject(['code' => 'ART', 'name' => 'Art Education', 'type' => 'PRACTICAL', 'category' => 'CO_SCHOLASTIC']);

    foreach ([$this->eight, $this->nine] as $class) {
        $structure->assignSubject($class, $this->english);
        $structure->assignSubject($class, $this->art);
    }

    $this->science = Lookup::create(['school_id' => $this->school->id, 'type' => 'stream', 'code' => 'SCI', 'name' => 'Science']);
    app(LookupCatalogue::class)->forget();

    $enrol = function (string $name, SchoolClass $class, Section $section, int $roll, ?int $stream = null) {
        $student = Student::factory()->create(['school_id' => $this->school->id, 'first_name' => $name, 'last_name' => 'Test']);
        Enrollment::create([
            'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $student->id,
            'school_class_id' => $class->id, 'section_id' => $section->id, 'roll_no' => $roll, 'status' => 'ACTIVE', 'stream_id' => $stream,
        ]);

        return $student;
    };

    $this->aarav = $enrol('Aarav', $this->eight, $this->a, 1);
    $this->bela = $enrol('Bela', $this->eight, $this->a, 2);
    $this->dev = $enrol('Dev', $this->eight, $this->b, 1);
    $this->isha = $enrol('Isha', $this->nine, $this->a, 1, $this->science->id);

    $this->principal = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'principal'], ['name' => 'Principal'])->id]);

    $this->hy = $exams->saveExam(['name' => 'Half Yearly', 'kind' => 'TERM', 'term' => 1, 'starts_on' => '2026-09-10', 'ends_on' => '2026-09-20', 'classes' => [$this->eight->id, $this->nine->id]]);
    $marks->save($this->hy, [$this->eight->id], [
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '20'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');
    $marks->save($this->hy, [$this->nine->id], [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '100']], null, '33');

    $this->annual = $exams->saveExam(['name' => 'Annual', 'kind' => 'TERM', 'term' => 2, 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-20', 'classes' => [$this->eight->id]]);
    $marks->save($this->annual, [$this->eight->id], [
        ['title' => 'Notebook', 'source' => 'INTERNAL', 'marks' => '20'],
        ['title' => 'Term exam', 'source' => 'WRITTEN', 'marks' => '80'],
    ], null, '33');

    foreach ([$this->hy, $this->annual] as $exam) {
        foreach ([$this->english, $this->art] as $s) {
            $exams->savePaper($exam, $this->eight, $s, []);
        }
    }
    $exams->savePaper($this->hy, $this->nine, $this->english, ['exam_on' => '2026-09-10']);

    $this->term = $marks->components($this->hy, $this->eight)->firstWhere('title', 'Term exam')->id;

    // A page of Exam reports, as its sidebar entry opens it.
    $this->screen = fn (User $user, string $page = 'all-class', array $query = []) => Livewire::actingAs($user)->withQueryParams($query)->test(ExamReports::class, ['page' => $page]);

    $this->readerRole = function (array $abilities) {
        $role = Role::create(['code' => 'reader_'.count($abilities), 'name' => 'Reader', 'scope' => 'staff']);
        foreach ($abilities as $ability) {
            DB::table('role_abilities')->insert(['role_id' => $role->id, 'ability' => $ability, 'created_at' => now(), 'updated_at' => now()]);
        }
        $role->forceFill(['abilities_configured_at' => now()])->save();
        app(RoleAbilities::class)->forget();

        return User::factory()->create(['role_id' => $role->id]);
    };

    // Class VIII's report cards print from a layout; IX has none.
    Storage::fake('local');
    $this->layout = app(ReportLayoutService::class)->create(['name' => 'Classes VI to VIII', 'class_ids' => [$this->eight->id], 'print_background' => true], $this->principal);
    $this->layout = app(ReportLayoutService::class)->addPage($this->layout, UploadedFile::fake()->image('card.png', 1240, 1754), $this->principal);
});

/** The open address split into its path and query. */
function reportLink(?string $url): array
{
    expect($url)->not->toBeNull();
    $parts = parse_url($url);
    parse_str($parts['query'] ?? '', $query);

    return [$parts['path'], $query];
}

// ------------------------------------------------------------ who may

it('is a page a report, and nobody without exam reports gets in', function () {
    $pages = [
        'all-class' => 'Consolidated — all class',
        'marksheet' => 'All marksheet',
        'ia-9-10' => 'Consolidated — IA and exam',
        'combine' => 'Consolidated — exams combined',
        'cards' => 'Report cards',
        'udise' => 'UDISE+ exam report',
        'toolsheets' => 'Toolsheets',
        'notes' => 'Report notes',
        'rules' => 'Report rules',
    ];

    foreach ($pages as $page => $title) {
        $this->actingAs($this->principal)->get(route('exams.report.'.$page))->assertOk()->assertSee($title);
    }

    // The old single page's address goes to the first.
    $this->actingAs($this->principal)->get(route('exams.reports'))->assertRedirect('/exams/report/all-class');

    $this->actingAs(($this->readerRole)(['exams.results']))->get(route('exams.report.all-class'))->assertForbidden();
});

it('keeps the consolidated reports in a dropdown inside Exam reports', function () {
    // Owner, 2026-12-14: Students tabulation and Report cards straight under
    // Examination, All marksheet off the menu, the three consolidated
    // reports a dropdown inside Exam reports.
    $html = $this->actingAs($this->principal)->get(route('exams.report.ia-9-10'))->assertOk()->getContent();
    $sidebar = substr($html, 0, strpos($html, 'Exams combined') + 200);

    expect($sidebar)->toContain('>Consolidated<')
        ->and($sidebar)->toContain('All class')
        ->and($sidebar)->toContain('IA and exam')
        ->and($html)->not->toContain('>All marksheet<');

    // On Permissions: an "Examination · Consolidated" box with the three ticks,
    // and no All marksheet tick anywhere.
    $catalogue = Abilities::catalogue();
    $box = collect($catalogue[__('Examination').' · '.__('Consolidated')] ?? [])->pluck('ability')->all();
    $examination = collect($catalogue[__('Examination')] ?? [])->pluck('ability');

    expect($box)->toBe(['exams.reports', 'exams.report.ia-9-10', 'exams.report.combine'])
        ->and($examination)->toContain('exams.report.tabulation', 'exams.report.cards')
        ->and(collect($catalogue)->flatten(1)->pluck('ability'))->not->toContain('exams.report.marksheet');
});

// ------------------------------------------------------------ criteria

it('shows each report only the criteria it needs', function (string $page, ?string $pick, array $see, array $dontSee) {
    // Class first: the exams are the class's (owner, 2026-12-09).
    $screen = ($this->screen)($this->principal, $page)->set('classId', $this->eight->id);

    if ($pick) {
        $screen->call('pick', $pick)->assertSet('report', $pick);
    }

    foreach ($see as $text) {
        $screen->assertSee($text);
    }

    foreach ($dontSee as $text) {
        $screen->assertDontSee($text);
    }
})->with([
    'all class' => ['all-class', null, ['Students a page', 'Students'], ['Marks of', 'Result date', 'Exam 1']],
    'marksheet' => ['marksheet', null, ['Marks of', 'Blank — for writing marks by hand'], ['Students a page', 'Result date']],
    'ia' => ['ia-9-10', null, ['Pick an exam'], ['Students a page', 'Marks of', 'Result date']],
    'combine' => ['combine', null, ['They print in the order the session holds them.'], ['Students a page', 'Result date']],
    'cards' => ['cards', null, ['Exams, in the layout’s order', 'Exam 1', 'Exam 2', 'Exam 3', 'Result date', 'School reopens', 'Print on plain paper (with the layout picture)'], ['Students a page', 'Printed on', 'Letterhead paper']],
    'udise' => ['udise', null, [], ['File', 'Result date', 'Students a page']],
    'subject toolsheet' => ['toolsheets', 'ts-subject', ['Subject', 'With the marks already in'], ['Result date']],
    'grade toolsheet' => ['toolsheets', 'ts-grade', ['With the marks already in'], ['Category']],
    'domain toolsheet' => ['toolsheets', 'ts-domain', ['Category'], ['Result date']],
]);

it('lets a page open only its own report', function () {
    // The toolsheets page switches between its three; no other page switches.
    ($this->screen)($this->principal, 'all-class')->call('pick', 'combine')->assertSet('report', 'all-class');
    ($this->screen)($this->principal, 'toolsheets')->assertSet('report', 'ts-subject')
        ->call('pick', 'ts-grade')->assertSet('report', 'ts-grade')
        ->call('pick', 'cards')->assertSet('report', 'ts-grade');

    // A page that is not one: 404.
    ($this->screen)($this->principal, 'card-primary')->assertNotFound();
});

it('offers the IA sheet only the classes with a part besides the written paper', function () {
    $screen = ($this->screen)($this->principal, 'all-class');
    expect($screen->viewData('classOptions'))->toBe([$this->eight->id => 'Class VIII', $this->nine->id => 'Class IX']);

    $screen = ($this->screen)($this->principal, 'ia-9-10');
    expect($screen->viewData('classOptions'))->toBe([$this->eight->id => 'Class VIII']);
});

it('picks the class, section and stream first, then offers only the class’s exams', function () {
    $screen = ($this->screen)($this->principal, 'combine')
        ->assertViewHas('examOptions', [])
        ->assertSee('Still to pick: a class, the exams.');

    // Class VIII sits both exams; IX only the Half Yearly.
    $screen->set('classId', $this->eight->id);
    expect(array_keys($screen->viewData('examOptions')))->toBe([$this->hy->id, $this->annual->id]);

    $screen->call('toggleExam', $this->hy->id)->call('toggleExam', $this->annual->id)
        ->set('classId', $this->nine->id)
        ->assertSet('examIds', [$this->hy->id]);
    expect(array_keys($screen->viewData('examOptions')))->toBe([$this->hy->id]);

    // IX has a stream: offered as soon as the class is picked.
    $screen->assertViewHas('streamOptions', [$this->science->id => 'Science']);

    // An exam the class does not sit is refused.
    $screen->call('toggleExam', $this->annual->id)->assertSet('examIds', [$this->hy->id]);
});

it('keeps exams in the session’s order on a sheet, one on a one-exam report', function () {
    ($this->screen)($this->principal, 'combine')->set('classId', $this->eight->id)
        ->call('toggleExam', $this->annual->id)
        ->call('toggleExam', $this->hy->id)
        ->assertSet('examIds', [$this->hy->id, $this->annual->id]);

    // A single-exam report keeps the first from the address.
    ($this->screen)($this->principal, 'all-class', ['class' => $this->eight->id, 'exams' => [$this->annual->id, $this->hy->id]])->assertSet('examIds', [$this->hy->id]);

    // An exam from the address that is not this session's is dropped.
    ($this->screen)($this->principal, 'combine', ['class' => $this->eight->id, 'exams' => [999999, $this->hy->id]])
        ->assertSet('examIds', [$this->hy->id]);
});

it('keeps report card exams in the slots picked - the layout’s Exam 1, 2, 3', function () {
    $screen = ($this->screen)($this->principal, 'cards')->set('classId', $this->eight->id)
        ->call('setSlot', 0, $this->annual->id)
        ->call('setSlot', 1, $this->hy->id)
        ->assertSet('examIds', [$this->annual->id, $this->hy->id]);

    // Picking an exam already in another slot moves it; clearing a slot closes up.
    $screen->call('setSlot', 1, $this->annual->id)->assertSet('examIds', [$this->annual->id]);
    $screen->call('setSlot', 1, $this->hy->id)->call('setSlot', 0, '')->assertSet('examIds', [$this->hy->id]);

    // No more than three, and the address keeps its order.
    ($this->screen)($this->principal, 'cards', ['class' => $this->eight->id, 'exams' => [$this->annual->id, $this->hy->id]])->assertSet('examIds', [$this->annual->id, $this->hy->id]);
    ($this->screen)($this->principal, 'cards')->call('setSlot', 3, $this->hy->id)->assertSet('examIds', []);
});

it('says what is still needed, and opens nothing until it is there', function () {
    $screen = ($this->screen)($this->principal, 'all-class')
        ->assertViewHas('open', null)
        ->assertSee('Still to pick: a class, an exam.');

    $screen->set('classId', $this->eight->id)->call('pickExam', $this->hy->id)
        ->assertViewHas('open', null)
        ->assertSee('Still to pick: a section.');

    $screen->set('sectionId', $this->a->id)->set('perPage', '0')
        ->assertViewHas('open', null)
        ->assertSee('students a page, 1 to 10');

    $screen->set('perPage', '3');
    expect($screen->viewData('open'))->not->toBeNull();
});

it('leaves even the only section to pick, and a class with streams offers them', function () {
    ($this->screen)($this->principal, 'cards')->set('classId', $this->nine->id)
        ->call('setSlot', 0, $this->hy->id)
        ->assertSet('sectionId', null)
        ->assertViewHas('sectionOptions', [0 => 'All sections', $this->a->id => 'A'])
        ->set('sectionId', $this->a->id)
        ->assertSet('sectionId', $this->a->id)
        ->assertViewHas('streamOptions', [$this->science->id => 'Science']);
});

// ------------------------------------------------------------ the address

it('opens each report with exactly the query its controller reads', function () {
    $base = ['exams' => [(string) $this->hy->id], 'class' => (string) $this->eight->id, 'section' => (string) $this->a->id, 'students' => 'active'];
    $open = function (string $page, ?string $report = null) {
        $screen = ($this->screen)($this->principal, $page);

        if ($report) {
            $screen->call('pick', $report);
        }

        return $screen->set('classId', $this->eight->id)->set('sectionId', $this->a->id)->call('pickExam', $this->hy->id);
    };

    [$path, $query] = reportLink($open('all-class')->set('perPage', '3')->viewData('open'));
    expect($path)->toEndWith('/exams/reports/sheets/all-class')->and($query)->toBe($base + ['per_page' => '3']);

    [$path, $query] = reportLink($open('marksheet')->set('partId', $this->term)->set('blank', true)->viewData('open'));
    expect($path)->toEndWith('/exams/reports/sheets/marksheet')->and($query)->toBe($base + ['part' => (string) $this->term, 'blank' => '1']);

    [$path, $query] = reportLink($open('ia-9-10')->set('students', 'all')->viewData('open'));
    expect($path)->toEndWith('/exams/reports/sheets/ia-9-10')->and($query)->toBe(array_merge($base, ['students' => 'all']));

    [$path, $query] = reportLink($open('toolsheets', 'ts-subject')->set('subjectId', $this->english->id)->set('filled', true)->viewData('open'));
    expect($path)->toEndWith('/exams/reports/toolsheet/subject')->and($query)->toBe($base + ['subject' => (string) $this->english->id, 'filled' => '1']);

    [$path, $query] = reportLink($open('toolsheets', 'ts-grade')->viewData('open'));
    expect($path)->toEndWith('/exams/reports/toolsheet/grade')->and($query)->toBe($base + ['filled' => '0']);

    // The one category of graded subject is picked for the office.
    [$path, $query] = reportLink($open('toolsheets', 'ts-domain')->viewData('open'));
    expect($path)->toEndWith('/exams/reports/toolsheet/domain')->and($query)->toBe($base + ['kind_id' => (string) Subject::query()->where('category', 'CO_SCHOLASTIC')->value('kind_id'), 'filled' => '0']);
});

it('opens the many-exam reports with every exam in order, and the whole class as section 0', function () {
    $screen = ($this->screen)($this->principal, 'combine')
        ->set('classId', $this->eight->id)->set('sectionId', 0)
        ->call('toggleExam', $this->annual->id)->call('toggleExam', $this->hy->id);

    [$path, $query] = reportLink($screen->viewData('open'));
    expect($path)->toEndWith('/exams/reports/sheets/combine')
        ->and($query)->toBe(['exams' => [(string) $this->hy->id, (string) $this->annual->id], 'class' => (string) $this->eight->id, 'section' => '0', 'students' => 'active']);

    $screen = ($this->screen)($this->principal, 'udise')
        ->set('classId', $this->eight->id)->set('sectionId', 0)->call('toggleExam', $this->hy->id);
    [$path, $query] = reportLink($screen->viewData('open'));
    expect($path)->toEndWith('/exams/reports/udise')
        ->and($query)->toBe(['exams' => [(string) $this->hy->id], 'class' => (string) $this->eight->id, 'section' => '0', 'students' => 'active']);
});

it('opens report cards with the exam slots, the dates, the picture choice and one student', function () {
    $screen = ($this->screen)($this->principal, 'cards')
        ->set('classId', $this->eight->id)->set('sectionId', $this->a->id)
        ->call('setSlot', 0, $this->annual->id)->call('setSlot', 1, $this->hy->id)
        ->set('resultDate', '2026-09-30')->set('reopenDate', '2026-10-12')
        // The layout prints its picture: ticked for the office, who can untick it.
        ->assertSet('background', true)
        ->assertSee('Class VIII prints from the layout “Classes VI to VIII”.')
        ->assertSee('Open the layout');

    [$path, $query] = reportLink($screen->viewData('open'));
    expect($path)->toEndWith('/exams/reports/cards')
        ->and($query)->toBe([
            'exams' => [(string) $this->annual->id, (string) $this->hy->id], 'class' => (string) $this->eight->id, 'section' => (string) $this->a->id,
            'students' => 'active', 'result_date' => '30-09-2026', 'reopen_date' => '12-10-2026', 'background' => '1', 'letterhead' => '1',
        ]);

    // The section's students, each with a print of their own card.
    $list = $screen->viewData('cardList');
    expect(collect($list['students'])->pluck('student.id')->all())->toBe([$this->aarav->id, $this->bela->id]);
    [, $one] = reportLink($screen->viewData('linkFor')(['student' => $this->bela->id]));
    expect($one['student'])->toBe((string) $this->bela->id)->and($one['background'])->toBe('1');
    $screen->assertSee('Aarav Test')->assertSee('Print all cards');

    $screen->set('background', false);
    [, $query] = reportLink($screen->viewData('open'));
    expect($query['background'])->toBe('0');

    // The layout link opens it in the designer.
    expect($screen->html())->toContain(route('exams.report.layouts', ['layout' => $this->layout->id]));
});

it('says when a class has no report layout, and prints it on the standard card', function () {
    $screen = ($this->screen)($this->principal, 'cards')->set('classId', $this->nine->id)
        ->call('setSlot', 0, $this->hy->id)->set('sectionId', $this->a->id)->set('streamId', $this->science->id)->set('resultDate', '')
        ->assertSee('Class IX has no report layout of its own, so its cards print on the standard card')
        ->assertDontSee('Still to pick');
    expect($screen->viewData('open'))->toContain('/exams/reports/cards');

    // Somebody who may not edit layouts is told who can.
    ($this->screen)(($this->readerRole)(['exams.reports', 'exams.report.cards']), 'cards')->set('classId', $this->nine->id)
        ->call('setSlot', 0, $this->hy->id)
        ->assertSee('Somebody with Edit on Exam reports sets it');
});

it('says when the class’s layout has no pages yet', function () {
    app(ReportLayoutService::class)->removePage($this->layout, 0);

    ($this->screen)($this->principal, 'cards')->set('classId', $this->eight->id)
        ->call('setSlot', 0, $this->hy->id)->set('sectionId', $this->a->id)
        ->assertSee('The layout “Classes VI to VIII” has no pages yet, so the cards print on the standard card')
        ->assertDontSee('Still to pick');
});

it('asks for a section when more cards than the printer takes at once would print', function () {
    $max = ExamCardController::$maxCards;
    ExamCardController::$maxCards = 2;

    try {
        // Class VIII: three students over two sections.
        $screen = ($this->screen)($this->principal, 'cards')->set('classId', $this->eight->id)
            ->call('setSlot', 0, $this->hy->id)->set('sectionId', 0)
            ->assertViewHas('tooMany', true)
            ->assertSee('That is 3 cards — more than 2 print at once.');
        expect($screen->html())->toContain('data-too-many')->not->toContain('data-open-report');

        $screen->set('sectionId', $this->a->id)->assertViewHas('tooMany', false);
        expect($screen->html())->toContain('data-open-report');
    } finally {
        ExamCardController::$maxCards = $max;
    }
});

it('says so when a class has no marks distribution, or no marks yet', function () {
    $exams = app(ExamService::class);
    $bare = $exams->saveExam(['name' => 'Unit Test', 'kind' => 'UNIT_TEST', 'term' => 1, 'starts_on' => '2026-08-01', 'ends_on' => '2026-08-02', 'classes' => [$this->eight->id, $this->nine->id]]);
    app(MarkDistributionService::class)->save($bare, [$this->eight->id], [['title' => 'Paper', 'source' => 'WRITTEN', 'marks' => '25']], null, '8');

    ($this->screen)($this->principal, 'all-class')->set('classId', $this->nine->id)
        ->call('pickExam', $bare->id)
        ->assertSee('Class IX has no marks distribution in Unit Test')
        ->assertViewHas('open', null);

    ($this->screen)($this->principal, 'all-class')->set('classId', $this->eight->id)
        ->call('pickExam', $bare->id)
        ->assertSee('No marks are entered for Class VIII in Unit Test yet');
});

// ------------------------------------------------------------ notes

it('saves a student’s notes, and says what is wrong under the box', function () {
    $screen = ($this->screen)($this->principal, 'notes')
        ->set('classId', $this->eight->id)->set('sectionId', $this->a->id);

    expect(collect($screen->get('noteRows'))->pluck('id')->all())->toBe([$this->aarav->id, $this->bela->id]);

    $screen->set("notes.{$this->aarav->id}", ['promoted_to' => 'Class IX-A', 'remark' => 'Works hard.', 'height_cm' => '135', 'weight_kg' => '32.5'])
        ->call('saveNote', $this->aarav->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    $note = ExamReportNote::query()->where('student_id', $this->aarav->id)->firstOrFail();
    expect($note->promoted_to)->toBe('Class IX-A')
        ->and((float) $note->height_cm)->toBe(135.0)
        ->and((float) $note->weight_kg)->toBe(32.5);

    $screen->set("notes.{$this->bela->id}.height_cm", '999')
        ->call('saveNote', $this->bela->id)
        ->assertHasErrors(["notes.{$this->bela->id}.height_cm"])
        ->assertSee('Height is in centimetres, 30 to 250.');

    expect(ExamReportNote::query()->where('student_id', $this->bela->id)->exists())->toBeFalse();

    // Somebody not on the list: refused.
    $screen->call('saveNote', $this->dev->id)->assertDispatched('toast', variant: 'error');
    expect(ExamReportNote::query()->where('student_id', $this->dev->id)->exists())->toBeFalse();
});

it('fills promoted to for the empty ones with the next class and section', function () {
    app(ExamSheetService::class)->saveNote($this->bela, $this->session->id, ['promoted_to' => 'Detained'], $this->principal);

    $screen = ($this->screen)($this->principal, 'notes', ['class' => $this->eight->id, 'section' => $this->a->id])
        ->assertSet('promoteTo', 'Class IX-A')
        ->call('fillPromoted')
        ->assertDispatched('toast', variant: 'success');

    expect(ExamReportNote::query()->where('student_id', $this->aarav->id)->value('promoted_to'))->toBe('Class IX-A')
        ->and(ExamReportNote::query()->where('student_id', $this->bela->id)->value('promoted_to'))->toBe('Detained');

    $screen->set('promoteTo', '  ')->call('fillPromoted')->assertHasErrors('promoteTo');
});

it('needs the page’s Edit to save notes or rules', function () {
    $reader = ($this->readerRole)(['exams.reports', 'exams.report.notes']);

    $screen = ($this->screen)($reader, 'notes', ['class' => $this->eight->id, 'section' => $this->a->id])
        ->assertSee('You can see these notes but not change them.')
        ->set("notes.{$this->aarav->id}.remark", 'Sneaky')
        ->call('saveNote', $this->aarav->id)
        ->assertDispatched('toast', variant: 'error');

    expect(ExamReportNote::query()->count())->toBe(0);

    // No Rules page, even from the address; its saves are refused.
    $this->actingAs($reader)->get(route('exams.report.rules'))->assertForbidden();
    $screen->set('rules', ['ranked' => '0'])->call('saveRules')->assertDispatched('toast', variant: 'error');
    expect(app(ExamSheetService::class)->settings()['ranked'])->toBe(3);
});

// ------------------------------------------------------------ rules

it('saves the rules, and refuses bad ones with a reason', function () {
    $screen = ($this->screen)($this->principal, 'rules')
        ->assertSee('Result rules')
        // Layouts replaced the fixed cards' alignment.
        ->assertDontSee('Card alignment')
        ->assertSet('rules.theory_pass_percent', '33')
        ->assertSet('rules.ranked', '3');

    expect($screen->get('rules.divisions'))->toHaveCount(4);

    $screen->call('addDivision')
        ->set('rules.divisions.4', ['label' => 'Pass', 'min' => '25'])
        ->set('rules.theory_pass_percent', '')
        ->set('rules.ranked', '0')
        ->set('rules.rank_style', 'number')
        ->set('rules.carried_rounding', 'half')
        ->call('saveRules')
        ->assertHasNoErrors()
        ->assertDispatched('toast', variant: 'success');

    $settings = app(ExamSheetService::class)->settings();
    expect(collect($settings['divisions'])->pluck('label')->all())->toBe(['Dist.', 'I', 'II', 'III', 'Pass'])
        ->and($settings['theory_pass_percent'])->toBeNull()
        ->and($settings['ranked'])->toBe(0)
        ->and($settings['rank_style'])->toBe('number')
        ->and($settings['carried_rounding'])->toBe('half');

    $screen->call('removeDivision', 4)->set('rules.divisions.0.min', '120')->call('saveRules')
        ->assertHasErrors('rules.divisions')
        ->assertSee('Dist. needs a percentage from 0 to 100.');

    $screen->set('rules.divisions.0.min', '75')->set('rules.theory_pass_percent', '150')->call('saveRules')
        ->assertHasErrors('rules.theory_pass_percent');

    expect(collect(app(ExamSheetService::class)->settings()['divisions'])->pluck('label')->all())->toContain('Pass');
});
