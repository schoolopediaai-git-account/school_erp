<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\GradeScale;
use App\Models\SchoolClass;
use App\Models\StudentSubject;
use App\Models\Subject;
use App\Models\SubjectTeacher;
use App\Services\AcademicStructureService;
use App\Services\GradeScaleService;
use App\Services\LookupService;
use App\Services\StudentSubjectService;
use App\Support\Context\SchoolContext;
use App\Support\Exams\ResultTypes;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Subject master: what the school teaches, how each subject is examined,
 * whether its result is a Number or a Grade and the grade scale it is graded
 * on (simple-grades-plan.md), what it takes to pass, where it shows, and which
 * classes run it.
 *
 * **No marks distribution.** What theory, practical and internal are each
 * marked out of is decided when an exam is set up (M11-02). The pass mark stays
 * here as a percentage, because the "out of" lives with the exam.
 *
 * **Result as** and **Grade scale** belong to the admin and the principal (the
 * `subjects.result` ability, which the Permissions page can hand to others).
 * Everybody who can open Subjects sees it; only they can change it - on the
 * list, where a whole board's subjects are set in one pass, or in the form.
 */
class SubjectMaster extends Component
{
    use InteractsWithToasts;

    /** @var array<string, mixed> */
    public array $form = [];

    public ?int $editing = null;

    public bool $showForm = false;

    public ?int $confirmingDelete = null;

    /** Asking before a change between normal and optional reaches its classes. */
    #[Locked]
    public bool $confirmingType = false;

    /**
     * The "Add a category" shortcut beside Subject category: a new one (a subject_kind), made without
     * leaving the subject being written. Needs Settings -> Lists as well.
     */
    public bool $addingKind = false;

    /** @var array{name: string, maps_to: string} */
    public array $kindForm = ['name' => '', 'maps_to' => ''];

    /**
     * The subject whose class list is open, in the URL so a link reopens it.
     *
     * Named for the id it holds, not "selected": render() passes the model
     * itself to the view, and a public property of the same name wins over
     * view data - which made the template read an int as a model.
     */
    #[Url(as: 'subject')]
    public ?int $subjectId = null;

    /** The subject whose teachers are open in the popup. */
    public ?int $teachersId = null;

    /** @var list<int|string> staff ids ticked in it: who enters the subject's marks. */
    public array $markStaff = [];

    /** List filter: all, the board's subjects, or the school's own. */
    #[Url(as: 'show')]
    public string $filter = 'all';

    /** An "Examined as" code of the school's list; '' for every one. */
    #[Url(as: 'examined', except: '')]
    public string $examined = '';

    /** normal | optional; '' for both. */
    #[Url(as: 'type', except: '')]
    public string $subjectType = '';

    /** A result type code (Number / Grade, from the list); '' for both. */
    #[Url(as: 'result', except: '')]
    public string $resultFilter = '';

    /** Find a subject by its name, short name or code. In the URL, like the filter. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    /**
     * Bumped on every assignment change so Livewire re-keys the rows.
     *
     * A refused toggle leaves the server state unchanged, so nothing in the
     * diff changes and the checkbox keeps showing the opposite of the database.
     */
    public int $revision = 0;

    /**
     * A section untick waiting on the confirm box, because that section already
     * has marks, periods, teachers or choices for the subject this session.
     *
     * @var array{class: int, section: int}|null
     */
    public ?array $confirmingSection = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->setFilter($this->filter);
        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->editing = null;
        $this->showForm = false;
        $this->confirmingType = false;
        $this->form = [
            'code' => '',
            // Every choice is the school's own list; start on the value that
            // behaves like the usual default.
            'source_code' => $this->firstOf('subject_source', 'BOARD'),
            'name' => '',
            'short_name' => '',
            'exam_type_code' => $this->firstOf('subject_exam_type', 'THEORY'),
            'kind_code' => $this->firstOf('subject_kind', 'MARKS'),
            'result_code' => '',
            // The subject's own grade scale; '' is none.
            'grade_scale_id' => '',
            // '0' normal, '1' optional: the radio group's two values.
            'is_elective' => '0',
            'decides_pass' => true,
            // Numbers, shown as "Examined as" asks for them. Blank is none.
            'theory_pass_marks' => '',
            'practical_pass_marks' => '',
            'is_active' => true,
            'modules' => Subject::defaultModules('BOARD'),
        ];
        $this->form['result_code'] = $this->defaultResultFor($this->form['kind_code']);
        $this->resetValidation();
    }

    /** The active value of a list that behaves like $behaviour, if any. */
    private function firstOf(string $type, string $behaviour): string
    {
        return app(LookupCatalogue::class)->firstMappedTo($type, $behaviour) ?? '';
    }

    /**
     * What a new subject of this kind starts as: Grade for a category whose
     * subjects are graded, Number otherwise.
     */
    private function defaultResultFor(?string $kind): string
    {
        return app(ResultTypes::class)->defaultFor($kind);
    }

    /**
     * Switching a new subject between the board's and the school's own resets
     * where it shows to that kind's defaults. An existing subject keeps what
     * somebody already chose.
     */
    public function updatedFormSourceCode(string $code): void
    {
        $source = app(LookupCatalogue::class)->mapsTo('subject_source', $code);

        if ($this->editing === null && in_array($source, Subject::SOURCES, true)) {
            $this->form['modules'] = Subject::defaultModules($source);
        }
    }

    /**
     * A new subject of a co-scholastic kind starts graded, of a scholastic one
     * marked - what a school means nine times in ten. An existing subject keeps
     * what somebody decided.
     */
    public function updatedFormKindCode(string $kind): void
    {
        if ($this->editing === null) {
            $this->form['result_code'] = $this->defaultResultFor($kind);
        }
    }

    public function startAddingKind(): void
    {
        abort_unless(Gate::allows('settings.lists:add'), 403);

        $this->addingKind = true;
        $this->kindForm = [
            'name' => '',
            // Marks or grade for new subjects of the kind; start on the
            // one the chosen kind has.
            'maps_to' => app(LookupCatalogue::class)->mapsTo('subject_kind', $this->form['kind_code'] ?? '') ?? 'MARKS',
        ];
        $this->resetValidation(['kindForm.name', 'kindForm.maps_to']);
    }

    public function cancelKind(): void
    {
        $this->addingKind = false;
        $this->resetValidation(['kindForm.name', 'kindForm.maps_to']);
    }

    /** Add the kind to Settings -> Lists and choose it for this subject. */
    public function addKind(LookupService $lookups): void
    {
        abort_unless(Gate::allows('settings.lists:add'), 403);

        $this->validate([
            'kindForm.name' => ['required', 'string', 'max:120'],
            'kindForm.maps_to' => ['required', Rule::in(Subject::PART_RESULTS)],
        ], [
            'kindForm.maps_to.in' => __('Choose marks or grade.'),
        ], ['kindForm.name' => 'name', 'kindForm.maps_to' => 'new subjects start as']);

        try {
            $kind = $lookups->addSchoolValue('subject_kind', $this->kindForm['name'], $this->kindForm['maps_to']);
        } catch (RuntimeException $e) {
            $this->addError('kindForm.name', $e->getMessage());

            return;
        }

        $this->addingKind = false;
        $this->form['kind_code'] = $kind->code;
        $this->updatedFormKindCode($kind->code);
        $this->toast(__('“:name” added to Subject categories and chosen for this subject.', ['name' => $kind->name]));
    }

    public function allModules(bool $on): void
    {
        $this->form['modules'] = $on ? Subject::MODULES : [];
    }

    /** The import drawer saved subjects: show them. */
    #[On('subjects-imported')]
    public function afterImport(): void
    {
        $this->revision++;
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, ['all', ...Subject::SOURCES], true) ? $filter : 'all';
    }

    public function clearFilters(): void
    {
        $this->reset(['filter', 'examined', 'subjectType', 'resultFilter', 'search']);
    }

    public function startAdding(): void
    {
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $subject = Subject::findOrFail($id);

        $this->editing = $subject->id;
        $this->showForm = true;
        $catalogue = app(LookupCatalogue::class);
        $this->form = $subject->only(['code', 'name', 'short_name', 'is_elective', 'is_active']);
        $this->form['is_elective'] = $subject->is_elective ? '1' : '0';
        $this->form['decides_pass'] = $subject->decides_pass ?? true;
        $this->form['theory_pass_marks'] = $subject->theory_pass_marks !== null ? (string) $subject->theory_pass_marks : '';
        $this->form['practical_pass_marks'] = $subject->practical_pass_marks !== null ? (string) $subject->practical_pass_marks : '';
        // A subject saved before the lists existed holds only the behaviour,
        // which is also the code of the built-in value for it.
        $this->form['source_code'] = $subject->source_code ?? $catalogue->firstMappedTo('subject_source', $subject->source) ?? '';
        $this->form['exam_type_code'] = $subject->exam_type_code ?? $catalogue->firstMappedTo('subject_exam_type', $subject->type) ?? '';
        $this->form['kind_code'] = $subject->kind_code ?? $catalogue->firstMappedTo('subject_kind', $subject->category) ?? '';
        // An old Grade-only or Marks -> grade subject reads as Grade.
        $this->form['result_code'] = app(ResultTypes::class)->codeFor($subject->result_code, $subject->result_as);
        $this->form['grade_scale_id'] = $subject->grade_scale_id ? (string) $subject->grade_scale_id : '';
        $this->form['modules'] = $subject->modules ?? [];

        $this->resetValidation();
    }

    /** The yes to "make it optional / normal in its classes?". */
    public function confirmSave(AcademicStructureService $structure, StudentSubjectService $options): void
    {
        if ($this->confirmingType) {
            $this->persist($structure, $options, true);
        }
    }

    public function cancelSave(): void
    {
        $this->confirmingType = false;
    }

    public function save(AcademicStructureService $structure, StudentSubjectService $options): void
    {
        $this->persist($structure, $options, false);
    }

    private function persist(AcademicStructureService $structure, StudentSubjectService $options, bool $confirmed): void
    {
        $this->confirmingType = false;

        if ($this->denies($this->editing ? 'subjects.manage:edit' : 'subjects.manage:add')) {
            return;
        }

        $this->validate($this->rules(), $this->messages(), $this->attributes());

        $subject = $this->editing ? Subject::findOrFail($this->editing) : null;
        $data = $this->form;

        // Normal <-> optional changes the classes it already runs in, so the
        // page says what happens there first. This is the only place it is
        // set, so saving an optional subject also settles a class that still
        // has it as a normal one.
        $optional = (bool) $data['is_elective'];
        $switching = $subject !== null && ($optional || (bool) $subject->is_elective)
            ? $this->classesToSwitch($subject, $optional)
            : collect();

        if ($switching->isNotEmpty() && ! $confirmed) {
            $this->confirmingType = true;

            return;
        }

        // Somebody who may manage subjects but not decide their result: what
        // they send for it is not theirs to change, so the service is not
        // told - an existing subject keeps its result, a new one gets the
        // default for its kind.
        $mayGrade = Gate::allows('subjects.result');
        $scaleId = ($data['grade_scale_id'] ?? '') === '' ? null : (int) $data['grade_scale_id'];
        unset($data['grade_scale_id']);

        if (! $mayGrade) {
            unset($data['result_code']);
        }

        try {
            $saved = DB::transaction(function () use ($structure, $options, $data, $subject, $switching, $optional, $mayGrade, $scaleId) {
                $saved = $structure->saveSubject($data, $subject);
                $switching->each(fn (SchoolClass $class) => $options->setOptional($class, $saved, $optional));

                if ($mayGrade) {
                    $saved = app(GradeScaleService::class)->setSubjectScale($saved, $scaleId);
                }

                return $saved;
            });
        } catch (DomainRefusal $e) {
            $this->addError('form.'.($e->field ?? 'kind_code'), $e->getMessage());

            return;
        }

        $this->toast($subject
            ? __(':name saved.', ['name' => $saved->name])
            : __(':name added. Assign it to the classes that run it.', ['name' => $saved->name]));

        $this->resetForm();
    }

    /**
     * The classes that run a subject and have it the other way round.
     *
     * @return Collection<int, SchoolClass>
     */
    private function classesToSwitch(Subject $subject, bool $optional): Collection
    {
        return $subject->schoolClasses()->wherePivot('is_optional', ! $optional)->get();
    }

    /** @return array{title: string, body: string, confirm: string}|null */
    private function typeConfirmText(): ?array
    {
        $subject = $this->confirmingType && $this->editing ? Subject::find($this->editing) : null;

        if ($subject === null) {
            return null;
        }

        $optional = (bool) ($this->form['is_elective'] ?? false);
        $classes = $this->classesToSwitch($subject, $optional);
        $names = $classes->sortBy('sequence')->pluck('name')->implode(', ');

        if ($optional) {
            return [
                'title' => __('Make :subject optional?', ['subject' => $subject->name]),
                'body' => __('It becomes optional in: :classes. Only students who choose it will have it. Until you choose them on Optional subjects, no student there has it, so no marks can be entered for it.', ['classes' => $names]),
                'confirm' => __('Make optional'),
            ];
        }

        $picks = StudentSubject::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('subject_id', $subject->id)
            ->whereIn('school_class_id', $classes->pluck('id'))
            ->count();

        return [
            'title' => __('Make :subject a normal subject?', ['subject' => $subject->name]),
            'body' => __('Every student will have it in: :classes.', ['classes' => $names]).' '
                .trans_choice('{0}No student has chosen it this session.|{1}The choice of 1 student this session is removed.|[2,*]The choices of :count students this session are removed.', $picks, ['count' => $picks]),
            'confirm' => __('Make normal'),
        ];
    }

    /** Number or Grade - one of the school's result types offered on screen. */
    #[Can('subjects.manage:edit')]
    public function setResult(int $id, string $result, AcademicStructureService $structure): void
    {
        abort_unless(Gate::allows('subjects.result'), 403);

        if (! in_array($result, app(ResultTypes::class)->codes(), true)) {
            $this->toastError(__('Pick Number or Grade.'));

            return;
        }

        try {
            $subject = $structure->setResultAs(Subject::findOrFail($id), $result);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(__(':subject: result as :result.', ['subject' => $subject->name, 'result' => $subject->resultLabel()]));
    }

    /**
     * A list's active values, plus the one this subject already holds if it
     * has been retired since - a select that cannot show the current value
     * would quietly change it on the next save.
     *
     * @return array<string, string>
     */
    private function optionsFor(string $type, string $field): array
    {
        $catalogue = app(LookupCatalogue::class);
        $options = $catalogue->options($type);
        $current = $this->form[$field] ?? null;

        if ($current && ! isset($options[$current]) && ($label = $catalogue->labelFor($type, $current))) {
            $options[$current] = __(':kind (inactive)', ['kind' => $label]);
        }

        return $options;
    }

    /** Validation for one list choice: retired values stay valid on a subject that holds one. */
    private function listRule(string $type): array
    {
        return ['required', Rule::in(app(LookupCatalogue::class)->codes($type, activeOnly: $this->editing === null))];
    }

    /** Whether the result chosen on the form is a Grade: no pass mark is read. */
    private function formIsGraded(): bool
    {
        return app(ResultTypes::class)->isGrade($this->form['result_code'] ?? '');
    }

    /**
     * The active grade scales, plus the subject's own if it has been switched
     * off since - a select that cannot show the current value would quietly
     * change it on the next save.
     *
     * @return array<string, string> id => name
     */
    private function scaleOptions(): array
    {
        $current = (int) ($this->form['grade_scale_id'] ?? 0);

        return GradeScale::query()
            ->where(fn ($q) => $q->where('is_active', true)->when($current > 0, fn ($q) => $q->orWhere('id', $current)))
            ->ordered()
            ->get()
            ->mapWithKeys(fn (GradeScale $scale) => [(string) $scale->id => $scale->is_active ? $scale->name : __(':kind (inactive)', ['kind' => $scale->name])])
            ->all();
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'form.code' => [
                'required', 'string', 'max:12', 'regex:'.Subject::CODE_PATTERN,
                Rule::unique('subjects', 'code')->ignore($this->editing)->whereNull('deleted_at'),
            ],
            'form.source_code' => $this->listRule('subject_source'),
            'form.name' => ['required', 'string', 'max:80'],
            'form.short_name' => ['nullable', 'string', 'max:20'],
            'form.modules' => ['array'],
            'form.modules.*' => [Rule::in(Subject::MODULES)],
            'form.exam_type_code' => $this->listRule('subject_exam_type'),
            'form.kind_code' => $this->listRule('subject_kind'),
            // Only asked of somebody who may set it; save() drops it otherwise.
            'form.result_code' => Gate::allows('subjects.result') ? ['required', Rule::in(app(ResultTypes::class)->codes())] : ['nullable'],
            'form.grade_scale_id' => ['nullable', 'integer'],
            'form.is_elective' => ['boolean'],
            'form.decides_pass' => ['boolean'],
            'form.theory_pass_marks' => ['nullable', 'integer', 'min:1', 'max:999'],
            'form.practical_pass_marks' => ['nullable', 'integer', 'min:1', 'max:999'],
            'form.is_active' => ['boolean'],
            // A graded subject does not read its pass mark, so the box is not
            // asked about while it is graded.
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'form.code.regex' => __('A subject code is letters, digits, _ . and - only — like SCI, SOC_SCI, W.E. or IT-TH.'),
            'form.code.unique' => __('Another subject already uses that code.'),
            // Above 100 is a subject nobody can pass - a whole class failed by a typo.
        ];
    }

    /** @return array<string, string> */
    private function attributes(): array
    {
        return [
            'form.code' => __('code'),
            'form.name' => __('name'),
            'form.short_name' => __('short name'),
            'form.source_code' => __('whose subject'),
            'form.exam_type_code' => __('examined as'),
            'form.kind_code' => __('subject category'),
            'form.result_code' => __('result'),
            'form.grade_scale_id' => __('grade scale'),
        ];
    }

    #[Can('subjects.manage:delete')]
    public function delete(AcademicStructureService $structure): void
    {
        $subject = Subject::findOrFail($this->confirmingDelete);
        $name = $subject->name;

        try {
            $structure->deleteSubject($subject);
            $this->toast(__(':name removed.', ['name' => $name]));
        } catch (RuntimeException $e) {
            // A refusal, so it must not look like a success.
            $this->toastError($e->getMessage());
        }

        $this->confirmingDelete = null;
    }

    /**
     * Open the classes of a subject in the side drawer - from its class count
     * or the row's menu - or close it.
     */
    public function select(int $id): void
    {
        $this->subjectId = $this->subjectId === $id ? null : $id;
    }

    /** Open the popup naming a subject's teachers and their class-sections. */
    public function showTeachers(int $id): void
    {
        $subject = Subject::findOrFail($id);
        $teachers = $this->teacherIds($id);

        $this->teachersId = $id;
        // A tick of somebody who no longer teaches it is not on the list.
        $this->markStaff = $subject->markStaff()->pluck('staff.id')
            ->filter(fn ($staffId) => in_array((int) $staffId, $teachers, true))
            ->map(fn ($staffId) => (string) $staffId)->values()->all();
    }

    /** Keep who may enter the open subject's marks; nobody ticked = as without ticks. */
    #[Can('subjects.manage:edit')]
    public function saveMarkStaff(): void
    {
        $subject = Subject::findOrFail($this->teachersId);
        $ids = array_values(array_intersect($this->teacherIds($subject->id), array_map('intval', $this->markStaff)));

        $subject->markStaff()->sync(array_fill_keys($ids, ['school_id' => $subject->school_id]));
        $this->closeTeachers();

        $this->toast($ids === []
            ? __('Nobody is ticked: every teacher of :subject and the class teachers can enter its marks.', ['subject' => $subject->name])
            : trans_choice('{1}1 teacher can enter the marks of :subject.|[2,*]:count teachers can enter the marks of :subject.', count($ids), ['count' => count($ids), 'subject' => $subject->name]));
    }

    /** @return list<int> the staff who teach a subject this session */
    private function teacherIds(int $subjectId): array
    {
        return SubjectTeacher::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->where('subject_id', $subjectId)
            ->whereNotNull('staff_id')
            ->distinct()->pluck('staff_id')->map(fn ($id) => (int) $id)->all();
    }

    public function closeTeachers(): void
    {
        $this->teachersId = null;
        $this->markStaff = [];
    }

    public function closeClasses(): void
    {
        $this->subjectId = null;
    }

    /** Put the open subject on every class, or take it off every class. */
    #[Can('subjects.manage:edit')]
    public function allClassesFor(bool $on, AcademicStructureService $structure): void
    {
        $subject = Subject::findOrFail($this->subjectId);
        $changed = 0;

        foreach (SchoolClass::query()->with('subjects:id')->ordered()->get() as $class) {
            $has = $class->subjects->contains('id', $subject->id);

            if ($on && ! $has) {
                $structure->assignSubject($class, $subject);
                $changed++;
            } elseif (! $on && $has) {
                $structure->detachSubject($class, $subject);
                $changed++;
            }
        }

        $this->toast($on
            ? trans_choice('{0}:subject is already on every class.|{1}:subject added to 1 more class.|[2,*]:subject added to :count more classes.', $changed, ['subject' => $subject->name, 'count' => $changed])
            : trans_choice('{0}:subject is on no class.|{1}:subject taken off 1 class.|[2,*]:subject taken off :count classes.', $changed, ['subject' => $subject->name, 'count' => $changed]));

        $this->revision++;
    }

    #[Can('subjects.manage:edit')]
    public function toggleClass(int $classId, AcademicStructureService $structure): void
    {
        $subject = Subject::findOrFail($this->subjectId);
        $class = SchoolClass::findOrFail($classId);

        if ($class->subjects()->whereKey($subject->id)->exists()) {
            $structure->detachSubject($class, $subject);
            $this->toast(__(':subject taken off :class.', ['subject' => $subject->name, 'class' => $class->name]));
        } else {
            $structure->assignSubject($class, $subject);
            $this->toast(__(':subject added to :class.', ['subject' => $subject->name, 'class' => $class->name]));
        }

        $this->revision++;
    }

    /**
     * Tick or untick one section of a ticked class (docs/design/subject-sections-plan.md §3).
     * All sections ticked is stored as no rows; unticking the last one takes
     * the subject off the class. An untick that would hide data already
     * entered for that section asks first - see confirmSection().
     */
    #[Can('subjects.manage:edit')]
    public function toggleSection(int $classId, int $sectionId, AcademicStructureService $structure): void
    {
        $this->changeSection($classId, $sectionId, $structure, false);
    }

    /** The confirm box said yes: untick the section it was about. */
    #[Can('subjects.manage:edit')]
    public function confirmSection(AcademicStructureService $structure): void
    {
        if ($this->confirmingSection === null) {
            return;
        }

        ['class' => $classId, 'section' => $sectionId] = $this->confirmingSection;
        $this->confirmingSection = null;
        $this->changeSection($classId, $sectionId, $structure, true);
    }

    /** Cancel on the confirm box: nothing changes, and the tick shows again. */
    public function cancelSection(): void
    {
        $this->confirmingSection = null;
        $this->revision++;
    }

    private function changeSection(int $classId, int $sectionId, AcademicStructureService $structure, bool $confirmed): void
    {
        $subject = Subject::findOrFail($this->subjectId);
        $class = SchoolClass::query()->with('sections')->findOrFail($classId);
        $section = $class->sections->firstWhere('id', $sectionId);
        $this->revision++;

        if ($section === null || ! $structure->teaches($class->id, null, $subject->id)) {
            $this->toastError(__('Tick :class first, then pick its sections.', ['class' => $class->name]));

            return;
        }

        $current = $structure->sectionIdsFor($class->id, $subject->id) ?? $class->sections->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (! in_array($sectionId, $current, true)) {
            $structure->limitSubjectToSections($class, $subject, [...$current, $sectionId]);
            $this->toast(__(':subject added to :class :section.', ['subject' => $subject->name, 'class' => $class->name, 'section' => $section->name]));

            return;
        }

        if (! $confirmed && array_sum($structure->sectionSubjectData($class, $subject, $sectionId)) > 0) {
            $this->confirmingSection = ['class' => $class->id, 'section' => $sectionId];

            return;
        }

        $rest = array_values(array_diff($current, [$sectionId]));

        if ($rest === []) {
            $structure->detachSubject($class, $subject);
            $this->toast(__(':subject taken off :class - no section of it was left ticked.', ['subject' => $subject->name, 'class' => $class->name]));

            return;
        }

        $structure->limitSubjectToSections($class, $subject, $rest);
        $this->toast(__(':subject taken off :class :section.', ['subject' => $subject->name, 'class' => $class->name, 'section' => $section->name]));
    }

    /**
     * The confirm box's sentence: what the section already has for the subject.
     *
     * @return array{title: string, body: string, confirm: string}|null
     */
    private function sectionConfirmText(?Subject $selected, AcademicStructureService $structure): ?array
    {
        if ($this->confirmingSection === null || $selected === null) {
            return null;
        }

        $class = SchoolClass::query()->with('sections')->find($this->confirmingSection['class']);
        $section = $class?->sections->firstWhere('id', $this->confirmingSection['section']);

        if ($class === null || $section === null) {
            return null;
        }

        $counts = $structure->sectionSubjectData($class, $selected, $section->id);
        $parts = collect([
            'marks' => trans_choice('{1}1 marks entry|[2,*]:count marks entries', $counts['marks'], ['count' => $counts['marks']]),
            'periods' => trans_choice('{1}1 timetable period|[2,*]:count timetable periods', $counts['periods'], ['count' => $counts['periods']]),
            'teachers' => trans_choice('{1}1 subject teacher|[2,*]:count subject teachers', $counts['teachers'], ['count' => $counts['teachers']]),
            'choices' => trans_choice('{1}1 optional-subject choice|[2,*]:count optional-subject choices', $counts['choices'], ['count' => $counts['choices']]),
        ])->filter(fn ($text, $key) => $counts[$key] > 0)->values();

        $list = $parts->count() > 1
            ? $parts->slice(0, -1)->implode(', ').' '.__('and').' '.$parts->last()
            : (string) $parts->first();

        $current = $structure->sectionIdsFor($class->id, $selected->id) ?? $class->sections->pluck('id')->all();
        $last = count($current) === 1;

        return [
            'title' => __('Untick :class :section for :subject?', ['class' => $class->name, 'section' => $section->name, 'subject' => $selected->name]),
            'body' => __(':class :section already has :list for :subject this session. Nothing is deleted: they stop showing for this section, and come back if you tick it again.', [
                'class' => $class->name, 'section' => $section->name, 'list' => $list, 'subject' => $selected->name,
            ]).($last ? ' '.__('It is the last section ticked, so :subject comes off :class.', ['subject' => $selected->name, 'class' => $class->name]) : ''),
            'confirm' => __('Untick :section', ['section' => $section->name]),
        ];
    }

    /**
     * Whose subject, as the school names it. The built-in board value reads
     * "Prescribed by CBSE" while it still has its shipped name.
     *
     * @return array<string, string>
     */
    private function sourceOptions(): array
    {
        $options = $this->optionsFor('subject_source', 'source_code');

        if (($options['BOARD'] ?? null) === 'Board subject') {
            $options['BOARD'] = __('Prescribed by :board', ['board' => app(SchoolContext::class)->school()?->boardLabel() ?: __('the board')]);
        }

        return $options;
    }

    /**
     * The form's "Examined as" includes a practical - the school's own list
     * value read through what it maps to (Theory, Practical, Both).
     */
    private function examinedInPractical(): bool
    {
        return in_array($this->examinedAs(), ['PRACTICAL', 'BOTH'], true);
    }

    /** The form's "Examined as" includes theory. */
    private function examinedInTheory(): bool
    {
        return in_array($this->examinedAs(), ['THEORY', 'BOTH'], true);
    }

    /** THEORY, PRACTICAL or BOTH - what the form's "Examined as" behaves as. */
    private function examinedAs(): string
    {
        $code = (string) ($this->form['exam_type_code'] ?? '');

        return app(LookupCatalogue::class)->mapsTo('subject_exam_type', $code) ?? $code;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $all = Subject::query()
            ->ordered()
            ->withCount('schoolClasses')
            ->with('gradeScale')
            ->get();

        $subjects = $this->filter === 'all' ? $all : $all->where('source', $this->filter)->values();

        $examTypes = app(LookupCatalogue::class)->options('subject_exam_type');

        // A value the address made up is no filter.
        if (isset($examTypes[$this->examined])) {
            $subjects = $subjects->filter(fn (Subject $s) => ($s->exam_type_code
                ?? app(LookupCatalogue::class)->firstMappedTo('subject_exam_type', (string) $s->type)) === $this->examined)->values();
        }

        if (in_array($this->subjectType, ['normal', 'optional'], true)) {
            $subjects = $subjects->filter(fn (Subject $s) => (bool) $s->is_elective === ($this->subjectType === 'optional'))->values();
        }

        // Number or Grade; an old type reads as the one it shows as.
        $resultTypes = app(ResultTypes::class);

        if (in_array($this->resultFilter, $resultTypes->codes(), true)) {
            $subjects = $subjects->filter(fn (Subject $s) => $resultTypes->codeFor($s->result_code, $s->result_as) === $this->resultFilter)->values();
        }

        // Who teaches each subject this session, and in which class-sections:
        // subject id => list of [name, sections] - "Ravi Kumar: 6 A, 7 B".
        $teachers = SubjectTeacher::query()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereIn('subject_id', $all->pluck('id'))
            ->whereNotNull('staff_id')
            ->with(['staff', 'schoolClass', 'section'])
            ->get()
            ->filter(fn (SubjectTeacher $row) => $row->staff !== null)
            ->sortBy(fn (SubjectTeacher $row) => [$row->schoolClass?->sequence ?? 0, $row->section?->name ?? ''])
            ->groupBy('subject_id')
            ->map(fn ($rows) => $rows->groupBy('staff_id')
                ->map(fn ($own) => [
                    'id' => (int) $own->first()->staff_id,
                    'name' => $own->first()->staff->fullName(),
                    'sections' => $own->map(fn (SubjectTeacher $row) => trim(($row->schoolClass?->name ?? '').' '.($row->section?->name ?? '')))
                        ->filter()->unique()->implode(', '),
                ])
                ->sortBy('name')
                ->values());

        // Name, short name, code or a teacher's name, any case - "sci" finds
        // Science and SOC_SCI, "ravi" every subject Ravi Kumar teaches.
        $needle = mb_strtolower(trim($this->search));

        if ($needle !== '') {
            $subjects = $subjects->filter(fn (Subject $s) => collect([$s->name, $s->short_name, $s->code])
                ->merge($teachers->get($s->id, collect())->pluck('name'))
                ->contains(fn ($value) => $value !== null && str_contains(mb_strtolower((string) $value), $needle)))
                ->values();
        }

        $selected = $this->subjectId ? $all->firstWhere('id', $this->subjectId) : null;
        $structure = app(AcademicStructureService::class);
        $classes = $selected
            ? SchoolClass::query()->with(['subjects', 'sections'])->ordered()->get()
            : collect();
        $catalogue = app(LookupCatalogue::class);

        return view('livewire.settings.subject-master', [
            'subjects' => $subjects,
            'teachers' => $teachers,
            'examTypes' => $examTypes,
            'teachersOf' => $this->teachersId ? $all->firstWhere('id', $this->teachersId) : null,
            'counts' => [
                'all' => $all->count(),
                'BOARD' => $all->where('source', 'BOARD')->count(),
                'SCHOOL' => $all->where('source', 'SCHOOL')->count(),
            ],
            'board' => app(SchoolContext::class)->school()?->boardLabel() ?: __('the board'),
            'moduleGroups' => Subject::modules(),
            'selected' => $selected,
            'classes' => $classes,
            // Per class: null = every section, else the section ids the subject is limited to.
            'limits' => $selected
                ? $classes->mapWithKeys(fn (SchoolClass $class) => [$class->id => $structure->sectionIdsFor($class->id, $selected->id)])
                : collect(),
            'typeConfirm' => $this->typeConfirmText(),
            'sectionConfirm' => $this->sectionConfirmText($selected, $structure),
            'sources' => $this->sourceOptions(),
            'types' => $this->optionsFor('subject_exam_type', 'exam_type_code'),
            'inPractical' => $this->examinedInPractical(),
            'inTheory' => $this->examinedInTheory(),
            'kinds' => $this->optionsFor('subject_kind', 'kind_code'),
            // What a new subject of the chosen kind starts as.
            'kindStartsAs' => $catalogue->mapsTo('subject_kind', $this->form['kind_code'] ?? ''),
            'canManageLists' => Gate::allows('settings.lists'),
            // Number or Grade, for the switch on each row and the form.
            'results' => app(ResultTypes::class)->options(),
            'resultTypes' => app(ResultTypes::class),
            'graded' => $this->formIsGraded(),
            'scaleOptions' => $this->scaleOptions(),
            'confirming' => $this->confirmingDelete ? Subject::find($this->confirmingDelete) : null,
            'guides' => $this->guides(),
        ]);
    }

    /**
     * The "Show me how" walk-throughs: the page's, the subject form's, the
     * classes panel's and the remove box's. A step whose thing is not on
     * screen is skipped by x-guide; a step about a button the role does not
     * have is left out here.
     *
     * @return array<string, list<array{target?: string, title: string, body: string}>>
     */
    private function guides(): array
    {
        $edit = Gate::allows('subjects.manage:edit');

        return [
            'page' => [
                ['title' => __('Subjects'), 'body' => __('This is the list of subjects the school teaches. Each subject is then put on the classes that teach it.')],
                ...(Gate::allows('subjects.manage:add') ? [
                    ['target' => '[data-guide="add-subject"]', 'title' => __('Add a subject'), 'body' => __('Press Add subject. A form opens beside the list to fill in. For many subjects at once, press Import from Excel and download the sample file.')],
                ] : []),
                ['target' => '[data-guide="subject-tools"]', 'title' => __('Find a subject'), 'body' => __('All shows every subject. The board’s button shows only board subjects, School’s own only the school’s. Search finds a subject by name or code.')],
                ['target' => '[data-guide="subject-list"]', 'title' => __('Each row'), 'body' => __('A row shows how the subject is examined, its result, and the screens it shows in.')],
                ...(Gate::allows('subjects.result') && $edit ? [
                    ['target' => '[data-guide="subject-result"]', 'title' => __('Result'), 'body' => __('Pick how the result shows: a number, or a grade. It saves at once.')],
                ] : []),
                ['target' => '[data-guide="subject-classes"]', 'title' => __('Put it on classes'), 'body' => __('Press the number in the Classes column. A panel opens with every class to tick.')],
                ['target' => '[data-guide="subject-actions"]', 'title' => __('The row menu'), 'body' => __('Classes opens the classes panel for that subject.')],
                ...($edit ? [
                    ['target' => '[data-guide="subject-actions"]', 'title' => __('Edit a subject'), 'body' => __('Edit in the menu opens the form with the subject filled in. Change it and save.')],
                ] : []),
                ...(Gate::allows('subjects.manage:delete') ? [
                    ['target' => '[data-guide="subject-actions"]', 'title' => __('Delete a subject'), 'body' => __('Delete in the menu removes a subject. A subject still on a class cannot be removed. Take it off the classes first.')],
                ] : []),
                ['target' => '[data-guide="marks-help"]', 'title' => __('Marks and passing'), 'body' => __('Read this box to see how pass marks and results work.')],
            ],
            'form' => [
                ['target' => '[data-guide="sbf-source"]', 'title' => __('Whose subject'), 'body' => __('Pick the board’s subject or the school’s own, like Moral Science or GK.')],
                ['target' => '[data-guide="sbf-names"]', 'title' => __('Type, Name and Code'), 'body' => __('Normal: every student has it. Optional: only those who choose it. Name shows on the timetable. Code is short, like SCI; do not change it later. Short name fits the marksheet.')],
                ['target' => '[data-guide="sbf-exam"]', 'title' => __('Examined as'), 'body' => __('Pick theory, practical or both. The pass mark boxes below follow this.')],
                ['target' => '[data-guide="sbf-kind"]', 'title' => __('Subject category'), 'body' => __('Each category prints as its own part of the report card.')],
                // The shortcut shows only with Lists open and its Add (the view's own check).
                ...(Gate::allows('settings.lists') && Gate::allows('settings.lists:add') ? [
                    ['target' => '[data-guide="sbf-kind"]', 'title' => __('A new category'), 'body' => __('Press Add a category to make a new one without leaving this form.')],
                ] : []),
                ...(Gate::allows('subjects.result') ? [
                    ['target' => '[data-guide="sbf-result"]', 'title' => __('Result as and grade scale'), 'body' => __('Number: the report card prints the marks. Grade: it prints a grade. Grade scale is the list of grades it uses, made on Exams → Grade scales. Only the admin or the principal can change these.')],
                ] : []),
                ['target' => '[data-guide="sbf-ticks"]', 'title' => __('Passing and Active'), 'body' => __('Decides pass or fail: untick for a subject nobody fails. Active: untick to stop using it on new classes.')],
                ['target' => '[data-guide="sbf-pass"]', 'title' => __('Pass marks'), 'body' => __('The marks needed to pass the theory and the practical. Leave a box empty for none. An exam can set its own.')],
                ['target' => '[data-guide="sbf-modules"]', 'title' => __('Show this subject in'), 'body' => __('Tick the screens that list this subject, like the timetable or the report card. All ticks every box; None clears them.')],
                ['target' => '[data-guide="sbf-save"]', 'title' => __('Save'), 'body' => __('Add subject or Save subject saves it to the list. Cancel closes the form without saving.')],
            ],
            'classes' => [
                ['target' => '[data-guide="sc-head"]', 'title' => __('Classes that run it'), 'body' => __('This panel shows every class. The count says how many teach this subject.')],
                ...($edit ? [
                    ['target' => '[data-guide="sc-all"]', 'title' => __('All or None'), 'body' => __('All puts the subject on every class. None takes it off every class, after you say yes once more.')],
                    ['target' => '[data-guide="sc-ticks"]', 'title' => __('Tick the classes'), 'body' => __('Tick each class that teaches the subject. Untick to take it off. Each tick saves at once.')],
                    ['target' => '[data-guide="sc-sections"]', 'title' => __('Sections'), 'body' => __('Under a ticked class are its sections. Untick a section if this subject is not taught there - Biology in Science, not in Arts.')],
                ] : [
                    ['target' => '[data-guide="sc-ticks"]', 'title' => __('The classes'), 'body' => __('A ticked class teaches this subject.')],
                ]),
                ['title' => __('Close'), 'body' => __('Press × at the top, or click outside the panel, to close it.')],
            ],
            'delete' => [
                ['title' => __('Remove the subject'), 'body' => __('The subject is taken off the list.')],
                ['title' => __('Still on a class?'), 'body' => __('A subject that a class still runs cannot be removed. Take it off those classes first.')],
                ['title' => __('Remove or go back'), 'body' => __('Press Remove to remove it. Press Cancel to keep it.')],
            ],
        ];
    }
}
