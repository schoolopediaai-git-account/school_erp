<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\AcademicSession;
use App\Models\Exam;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\ExamPrintSheetService;
use App\Services\MonthlySheetService;
use App\Services\ToolsheetExportService;
use App\Services\UdiseReportService;
use App\Support\Access\SplitPages;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The exam reports that are files to take away (docs/reference/
 * sophia-exam-reports.md §1, §2): the UDISE list and counts (PDF or xlsx),
 * and the toolsheets teachers fill (xlsx). The route's `can:exams.reports`
 * guards both; a teacher is further held to the classes they teach.
 *
 * Parameters are read here and refused plainly - 422 for a malformed one,
 * 404 for something that is not there - and everything else is the services'.
 */
class ExamExportController extends Controller
{
    /** GET exams/reports/udise?exams[]=&class=&section=&students=&format= */
    public function udise(Request $request, UdiseReportService $udise): Response
    {
        $format = (string) $request->query('format', 'pdf');
        $students = (string) $request->query('students', 'active');
        abort_unless(in_array($format, ['pdf', 'xlsx'], true) && in_array($students, ['active', 'all'], true), 422);

        [$exams, $class, $section] = $this->criteria($request);

        try {
            $report = $udise->report($exams, $class, $section, $students);
        } catch (DomainRefusal) {
            abort(422);
        }

        return $format === 'xlsx'
            ? $udise->xlsx($report, UdiseReportService::fileStem($report).'.xlsx')
            : $udise->pdf($report)->printView(
                UdiseReportService::fileStem($report).'.pdf',
                fn () => $udise->xlsx($report, UdiseReportService::fileStem($report).'.xlsx'),
            );
    }

    /** GET exams/reports/toolsheet/{kind}?exams[]=&class=&section=&subject=&kind_id=&filled= */
    public function toolsheet(Request $request, string $kind, ToolsheetExportService $toolsheets): Response
    {
        abort_unless(in_array($kind, ToolsheetExportService::KINDS, true), 404);
        abort_unless(in_array((string) $request->query('filled', '0'), ['0', '1'], true), 422);

        [$exams, $class, $section] = $this->criteria($request);
        // A toolsheet is one exam's parts.
        abort_unless($exams->count() === 1, 422);

        $subject = $request->query('subject');
        abort_unless($subject === null || $subject === '' || ctype_digit((string) $subject), 422);

        $kindId = (string) $request->query('kind_id', '');
        abort_if($kind === 'domain' && ! ctype_digit($kindId), 422);

        try {
            $workbook = $toolsheets->workbook($kind, $exams->first(), $class, $section, [
                'subject' => $subject ? (int) $subject : null,
                'kind_id' => $kindId === '' ? null : (int) $kindId,
                'filled' => $request->query('filled') === '1',
            ]);
        } catch (DomainRefusal) {
            abort(422);
        }

        // Nothing to put on it: no such subject in the exam, or no graded subject of that kind.
        abort_if($workbook['worksheets'] === [], 404);

        // Shown first as a printable page; its Download Excel is this workbook.
        $data = $workbook + [
            'letterhead' => Letterhead::for(app(SchoolContext::class)->school()),
            'kind' => 'toolsheet',
            'title' => Str::replaceLast('.xlsx', '', $workbook['file']),
        ];
        if ($request->boolean('html') && app()->environment('testing')) {
            return response()->view('pdf.exam-sheets.print-sheet', $data);
        }

        return Pdf::loadView('pdf.exam-sheets.print-sheet', $data)
            ->setPaper('a4', 'landscape')
            ->printView(Str::replaceLast('.xlsx', '.pdf', $workbook['file']), fn () => $toolsheets->download($workbook));
    }

    /**
     * GET exams/reports/print/{kind}?exams[]=&class=&section=&students=&stream=&format=pdf|xlsx
     *   &subjects[]= (theory-practical) &part=&subject= (tabulation)
     *
     * The old ERP's year toolsheets, its Class 9 subject-wise sheet and its
     * Students Tabulation Report (ExamPrintSheetService), as a PDF to print or
     * an Excel file.
     */
    public function printSheet(Request $request, string $kind, ExamPrintSheetService $sheets, ToolsheetExportService $excel): Response
    {
        abort_unless(in_array($kind, ExamPrintSheetService::KINDS, true), 404);
        abort_unless(Gate::allows(SplitPages::examPrint($kind)), 403);

        $format = (string) $request->query('format', 'pdf');
        $students = (string) $request->query('students', 'active');
        abort_unless(in_array($format, ['pdf', 'xlsx'], true) && in_array($students, ['active', 'left', 'all'], true), 422);

        $subjects = $request->query('subjects', []);
        abort_unless(is_array($subjects) && collect($subjects)->every(fn ($id) => is_scalar($id) && ctype_digit((string) $id)), 422);

        foreach (['part', 'subject', 'stream'] as $key) {
            $value = (string) $request->query($key, '');
            abort_unless($value === '' || ctype_digit($value), 422);
        }

        [$exams, $class, $section] = $this->criteria($request);

        try {
            $workbook = $sheets->workbook($kind, $exams, $class, $section, [
                'students' => $students,
                'stream' => $request->integer('stream') ?: null,
                'subjects' => array_map('intval', array_values($subjects)),
                'part' => $request->integer('part'),
                'subject' => $request->integer('subject') ?: null,
            ]);
        } catch (DomainRefusal $e) {
            return response()->view('pdf.exam-sheets.refused', ['message' => $e->getMessage()], 422);
        }

        if ($format === 'xlsx') {
            return $excel->download($workbook);
        }

        $data = $workbook + [
            'letterhead' => Letterhead::for(app(SchoolContext::class)->school()),
            'kind' => $kind,
        ];

        // The HTML behind the PDF, so the tests can read it.
        if ($request->boolean('html') && app()->environment('testing')) {
            return response()->view('pdf.exam-sheets.print-sheet', $data);
        }

        return Pdf::loadView('pdf.exam-sheets.print-sheet', $data)
            ->setPaper('a4', $kind === 'theory-practical' ? 'portrait' : 'landscape')
            ->printView(Str::replaceLast('.xlsx', '.pdf', $workbook['file']), fn () => $excel->download($workbook));
    }

    /**
     * GET exams/reports/monthly/{kind}?class=&section=&stream=&month=YYYY-MM&picked[]=&format=pdf|xlsx
     *
     * The monthly academic and activity sheets (MonthlySheetService) of the
     * session in view, as a framed sheet to print or an Excel file.
     */
    public function monthly(Request $request, string $kind, MonthlySheetService $sheets, ToolsheetExportService $excel): Response
    {
        abort_unless(in_array($kind, MonthlySheetService::KINDS, true), 404);
        abort_unless(Gate::allows(SplitPages::examPage($kind)), 403);

        $format = (string) $request->query('format', 'pdf');
        abort_unless(in_array($format, ['pdf', 'xlsx'], true), 422);

        $picked = $request->query('picked', []);
        abort_unless(is_array($picked) && collect($picked)->every(fn ($id) => is_scalar($id) && ctype_digit((string) $id)), 422);

        foreach (['class', 'section', 'stream'] as $key) {
            $value = (string) $request->query($key, '');
            abort_unless($value === '' || ctype_digit($value), 422);
        }

        $month = (string) $request->query('month', '');
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 422);

        $class = SchoolClass::query()->find($request->integer('class'));
        abort_unless($class !== null, 404);

        $section = $request->integer('section') > 0 ? Section::query()->find($request->integer('section')) : null;
        abort_if($request->integer('section') > 0 && $section === null, 404);

        $context = app(SchoolContext::class);
        $session = AcademicSession::query()->find($context->sessionId());
        abort_unless($session !== null, 404);

        abort_unless(app(TeachingScope::class)->allowsSection($request->user(), (int) $class->id, $section?->id, (int) $session->id), 403);

        try {
            $workbook = $sheets->workbook($kind, $session, $class, $section, $month, [
                'stream' => $request->integer('stream') ?: null,
                'picked' => array_map('intval', array_values($picked)),
            ]);
        } catch (DomainRefusal $e) {
            return response()->view('pdf.exam-sheets.refused', ['message' => $e->getMessage()], 422);
        }

        if ($format === 'xlsx') {
            return $excel->download($workbook);
        }

        $data = $workbook + [
            'letterhead' => Letterhead::for($context->school()),
            'kind' => $kind,
        ];

        // The HTML behind the PDF, so the tests can read it.
        if ($request->boolean('html') && app()->environment('testing')) {
            return response()->view('pdf.exam-sheets.print-sheet', $data);
        }

        return Pdf::loadView('pdf.exam-sheets.print-sheet', $data)
            ->setPaper('a4', 'landscape')
            ->printView(Str::replaceLast('.xlsx', '.pdf', $workbook['file']), fn () => $excel->download($workbook));
    }

    /**
     * The exams (one session, in the order asked), the class, and the section
     * (null: the whole class) - each of this school through the models'
     * scopes, so another school's id is a 404.
     *
     * @return array{0: Collection<int, Exam>, 1: SchoolClass, 2: ?Section}
     */
    private function criteria(Request $request): array
    {
        $ids = $request->query('exams');
        abort_unless(is_array($ids) && $ids !== [] && count($ids) <= 12, 422);
        abort_unless(collect($ids)->every(fn ($id) => is_scalar($id) && ctype_digit((string) $id)), 422);

        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->values();
        $found = Exam::query()->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($found->count() === $ids->count(), 404);

        $exams = $ids->map(fn (int $id) => $found[$id]);
        abort_unless($exams->pluck('academic_session_id')->unique()->count() === 1, 422);

        $classId = (string) $request->query('class', '');
        $sectionId = (string) $request->query('section', '0');
        abort_unless(ctype_digit($classId) && ctype_digit($sectionId), 422);

        $class = SchoolClass::query()->find((int) $classId);
        abort_unless($class !== null, 404);

        $section = (int) $sectionId === 0 ? null : Section::query()->find((int) $sectionId);
        abort_if((int) $sectionId !== 0 && $section === null, 404);

        abort_unless(app(TeachingScope::class)->allowsSection($request->user(), (int) $class->id, $section?->id, (int) $exams->first()->academic_session_id), 403);

        return [$exams, $class, $section];
    }
}
