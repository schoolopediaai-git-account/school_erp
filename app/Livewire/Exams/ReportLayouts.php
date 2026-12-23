<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ReportLayout;
use App\Models\SchoolClass;
use App\Services\ExamService;
use App\Services\ReportLayoutService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutFields;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Examination → Exam reports → Report layouts (owner, 2026-09-30): the
 * school's own report card, uploaded as it is printed, with each value
 * dragged to its place on it - a layout for a range of classes.
 *
 * Two views on one page: the list of layouts, and one layout open in the
 * designer. The designer's boxes live in the browser (resources/js/
 * layout-designer.js) and come back here whole on Save; every rule - what a
 * field may be, where a class belongs, how a page is stored - is
 * ReportLayoutService's (ADR-002). This screen only shows and forwards.
 */
class ReportLayouts extends Component
{
    use InteractsWithToasts, WithFileUploads;

    public const EDIT = 'exams.reports:edit';

    /** The layout open in the designer; null shows the list. */
    #[Url(as: 'layout')]
    public ?int $layoutId = null;

    // ---- the details form (new, edit, or a sample being installed) ----

    public bool $formOpen = false;

    /** The layout whose details are being changed; null is a new one. */
    public ?int $formId = null;

    /** A key of samples() being installed; the form then asks only for classes. */
    public ?string $formSample = null;

    /**
     * `from` and `to`: the class range, the main way to say which classes
     * print a layout (owner, 2026-09-30: "konsa class se konsa class tak").
     * The ticks below are the fine-tune; the two stay in step both ways.
     *
     * @var array{name: string, paper: string, orientation: string, class_ids: list<int|string>, print_background: bool, letterhead_mm: string, print_letterhead: bool, from: int|string|null, to: int|string|null}
     */
    public array $form = [];

    public ?int $confirmingDelete = null;

    // ---- pages: files the browser hands over (a PDF arrives as one PNG a page) ----

    /** @var array<int, mixed> */
    public array $pageUploads = [];

    // ---- test print ----

    public ?int $testClassId = null;

    public ?int $testSectionId = null;

    public ?int $testStudentId = null;

    /** @var list<int> exam slots 1..3, in order */
    public array $testExamIds = [];

    /** @var array<int, Collection<int, Enrollment>> this request's lookups */
    private array $enrolledMemo = [];

    /** @var ?list<int> */
    private ?array $classOrderMemo = null;

    public function mount(): void
    {
        abort_unless(Gate::allows(self::EDIT), 403);
        $this->resetForm();

        if ($this->layoutId !== null && ! $this->layout()) {
            $this->layoutId = null;
        }

        $this->settleTest(pickLoneSection: true);
    }

    // ================================================================ list

    public function newLayout(): void
    {
        $this->resetForm();
        $this->formOpen = true;
    }

    public function editDetails(int $id): void
    {
        $layout = ReportLayout::with('classes')->find($id);

        if (! $layout) {
            return;
        }

        $this->resetErrorBag();
        $this->formId = $layout->id;
        $this->formSample = null;
        $this->form = [
            'name' => (string) $layout->name,
            'paper' => (string) $layout->paper,
            'orientation' => (string) $layout->orientation,
            'class_ids' => $layout->classes->pluck('id')->map(fn ($id) => (string) $id)->all(),
            'print_background' => (bool) $layout->print_background,
            'letterhead_mm' => rtrim(rtrim(number_format($layout->letterheadRoomMm(), 1, '.', ''), '0'), '.'),
            'print_letterhead' => (bool) $layout->print_letterhead,
            'from' => null,
            'to' => null,
        ];
        $this->rangeFromTicks();
        $this->formOpen = true;
    }

    /** A sample: its suggested classes ticked (those this school has), then installed. */
    public function startSample(string $key): void
    {
        $sample = $this->service()->samples()[$key] ?? null;

        if (! $sample) {
            return;
        }

        $this->resetForm();
        $this->formSample = $key;
        $this->form['name'] = (string) $sample['name'];
        $this->form['class_ids'] = collect((array) ($sample['class_ids'] ?? []))->map(fn ($id) => (string) $id)->all();
        $this->rangeFromTicks();
        $this->formOpen = true;
    }

    public function cancelForm(): void
    {
        $this->resetForm();
    }

    /** From / To picked: every class between them is ticked. A tick changed: the range follows, if it is one. */
    public function updatedForm(mixed $value, string $key): void
    {
        if ($key === 'from' || $key === 'to') {
            $this->ticksFromRange($key);
        } elseif (str_starts_with($key, 'class_ids')) {
            $this->rangeFromTicks();
        }
    }

    #[Can(self::EDIT)]
    public function saveDetails(): void
    {
        $this->resetErrorBag();
        $data = [
            'name' => trim((string) ($this->form['name'] ?? '')),
            'paper' => (string) ($this->form['paper'] ?? ''),
            'orientation' => (string) ($this->form['orientation'] ?? ''),
            'class_ids' => collect($this->form['class_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values()->all(),
            'print_background' => (bool) ($this->form['print_background'] ?? false),
            'letterhead_mm' => trim((string) ($this->form['letterhead_mm'] ?? '')),
            'print_letterhead' => (bool) ($this->form['print_letterhead'] ?? true),
        ];

        // One instance throughout: it remembers which classes it moved.
        $service = $this->service();

        try {
            if ($this->formSample !== null) {
                $layout = $service->installSample($this->formSample, $data['class_ids'], auth()->user());
                $message = __('“:name” is in, with its values placed. Upload your own card’s pages over its sample pages when you have them.', ['name' => $layout->name]);
            } elseif ($this->formId !== null) {
                $layout = ReportLayout::findOrFail($this->formId);
                $layout = $service->update($layout, $data, auth()->user());
                $message = __('Saved.');
            } else {
                $layout = $service->create($data, auth()->user());
                $message = __('Layout made. Add its pages — a picture or a PDF of the card as it is printed.');
            }
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError('form.'.$e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return;
        }

        $opening = $this->formId === null;
        $this->resetForm();
        $this->toast($message);

        // Ticking a class another layout had moves it here - say which.
        foreach ($service->moved as $m) {
            $this->toastInfo(__(':class moved here from “:from”.', ['class' => $m['class'], 'from' => $m['from']]));
        }

        // A new one opens straight in the designer - its pages come next.
        if ($opening) {
            $this->open($layout->id);
        } else {
            $this->reloadDesigner();
        }
    }

    #[Can(self::EDIT)]
    public function delete(): void
    {
        $layout = $this->confirmingDelete ? ReportLayout::find($this->confirmingDelete) : null;
        $this->confirmingDelete = null;

        if (! $layout) {
            return;
        }

        try {
            $this->service()->delete($layout);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        if ($this->layoutId === $layout->id) {
            $this->layoutId = null;
        }

        $this->toast(__('“:name” removed. Its classes have no layout until one is given them.', ['name' => $layout->name]));
    }

    // ============================================================ designer

    public function open(int $id): void
    {
        $this->layoutId = ReportLayout::query()->whereKey($id)->exists() ? $id : null;
        $this->reset(['testClassId', 'testSectionId', 'testStudentId']);
        $this->settleTest(pickLoneSection: true);
        $this->reloadDesigner();
    }

    /** The layout open, at its test print. */
    public function openTest(int $id): void
    {
        $this->open($id);
        $this->js("setTimeout(() => document.getElementById('test-print')?.scrollIntoView({ block: 'start' }), 60)");
    }

    public function close(): void
    {
        $this->layoutId = null;
    }

    /**
     * The designer's whole field list. Answers with what was stored (the
     * service may tidy a figure), or the reason it was refused - the designer
     * is an island the page does not redraw, so it shows the reason itself.
     *
     * @param  array<int, mixed>  $fields
     * @return array{fields?: list<array<string, mixed>>, error?: string}
     */
    #[Can(self::EDIT)]
    public function saveFields(array $fields): array
    {
        $layout = $this->layout();
        $this->resetErrorBag('fields');

        if (! $layout) {
            return ['error' => __('This layout is not there any more. Go back to the list.')];
        }

        try {
            $layout = $this->service()->saveFields($layout, array_values($fields), auth()->user());
        } catch (DomainRefusal $e) {
            $this->addError('fields', $e->getMessage());

            return ['error' => $e->getMessage()];
        }

        $this->toast(__('Layout saved. Test print a card to check it on the paper.'));

        return ['fields' => array_values((array) $layout->fields)];
    }

    /**
     * The files the browser uploaded into pageUploads: added after the last
     * page, or one of them put in place of page $replace.
     */
    #[Can(self::EDIT)]
    public function addPages(?int $replace = null): ?string
    {
        $layout = $this->layout();
        $files = array_values(array_filter($this->pageUploads));
        $this->pageUploads = [];

        if (! $layout || $files === []) {
            return null;
        }

        $this->resetErrorBag('pageUploads');

        try {
            if ($replace !== null) {
                $layout = $this->service()->replacePage($layout, $replace, $files[0], auth()->user());
            } else {
                foreach ($files as $file) {
                    $layout = $this->service()->addPage($layout, $file, auth()->user());
                }
            }
        } catch (DomainRefusal $e) {
            // A PDF's pages go one by one: those before the refusal are in.
            $this->addError('pageUploads', $e->getMessage());
            $this->reloadDesigner();

            return $e->getMessage();
        }

        $this->toast($replace !== null
            ? __('Page :n replaced. The values stay where they were.', ['n' => $replace + 1])
            : trans_choice('{1}Page added.|[2,*]:count pages added.', count($files), ['count' => count($files)]));
        $this->reloadDesigner();

        return null;
    }

    #[Can(self::EDIT)]
    public function removePage(int $index): void
    {
        $this->pageAction(fn (ReportLayout $l) => $this->service()->removePage($l, $index, auth()->user()), __('Page removed, with the values on it.'));
    }

    #[Can(self::EDIT)]
    public function movePage(int $index, int $to): void
    {
        $this->pageAction(fn (ReportLayout $l) => $this->service()->movePage($l, $index, $to, auth()->user()), __('Pages reordered.'));
    }

    // ========================================================== test print

    public function updatedTestClassId(): void
    {
        $this->reset(['testSectionId', 'testStudentId']);
        $this->settleTest();
    }

    public function updatedTestSectionId(): void
    {
        $this->testStudentId = null;
        $this->settleTest();
    }

    /** Exam slot $slot (0-based) set to an exam, or cleared - later slots move up. */
    public function setTestExam(int $slot, mixed $id): void
    {
        $ids = $this->testExamIds;

        if (is_numeric($id) && (int) $id > 0) {
            $ids[$slot] = (int) $id;
            ksort($ids);
        } else {
            unset($ids[$slot]);
        }

        $this->testExamIds = array_slice(array_values(array_unique($ids)), 0, 3);
        $this->settleTest();
    }

    // ============================================================== render

    #[Layout('components.layouts.app')]
    public function render()
    {
        $layout = $this->layout();
        $layouts = $this->service()->layouts();
        $classes = SchoolClass::query()->ordered()->get(['id', 'name', 'code']);

        // class id => the layout it is in, for the form's "in …" note.
        $classLayout = [];

        foreach ($layouts as $l) {
            foreach ($l->classes as $c) {
                $classLayout[$c->id] = $l;
            }
        }

        $order = $classes->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->classOrderMemo = $order;
        $names = $classes->pluck('name', 'id');

        // "Class I – Class V" when a layout's classes run one after the next.
        $rangeLabel = function (Collection $of) use ($order, $names): ?string {
            $range = self::rangeOf($of->pluck('id')->map(fn ($id) => (int) $id)->all(), $order);

            return match (true) {
                $range === null => null,
                $range[0] === $range[1] => (string) $names[$range[0]],
                default => $names[$range[0]].' – '.$names[$range[1]],
            };
        };

        $ticked = collect($this->form['class_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->values()->all();
        $moving = $this->formOpen && $ticked !== []
            ? $this->service()->classesElsewhere($ticked, $this->formId ? ReportLayout::find($this->formId) : null)
            : [];
        $fromIndex = array_search((int) ($this->form['from'] ?? 0), $order, true);

        return view('livewire.exams.report-layouts', [
            'layout' => $layout,
            'rangeLabel' => $rangeLabel,
            'moving' => $moving,
            'classOptions' => $names->all(),
            // To is never before From.
            'toOptions' => $fromIndex === false ? $names->all() : $classes->slice($fromIndex)->pluck('name', 'id')->all(),
            'layouts' => $layouts,
            'classes' => $classes,
            'classLayout' => $classLayout,
            'samples' => $this->service()->samples(),
            'papers' => collect(ReportLayout::PAPERS)->mapWithKeys(fn ($p) => [$p => match ($p) {
                'A3' => __('A3 — 297 × 420 mm'),
                'LETTER' => __('Letter — 216 × 279 mm'),
                default => __('A4 — 210 × 297 mm'),
            }])->all(),
            'orientations' => ['portrait' => __('Portrait — standing'), 'landscape' => __('Landscape — lying')],
            // The letterhead uploaded on Settings → School details, for the room at the top.
            'hasLetterhead' => (bool) app(SchoolContext::class)->school()?->hasPrintHeader(),
            'designer' => $layout ? $this->designerState($layout) : null,
            'test' => $layout ? $this->testState($layout) : null,
        ])->title($layout ? $layout->name.' · '.__('Report layouts') : __('Report layouts'));
    }

    /**
     * What the designer starts from: the paper in mm, the pages, the fields,
     * and the palette - the catalogue with its labels, so the browser never
     * holds a list of its own.
     *
     * @return array<string, mixed>
     */
    public function designerState(ReportLayout $layout): array
    {
        [$w, $h] = $layout->paperMm();

        return [
            'id' => $layout->id,
            'paper' => ['w' => (float) $w, 'h' => (float) $h],
            'pages' => collect((array) $layout->pages)->values()->map(fn ($p, $i) => [
                // The path changes when a page is replaced, so the picture is fetched afresh.
                'url' => route('exams.report.layouts.page', ['layout' => $layout->id, 'page' => $i]).'?v='.substr(md5((string) ($p['path'] ?? '')), 0, 8),
                'width_px' => (int) ($p['width_px'] ?? 0),
                'height_px' => (int) ($p['height_px'] ?? 0),
            ])->all(),
            'fields' => array_values((array) $layout->fields),
            'letterhead_mm' => $layout->letterheadRoomMm(),
        ];
    }

    /** @return array<string, mixed> the palette and the words the designer shows */
    public static function palette(): array
    {
        $catalogue = LayoutFields::all();

        return [
            'fields' => collect($catalogue)->map(fn (array $f, string $key) => $f + [
                // A date field carries a format option (LayoutFields' docblock).
                'date' => in_array($key, ReportLayoutService::DATE_KEYS, true),
                'category' => $key === 'exam.category',
                // Number fields take a decimals option; percentages a % sign too.
                'number' => in_array($key, LayoutFields::NUMBER_KEYS, true),
                'percent' => in_array($key, LayoutFields::PERCENT_KEYS, true),
                // Tables that can open each subject's parts out into rows.
                'partRows' => in_array($key, ['exam.marks', LayoutFields::CUSTOM], true),
                'custom' => $key === LayoutFields::CUSTOM,
            ])->all(),
            'groups' => LayoutFields::groups(),
            'columns' => [
                'subject' => __('Subject'),
                'parts' => __('Every part'),
                'part:1' => __('Part 1'),
                'part:2' => __('Part 2'),
                'part:3' => __('Part 3'),
                'part:4' => __('Part 4'),
                'part:5' => __('Part 5'),
                'total' => __('Total'),
                'max' => __('Out of'),
                'grade' => __('Grade'),
                'theory' => __('Theory'),
                'practical' => __('Practical'),
                'theory_max' => __('Theory M.M'),
                'practical_max' => __('Practical M.M'),
                'percent' => __('Percentage'),
                'part_max:1' => __('Part 1 M.M'),
                'part_max:2' => __('Part 2 M.M'),
                'part_max:3' => __('Part 3 M.M'),
                'part_max:4' => __('Part 4 M.M'),
                'part_max:5' => __('Part 5 M.M'),
            ],
            // "Your own table": where a column's value comes from, and which value.
            'sources' => [
                'subject' => __('Subject name'),
                '1' => __('Exam 1'),
                '2' => __('Exam 2'),
                '3' => __('Exam 3'),
                'all' => __('All exams added'),
            ],
            'values' => [
                'part:1' => __('Part 1 marks'),
                'part:2' => __('Part 2 marks'),
                'part:3' => __('Part 3 marks'),
                'part:4' => __('Part 4 marks'),
                'part:5' => __('Part 5 marks'),
                'part_max:1' => __('Part 1 M.M'),
                'part_max:2' => __('Part 2 M.M'),
                'part_max:3' => __('Part 3 M.M'),
                'part_max:4' => __('Part 4 M.M'),
                'part_max:5' => __('Part 5 M.M'),
                'total' => __('Total'),
                'max' => __('Out of'),
                'grade' => __('Grade'),
                'percent' => __('Percentage'),
                'theory' => __('Theory'),
                'theory_max' => __('Theory M.M'),
                'practical' => __('Practical'),
                'practical_max' => __('Practical M.M'),
            ],
            'slotValues' => LayoutFields::CUSTOM_SLOT_VALUES,
            'allValues' => LayoutFields::CUSTOM_ALL_VALUES,
            'maxColumns' => LayoutFields::CUSTOM_MAX_COLUMNS,
            // '' is "as entered".
            'decimals' => ['' => __('As entered'), '0' => __('0 — 95'), '1' => __('1 — 95.4'), '2' => __('2 — 95.45')],
            'empties' => ['-' => __('A dash ( - )'), '' => __('Nothing')],
            // Subject categories are the school's list (Settings → Lists), never ours.
            'categories' => app(LookupCatalogue::class)->options('subject_kind'),
            'formats' => ['d-m-Y' => '30-09-2026', 'd/m/Y' => '30/09/2026', 'long' => __('30th September, 2026')],
        ];
    }

    // ------------------------------------------------------------ internal

    /** @return list<int> the school's classes, in its order */
    private function classOrder(): array
    {
        return $this->classOrderMemo ??= SchoolClass::query()->ordered()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Tick From to To. Only From picked: that class alone, until To is. To
     * before From cannot be: the other end moves to meet the one just picked.
     */
    private function ticksFromRange(string $picked): void
    {
        $order = $this->classOrder();
        $from = array_search((int) ($this->form['from'] ?? 0), $order, true);
        $to = array_search((int) ($this->form['to'] ?? 0), $order, true);

        if ($from === false && $to === false) {
            $this->form['from'] = $this->form['to'] = null;
            $this->form['class_ids'] = [];

            return;
        }

        $from = $from === false ? $to : $from;
        $to = $to === false ? $from : $to;

        if ($to < $from) {
            $picked === 'from' ? $to = $from : $from = $to;
        }

        $this->form['from'] = (string) $order[$from];
        $this->form['to'] = (string) $order[$to];
        $this->form['class_ids'] = array_map('strval', array_slice($order, $from, $to - $from + 1));
    }

    /** The ticks as a range when they are one, one class after the next; else no range. */
    private function rangeFromTicks(): void
    {
        $range = self::rangeOf(collect($this->form['class_ids'] ?? [])->map(fn ($id) => (int) $id)->all(), $this->classOrder());
        $this->form['from'] = $range ? (string) $range[0] : null;
        $this->form['to'] = $range ? (string) $range[1] : null;
    }

    /**
     * [first id, last id] when the classes run one after the next in the
     * school's order, else null.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $order
     * @return ?array{0: int, 1: int}
     */
    public static function rangeOf(array $ids, array $order): ?array
    {
        $at = collect($ids)->map(fn ($id) => array_search($id, $order, true))->filter(fn ($i) => $i !== false)->unique()->sort()->values();

        if ($at->isEmpty() || $at->count() !== count(array_unique($ids)) || $at->last() - $at->first() !== $at->count() - 1) {
            return null;
        }

        return [$order[$at->first()], $order[$at->last()]];
    }

    private function service(): ReportLayoutService
    {
        return app(ReportLayoutService::class);
    }

    private function layout(): ?ReportLayout
    {
        return $this->layoutId ? ReportLayout::with('classes')->find($this->layoutId) : null;
    }

    private function resetForm(): void
    {
        $this->resetErrorBag();
        $this->formOpen = false;
        $this->formId = null;
        $this->formSample = null;
        $this->form = ['name' => '', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => [], 'print_background' => false, 'letterhead_mm' => '0', 'print_letterhead' => true, 'from' => null, 'to' => null];
    }

    /** The designer is an island the page does not redraw: tell it what changed. */
    private function reloadDesigner(): void
    {
        $layout = $this->layout();

        if ($layout) {
            $this->dispatch('layout-reloaded', state: $this->designerState($layout));
        }
    }

    private function pageAction(callable $action, string $message): void
    {
        $layout = $this->layout();

        if (! $layout) {
            return;
        }

        try {
            $action($layout);
        } catch (DomainRefusal $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($message);
        $this->reloadDesigner();
    }

    /** Keep the test print's choices to what the layout's classes have. */
    private function settleTest(bool $pickLoneSection = false): void
    {
        $layout = $this->layout();

        if (! $layout) {
            return;
        }

        $classIds = $layout->classes->pluck('id')->all();

        if ($this->testClassId !== null && ! in_array($this->testClassId, $classIds, true)) {
            $this->reset(['testClassId', 'testSectionId', 'testStudentId']);
        }

        if ($this->testClassId === null && count($classIds) === 1) {
            $this->testClassId = (int) $classIds[0];
        }

        $sections = $this->testSections();

        if ($this->testSectionId !== null && ! array_key_exists($this->testSectionId, $sections)) {
            $this->testSectionId = null;
        }

        // A lone section is picked for the office only when the layout opens -
        // never after the user changes the class: a new class starts with none.
        if ($pickLoneSection && $this->testSectionId === null && count($sections) === 1) {
            $this->testSectionId = (int) array_key_first($sections);
        }

        if ($this->testStudentId !== null && ! array_key_exists($this->testStudentId, $this->testStudents())) {
            $this->testStudentId = null;
        }

        $sitting = array_keys($this->testExams());
        $this->testExamIds = array_values(array_filter($this->testExamIds, fn ($id) => in_array($id, $sitting, true)));
    }

    /** @return array<string, mixed> */
    private function testState(ReportLayout $layout): array
    {
        $ready = $this->testClassId && $this->testSectionId !== null && $this->testStudentId && $this->testExamIds !== [];

        return [
            'classes' => array_intersect_key(app(ClassSectionOptions::class)->classes(), array_flip($layout->classes->pluck('id')->all())),
            'sections' => $this->testSections(),
            'students' => $this->testStudents(),
            'exams' => $this->testExams(),
            'link' => $ready ? route('exams.reports.card', [
                'exams' => $this->testExamIds,
                'class' => $this->testClassId,
                'section' => (int) $this->testSectionId,
                'student' => $this->testStudentId,
                'students' => 'all',
                'background' => 1,
                'letterhead' => 1,
                'guides' => 1,
            ]) : null,
        ];
    }

    /** @return array<int, string> 0: a class not split into sections */
    private function testSections(): array
    {
        if (! $this->testClassId) {
            return [];
        }

        // Only the sections this class runs (pivot is_active) that have students.
        $sections = collect(app(ClassSectionOptions::class)->sections($this->testClassId))
            ->only($this->enrolled()->pluck('section_id')->filter()->map(fn ($id) => (int) $id)->unique()->all());

        if ($sections->isEmpty()) {
            return $this->enrolled()->isEmpty() ? [] : [0 => __('Whole class')];
        }

        return $sections->all();
    }

    /** @return array<int, string> student id => "roll · name" */
    private function testStudents(): array
    {
        if (! $this->testClassId || $this->testSectionId === null) {
            return [];
        }

        return $this->enrolled()
            ->when($this->testSectionId, fn (Collection $rows) => $rows->where('section_id', $this->testSectionId))
            ->sortBy(fn (Enrollment $e) => [(int) $e->roll_no, $e->student?->fullName()])
            ->mapWithKeys(fn (Enrollment $e) => [(int) $e->student_id => trim(($e->roll_no ? $e->roll_no.' · ' : '').$e->student?->fullName())])
            ->all();
    }

    /** @return Collection<int, Enrollment> the test class's students this session */
    private function enrolled(): Collection
    {
        return $this->enrolledMemo[(int) $this->testClassId] ??= Enrollment::query()
            ->with('student')
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('school_class_id', $this->testClassId)
            ->whereIn('status', ['ACTIVE', 'LEFT'])
            ->get();
    }

    /** @return array<int, string> the session's exams the test class sits */
    private function testExams(): array
    {
        if (! $this->testClassId) {
            return [];
        }

        return app(ExamService::class)->exams()
            // A test typed in another exam's part ("All" -> PT) is not listed on its own.
            ->filter(fn (Exam $e) => $e->classes->contains('id', $this->testClassId) && ! app(ExamService::class)->isTypedElsewhere($e, (int) $this->testClassId))
            ->mapWithKeys(fn (Exam $e) => [$e->id => $e->name])
            ->all();
    }
}
