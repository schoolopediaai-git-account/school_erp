<?php

use App\Livewire\Reports\ElibraryReport;
use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use App\Services\SmartClass\ElibraryReport as ElibraryReportService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

/*
| Reports -> E-library report (docs/design/smart-class-elibrary-plan.md 3.3,
| 9.5; E8.2-E8.4, E13.9): opens and different readers per PDF between two
| dates, the kind / class / subject filters (the class is an E-library
| class), the drill-down of who opened a PDF, and the ability.
|
| E-library classes V and IX each have a Mathematics, with a chapter and
| topic; Novel is a general subject. Asha, Bina and Chetan open PDFs.
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);
    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->five = ElibraryClass::factory()->create(['name' => 'Class V', 'sort_order' => 5]);
    $this->nine = ElibraryClass::factory()->create(['name' => 'Class IX', 'sort_order' => 9]);

    $role = fn (string $code) => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => 'staff']);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->clerk = User::factory()->create(['role_id' => $role('clerk')->id]);
    $this->asha = User::factory()->create(['name' => 'Asha Rao', 'role_id' => $role('teacher')->id]);
    $this->bina = User::factory()->create(['name' => 'Bina Das', 'role_id' => $role('teacher')->id]);
    $this->chetan = User::factory()->create(['name' => 'Chetan Roy', 'role_id' => $role('teacher')->id]);

    $this->maths = Subject::factory()->inClass($this->five)->create(['name' => 'Mathematics']);
    $this->nineMaths = Subject::factory()->inClass($this->nine)->create(['name' => 'Mathematics']);
    $this->novel = Subject::factory()->general()->create(['name' => 'Novel']);

    $pdf = function (Subject $subject, string $title) {
        $chapter = Chapter::factory()->create(['subject_id' => $subject->id, 'number' => '1', 'name' => 'Numbers']);
        $topic = Topic::factory()->create(['chapter_id' => $chapter->id, 'name' => 'Counting']);

        return Document::factory()->onTopic($topic)->create(['title' => $title]);
    };
    $this->fivePdf = $pdf($this->maths, 'Counting for V');
    $this->ninePdf = $pdf($this->nineMaths, 'Counting for IX');
    $this->novelPdf = Document::factory()->create(['subject_id' => $this->novel->id, 'title' => 'Malgudi Days']);

    $open = fn (Document $doc, User $who, string $at, string $via = 'web') => DocumentOpen::query()->create([
        'document_id' => $doc->id, 'user_id' => $who->id, 'opened_at' => $at, 'via' => $via,
    ]);

    // Class V PDF: Asha twice, Bina once -> 3 opens, 2 readers.
    $open($this->fivePdf, $this->asha, '2026-11-02 09:00:00');
    $open($this->fivePdf, $this->asha, '2026-11-03 10:00:00', 'app');
    $open($this->fivePdf, $this->bina, '2026-11-03 11:00:00');
    // Class IX PDF: Chetan once.
    $open($this->ninePdf, $this->chetan, '2026-11-04 12:00:00');
    // Novel: Bina once in range, once long before.
    $open($this->novelPdf, $this->bina, '2026-11-05 08:00:00');
    $open($this->novelPdf, $this->bina, '2026-09-01 08:00:00');

    $this->range = ['from' => '2026-11-01', 'to' => '2026-11-30'];
});

/** document id => [opens, readers] for these filters. */
function elibraryReportRows(array $filters): array
{
    return collect(app(ElibraryReportService::class)->rows($filters)->items())
        ->mapWithKeys(fn ($row) => [(int) $row->document_id => [(int) $row->opens, (int) $row->readers]])
        ->all();
}

it('counts opens and different readers per PDF between the dates, most opened first', function () {
    $rows = elibraryReportRows($this->range);

    expect($rows)->toBe([
        $this->fivePdf->id => [3, 2],
        $this->ninePdf->id => [1, 1],
        $this->novelPdf->id => [1, 1],
    ])->and(array_key_first($rows))->toBe($this->fivePdf->id);

    expect(app(ElibraryReportService::class)->totals($this->range))
        ->toBe(['documents' => 3, 'opens' => 5, 'readers' => 3]);

    // The September open counts only when September is asked for.
    expect(elibraryReportRows(['from' => '2026-09-01', 'to' => '2026-09-30']))->toBe([$this->novelPdf->id => [1, 1]]);
});

it('filters by kind, class and subject', function () {
    expect(array_keys(elibraryReportRows($this->range + ['kind' => 'general'])))->toBe([$this->novelPdf->id])
        ->and(array_keys(elibraryReportRows($this->range + ['kind' => 'class'])))->toEqualCanonicalizing([$this->fivePdf->id, $this->ninePdf->id])
        ->and(array_keys(elibraryReportRows($this->range + ['kind' => 'class', 'class_id' => $this->nine->id])))->toBe([$this->ninePdf->id])
        ->and(array_keys(elibraryReportRows($this->range + ['subject_id' => $this->novel->id])))->toBe([$this->novelPdf->id])
        // A class is only for class subjects: with "general" it is ignored.
        ->and(array_keys(elibraryReportRows($this->range + ['kind' => 'general', 'class_id' => $this->nine->id])))->toBe([$this->novelPdf->id]);
});

it('keeps a removed PDF’s opens in the report', function () {
    $this->ninePdf->delete();

    expect(elibraryReportRows($this->range))->toHaveKey($this->ninePdf->id)
        ->and(app(ElibraryReportService::class)->describe([$this->ninePdf->id])[$this->ninePdf->id]['removed'])->toBeTrue();
});

it('shows the report and who opened a PDF, with names from the main database', function () {
    $this->actingAs($this->principal);

    Livewire::test(ElibraryReport::class)
        ->set('from', '2026-11-01')
        ->set('to', '2026-11-30')
        ->assertSee('Counting for V')
        ->assertSee('Malgudi Days')
        ->assertSee('Class V')
        ->assertSee('Class IX')
        ->call('open', $this->fivePdf->id)
        ->assertSee('Who opened it')
        ->assertSee('Asha Rao')
        ->assertSee('Bina Das')
        ->assertDontSee('Chetan Roy');
});

it('empties class and subject when the kind changes, and the subject when the class changes', function () {
    $this->actingAs($this->principal);

    Livewire::test(ElibraryReport::class)
        ->set('kind', 'class')
        ->set('classId', $this->five->id)
        ->set('subjectId', $this->maths->id)
        ->set('classId', $this->nine->id)
        ->assertSet('subjectId', null)
        ->set('subjectId', $this->nineMaths->id)
        ->set('kind', 'general')
        ->assertSet('classId', null)
        ->assertSet('subjectId', null);
});

it('is only for elibrary.reports', function () {
    $this->actingAs($this->principal)->get(route('reports.elibrary'))->assertOk()->assertSee('E-library report');
    $this->actingAs($this->clerk)->get(route('reports.elibrary'))->assertForbidden();
});

it('offers the E-library classes in the Class filter, and only that class’s subjects', function () {
    $this->actingAs($this->principal);
    $report = app(ElibraryReportService::class);

    expect($report->classOptions())->toBe([$this->five->id => 'Class V', $this->nine->id => 'Class IX'])
        ->and($report->subjectOptions('class', $this->nine->id))->toBe([$this->nineMaths->id => 'Mathematics'])
        ->and($report->subjectOptions('general', null))->toBe([$this->novel->id => 'Novel'])
        ->and($report->describe([$this->ninePdf->id, $this->novelPdf->id]))
        ->sequence(
            fn ($row) => $row->class->toBe('Class IX'),
            fn ($row) => $row->class->toBe(''),
        );

    // A class removed since still names its PDFs.
    $this->nine->delete();
    expect($report->describe([$this->ninePdf->id])[$this->ninePdf->id]['class'])->toBe('Class IX')
        ->and($report->classOptions())->toBe([$this->five->id => 'Class V']);
});

it('exports every PDF the filters select to Excel, numbers as numbers, with the totals', function () {
    $this->actingAs($this->principal);

    $page = Livewire::test(ElibraryReport::class)
        ->set('from', '2026-11-01')
        ->set('to', '2026-11-30')
        ->set('kind', 'class')
        ->assertSee('Export to Excel')
        ->call('export')
        ->assertFileDownloaded('elibrary-report-2026-11-01-to-2026-11-30.xlsx');

    $file = downloadedWorkbook($page);
    $sheets = workbookSheets($file);
    @unlink($file);

    $pdfs = $sheets['PDFs'];
    expect(array_slice($pdfs[0], 0, 7))->toBe(['PDF', 'Chapter and topic', 'Book', 'Class', 'Times opened', 'People who opened', 'Last opened'])
        // Class books only: the Novel is left out. Two PDFs, then Total.
        ->and($pdfs)->toHaveCount(4)
        ->and(array_column($pdfs, 0))->toBe(['PDF', 'Counting for V', 'Counting for IX', 'Total'])
        ->and($pdfs[1][3])->toBe('Class V')
        ->and($pdfs[1][4])->toEqual(3)->and($pdfs[1][5])->toEqual(2)
        ->and($pdfs[1][6])->toBe('03/11/2026 11:00')
        ->and($pdfs[2][4])->toEqual(1)->and($pdfs[2][5])->toEqual(1)
        // Different people over every row: Asha, Bina, Chetan.
        ->and($pdfs[3][4])->toEqual(4)->and($pdfs[3][5])->toEqual(3)
        ->and($sheets)->toHaveKey('Summary');

    // More rows than one page: every one is in the file, not just the page shown.
    foreach (range(1, ElibraryReport::PER_PAGE + 2) as $i) {
        $doc = Document::factory()->create(['subject_id' => $this->novel->id, 'title' => 'Story '.$i]);
        DocumentOpen::query()->create(['document_id' => $doc->id, 'user_id' => $this->asha->id, 'opened_at' => '2026-11-10 09:00:00', 'via' => 'web']);
    }

    $file = tempnam(sys_get_temp_dir(), 'el').'.xlsx';
    app(ElibraryReportService::class)->writeWorkbook($file, $this->range);
    $rows = workbookSheets($file)['PDFs'];
    @unlink($file);

    // Heading + 3 + 27 + Total.
    expect($rows)->toHaveCount(1 + 3 + ElibraryReport::PER_PAGE + 2 + 1);
});

it('refuses the Excel file without elibrary.reports, and offers none when nothing was opened', function () {
    $this->actingAs($this->principal);

    Livewire::test(ElibraryReport::class)
        ->set('from', '2020-01-01')
        ->set('to', '2020-01-31')
        ->assertDontSee('Export to Excel')
        ->call('export')
        ->assertNoFileDownloaded();

    $page = Livewire::test(ElibraryReport::class)->set('from', '2026-11-01')->set('to', '2026-11-30');

    Gate::before(fn ($user, string $ability) => $ability === 'elibrary.reports' ? false : null);

    $page->call('export')->assertNoFileDownloaded()->assertDispatched('toast');
});
