<?php

namespace App\Http\Controllers;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ReportLayout;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\ExamSheetService;
use App\Services\ReportLayoutPrinter;
use App\Services\ReportLayoutService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutPreviewData;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Report cards printed from the layout set for the class (Report layouts,
 * owner 2026-09-30): one student's card, or a section's or class's one after
 * another. Every figure comes from ExamSheetService::sheet();
 * ReportLayoutPrinter puts each where the layout says.
 *
 * The routes' `can:exams.reports` guards both actions; a teacher with that
 * ability still prints only the class-sections they teach.
 */
class ExamCardController extends Controller
{
    /**
     * More cards than this in one PDF is past a web request: a section of 60,
     * two pages each, took 9-13 s on the dev machine (dompdf is ~75-100 ms a
     * page). A bigger print is asked for section by section.
     */
    public static int $maxCards = 100;

    public function show(Request $request, ExamSheetService $engine, ReportLayoutService $layouts, ReportLayoutPrinter $printer): Response
    {
        [$exams, $class, $section] = $this->criteria($request);
        abort_unless(app(TeachingScope::class)->allowsSection($request->user(), $class->id, $section?->id, $exams->first()->academic_session_id), 403);

        $layout = $layouts->layoutFor($class);
        // No layout, or one with no pages yet: the standard card, as the old ERP printed it.
        $standard = ! $layout || (array) $layout->pages === [];

        if ($standard) {
            $layout = $layouts->standardFor($class);
        }

        if (! $layout) {
            $this->refuse(422, __(':class has no report layout yet — set one on Exam reports → Report layouts.', ['class' => $class->name]));
        }

        $options = ['students' => $this->choice($request, 'students', ExamSheetService::STUDENTS, 'active', __('Students is active, left or all.'))];

        if ($request->integer('stream') > 0) {
            $options['stream'] = $request->integer('stream');
        }

        $print = [
            'result_date' => $this->date($request, 'result_date', now()->format('d-m-Y')),
            'reopen_date' => $this->date($request, 'reopen_date', null),
            // The standard card has no printed stock to fill: its picture always prints.
            'background' => ($request->has('background') ? $this->flag($request, 'background') : (bool) $layout->print_background) || $standard,
            // The school's letterhead in the layout's room at the top, if it has one.
            'letterhead' => $request->has('letterhead') ? $this->flag($request, 'letterhead') : (bool) $layout->print_letterhead,
            'guides' => $request->has('guides') && $this->flag($request, 'guides'),
        ];

        $student = $request->integer('student') > 0 ? $request->integer('student') : null;

        try {
            $cards = [];

            foreach ($this->sheets($engine, $exams, $class, $section, $options, $student) as $sheet) {
                $cards = array_merge($cards, $printer->cards($layout, $sheet, $sheet['students'], $print));
            }
        } catch (DomainRefusal $e) {
            $this->refuse(422, $e->getMessage());
        }

        if ($cards === []) {
            $this->refuse(404, __('There are no students to print - check the class, section and which students to include.'));
        }

        if (count($cards) > self::$maxCards) {
            $this->refuse(422, __('That is :n report cards in one go - print :class section by section.', ['n' => count($cards), 'class' => $class->name]));
        }

        // The HTML behind the PDF, so the tests can read what it prints.
        if ($request->boolean('html') && app()->environment('testing')) {
            return response()->view('pdf.report-layout.card', $printer->viewData($layout, $cards, $print));
        }

        $who = count($cards) === 1 ? $cards[0]['name'] : $class->name.($section ? ' '.$section->name : '');

        return $printer->document($layout, $cards, $print)->printView(Str::slug('report card '.$who).'.pdf');
    }

    /**
     * A layout filled with a made-up student (LayoutPreviewData) - to see it
     * before any marks are in, or before any class is given to it. The
     * picture underneath unless `background=0`; the letterhead in its room
     * unless `letterhead=0`; `guides=1` outlines the boxes.
     */
    public function preview(Request $request, ReportLayout $layout, ReportLayoutPrinter $printer): Response
    {
        $this->authorizeLayouts();

        if ($layout->pages === [] || $layout->pages === null) {
            $this->refuse(422, __('The report layout ":name" has no pages yet — upload the card first.', ['name' => $layout->name]));
        }

        return $this->previewPdf($request, $layout->loadMissing('classes'), [], $printer, $layout->name);
    }

    /** A built-in sample, filled, before it is installed. */
    public function samplePreview(Request $request, string $sample, ReportLayoutService $layouts, ReportLayoutPrinter $printer): Response
    {
        $this->authorizeLayouts();

        $data = $layouts->samples()[$sample] ?? null;

        if ($data === null) {
            $this->refuse(404, __('That sample was not found.'));
        }

        // Not saved: its pages are read from the sample's own files.
        $layout = $layouts->sampleLayout($sample);

        return $this->previewPdf($request, $layout, (array) ($data['classes'] ?? []), $printer, (string) $data['name']);
    }

    /** @param list<string> $classCodes */
    private function previewPdf(Request $request, ReportLayout $layout, array $classCodes, ReportLayoutPrinter $printer, string $name): Response
    {
        [$sheet, $students] = LayoutPreviewData::for($layout, $classCodes);
        $print = [
            'background' => $request->has('background') ? $request->boolean('background') : true,
            'letterhead' => $request->has('letterhead') ? $request->boolean('letterhead') : (bool) ($layout->print_letterhead ?? true),
            'guides' => $request->boolean('guides'),
            'result_date' => now()->format('d-m-Y'),
            'reopen_date' => now()->addDays(10)->format('d-m-Y'),
        ];
        $cards = $printer->cards($layout, $sheet, $students, $print);

        if ($request->boolean('html') && app()->environment('testing')) {
            return response()->view('pdf.report-layout.card', $printer->viewData($layout, $cards, $print));
        }

        return $printer->document($layout, $cards, $print)->printView(Str::slug('preview '.$name).'.pdf');
    }

    /** A layout's page picture, for the designer. Private: never cached by a shared proxy. */
    public function page(ReportLayout $layout, string $page, ReportLayoutService $layouts): Response
    {
        $this->authorizeLayouts();

        try {
            $path = $layouts->pagePath($layout, (int) $page);
        } catch (DomainRefusal) {
            abort(404);
        }

        $disk = Storage::disk(ReportLayout::DISK);
        abort_unless($disk->exists($path), 404);

        return response($disk->get($path), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * The sheets to print from, section by section: a rank is the section's,
     * so one student's card is worked out over their whole section too.
     *
     * @param  Collection<int, Exam>  $exams
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    private function sheets(ExamSheetService $engine, Collection $exams, SchoolClass $class, ?Section $section, array $options, ?int $student): array
    {
        if ($section) {
            $sections = collect([$section]);
        } elseif ($student) {
            $sectionId = Enrollment::query()
                ->where('academic_session_id', $exams->first()->academic_session_id)
                ->where('school_class_id', $class->id)
                ->where('student_id', $student)
                ->value('section_id');
            $sections = $sectionId ? $class->sectionsIn((int) $exams->first()->academic_session_id)->whereKey($sectionId)->get() : collect([null]);
        } else {
            $sections = $class->sectionsIn((int) $exams->first()->academic_session_id)->get();
            $sections = $sections->isEmpty() ? collect([null]) : $sections;
        }

        $out = [];

        foreach ($sections as $s) {
            $sheet = $engine->sheet($exams, $class, $s, $options);

            if ($student) {
                $sheet['students'] = array_values(array_filter($sheet['students'], fn (array $st) => (int) $st['student']->id === $student));
            }

            if ($sheet['students'] !== []) {
                $out[] = $sheet;
            }
        }

        return $out;
    }

    /**
     * The exams (in the order asked for - slot 1, 2, 3), the class and the
     * section, each checked: the school's own, one session - the one being
     * viewed - and the class sitting every exam.
     *
     * @return array{0: Collection<int, Exam>, 1: SchoolClass, 2: ?Section}
     */
    private function criteria(Request $request): array
    {
        $ids = collect((array) $request->query('exams', []))
            ->map(fn ($id) => is_numeric($id) ? (int) $id : 0)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $this->refuse(422, __('Pick an exam for the report card.'));
        }

        if ($ids->count() > 3) {
            $this->refuse(422, __('A report card prints at most three exams.'));
        }

        $found = Exam::query()->whereIn('id', $ids)->get()->keyBy('id');

        if ($found->count() !== $ids->count()) {
            $this->refuse(404, __('That exam was not found.'));
        }

        $exams = $ids->map(fn (int $id) => $found->get($id))->values();
        $sessionId = app(SchoolContext::class)->sessionId();

        foreach ($exams as $exam) {
            if ($exam->academic_session_id !== $exams->first()->academic_session_id
                || ($sessionId !== null && (int) $exam->academic_session_id !== (int) $sessionId)) {
                $this->refuse(422, __(':exam is not an exam of the session you are viewing.', ['exam' => $exam->name]));
            }
        }

        $class = $request->integer('class') > 0 ? SchoolClass::query()->find($request->integer('class')) : null;

        if (! $class) {
            $this->refuse(404, __('That class was not found.'));
        }

        foreach ($exams as $exam) {
            if (! $exam->classes()->whereKey($class->id)->exists()) {
                $this->refuse(422, __(':class does not sit :exam.', ['class' => $class->name, 'exam' => $exam->name]));
            }
        }

        $section = null;

        if ($request->integer('section') > 0) {
            $section = $class->sectionsIn((int) $exams->first()->academic_session_id)->whereKey($request->integer('section'))->first();

            if (! $section) {
                $this->refuse(404, __('That section is not a section of :class.', ['class' => $class->name]));
            }
        }

        return [$exams, $class, $section];
    }

    /** @param list<string> $allowed */
    private function choice(Request $request, string $key, array $allowed, string $default, string $message): string
    {
        $value = (string) $request->query($key, $default);

        if (! in_array($value, $allowed, true)) {
            $this->refuse(422, $message);
        }

        return $value;
    }

    private function flag(Request $request, string $key): bool
    {
        return $this->choice($request, $key, ['0', '1'], '0', __(':key is 0 or 1.', ['key' => $key])) === '1';
    }

    /** A dd-mm-yyyy date as typed, or the default when none is given. */
    private function date(Request $request, string $field, ?string $default): ?string
    {
        $raw = trim((string) $request->query($field, ''));

        if ($raw === '') {
            return $default;
        }

        if (! preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $raw, $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            $this->refuse(422, __('A date on the card is dd-mm-yyyy, like 30-09-2026.'));
        }

        return $raw;
    }

    /** A plain page with the reason, never a stack trace. */
    private function refuse(int $status, string $message): never
    {
        throw new HttpResponseException(response()->view('pdf.report-layout.refused', ['message' => $message], $status));
    }

    /**
     * Report layouts (its Edit) and Report cards both show a layout's pages
     * and previews - each its own tick since 2026-12-12 (SplitPages).
     */
    private function authorizeLayouts(): void
    {
        abort_unless(Gate::any(['exams.reports:edit', 'exams.report.cards']), 403);
    }
}
