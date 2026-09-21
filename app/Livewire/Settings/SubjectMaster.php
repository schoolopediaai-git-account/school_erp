<?php

namespace App\Livewire\Settings;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use App\Services\LookupService;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Subject master: what the school teaches, how each subject is examined,
 * whether its result is marks, a grade, or marks shown as a grade, the
 * percentage it takes to pass, where it shows, and which classes run it.
 *
 * **No marks distribution.** What theory, practical and internal are each
 * marked out of is decided when an exam is set up (M11-02). The pass mark stays
 * here as a percentage, because the "out of" lives with the exam.
 *
 * **Result as** belongs to the admin and the principal (the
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

    /**
     * The "Add a kind" shortcut beside Kind: a new subject kind, made without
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

    /** List filter: all, the board's subjects, or the school's own. */
    #[Url(as: 'show')]
    public string $filter = 'all';

    /**
     * Bumped on every assignment change so Livewire re-keys the rows.
     *
     * A refused toggle leaves the server state unchanged, so nothing in the
     * diff changes and the checkbox keeps showing the opposite of the database.
     */
    public int $revision = 0;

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
        $this->form = [
            'code' => '',
            // Every choice is the school's own list; start on the value that
            // behaves like the usual default.
            'source_code' => $this->firstOf('subject_source', 'BOARD'),
            'name' => '',
            'short_name' => '',
            'exam_type_code' => $this->firstOf('subject_exam_type', 'THEORY'),
            'kind_code' => $this->firstOf('subject_kind', app(LookupCatalogue::class)->firstMappedTo('report_card_part', 'MARKS') ?? ''),
            'result_code' => '',
            'is_elective' => false,
            'is_active' => true,
            'modules' => Subject::defaultModules('BOARD'),
            // Blank is "no pass mark", not 0.
            'pass_percent' => '',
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
     * What a new subject of this kind starts as: whatever its report card part
     * says - graded in a co-scholastic part, marked otherwise.
     */
    private function defaultResultFor(?string $kind): string
    {
        $catalogue = app(LookupCatalogue::class);
        $part = $catalogue->mapsTo('subject_kind', $kind);

        return $this->firstOf('subject_result', $catalogue->mapsTo('report_card_part', $part) ?? 'MARKS');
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
        abort_unless(Gate::allows('settings.lists'), 403);

        $this->addingKind = true;
        $this->kindForm = [
            'name' => '',
            'maps_to' => app(LookupCatalogue::class)->mapsTo('subject_kind', $this->form['kind_code'] ?? '')
                ?? (string) array_key_first(app(LookupCatalogue::class)->options('report_card_part')),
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
        abort_unless(Gate::allows('settings.lists'), 403);

        $this->validate([
            'kindForm.name' => ['required', 'string', 'max:120'],
            'kindForm.maps_to' => ['required', Rule::in(app(LookupCatalogue::class)->codes('report_card_part', activeOnly: true))],
        ], [
            'kindForm.maps_to.in' => __('Choose a part of the report card from the list.'),
        ], ['kindForm.name' => 'name', 'kindForm.maps_to' => 'report card part']);

        try {
            $kind = $lookups->addSchoolValue('subject_kind', $this->kindForm['name'], $this->kindForm['maps_to']);
        } catch (RuntimeException $e) {
            $this->addError('kindForm.name', $e->getMessage());

            return;
        }

        $this->addingKind = false;
        $this->form['kind_code'] = $kind->code;
        $this->updatedFormKindCode($kind->code);
        $this->toast(__('“:name” added to Subject kinds and chosen for this subject.', ['name' => $kind->name]));
    }

    public function allModules(bool $on): void
    {
        $this->form['modules'] = $on ? Subject::MODULES : [];
    }

    public function setFilter(string $filter): void
    {
        $this->filter = in_array($filter, ['all', ...Subject::SOURCES], true) ? $filter : 'all';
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
        // A subject saved before the lists existed holds only the behaviour,
        // which is also the code of the built-in value for it.
        $this->form['source_code'] = $subject->source_code ?? $catalogue->firstMappedTo('subject_source', $subject->source) ?? '';
        $this->form['exam_type_code'] = $subject->exam_type_code ?? $catalogue->firstMappedTo('subject_exam_type', $subject->type) ?? '';
        $this->form['kind_code'] = $subject->kind_code ?? $catalogue->firstMappedTo('subject_kind', $subject->category) ?? '';
        $this->form['result_code'] = $subject->result_code ?? $catalogue->firstMappedTo('subject_result', (string) $subject->result_as) ?? '';
        $this->form['modules'] = $subject->modules ?? [];
        $this->form['pass_percent'] = $subject->pass_percent ?? '';

        $this->resetValidation();
    }

    public function save(AcademicStructureService $structure): void
    {
        $this->validate($this->rules(), $this->messages(), $this->attributes());

        $subject = $this->editing ? Subject::findOrFail($this->editing) : null;
        $data = $this->form;

        // Somebody who may manage subjects but not decide their result: what
        // they send for it is not theirs to change, so the service is not
        // told - an existing subject keeps its result, a new one gets the
        // default for its kind.
        if (! Gate::allows('subjects.result')) {
            unset($data['result_code']);
        }

        try {
            $saved = $structure->saveSubject($data, $subject);
        } catch (DomainRefusal $e) {
            $this->addError('form.'.($e->field ?? 'kind_code'), $e->getMessage());

            return;
        }

        $this->toast($subject
            ? __(':name saved.', ['name' => $saved->name])
            : __(':name added. Assign it to the classes that run it.', ['name' => $saved->name]));

        $this->resetForm();
    }

    /** One of the school's result types - straight from the list. */
    public function setResult(int $id, string $result, AcademicStructureService $structure): void
    {
        abort_unless(Gate::allows('subjects.result'), 403);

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

    /** Whether the result chosen on the form gives a grade directly. */
    private function formIsGraded(): bool
    {
        return app(LookupCatalogue::class)->mapsTo('subject_result', $this->form['result_code'] ?? '') === 'GRADE';
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $graded = $this->formIsGraded();

        return [
            'form.code' => [
                'required', 'string', 'max:12', 'regex:/^[A-Z0-9_]+$/i',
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
            'form.result_code' => Gate::allows('subjects.result') ? $this->listRule('subject_result') : ['nullable'],
            'form.is_elective' => ['boolean'],
            'form.is_active' => ['boolean'],
            // A graded subject does not read its pass mark, so the box is not
            // asked about while it is graded.
            'form.pass_percent' => $graded ? ['nullable'] : ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'form.code.regex' => __('A subject code is letters, digits and underscores — like SCI or SOC_SCI.'),
            'form.code.unique' => __('Another subject already uses that code.'),
            // Above 100 is a subject nobody can pass - a whole class failed by a typo.
            'form.pass_percent.max' => __('Pass marks are a percentage — no more than 100.'),
            'form.pass_percent.min' => __('Pass marks start at 1%. Leave the box empty for a subject with no pass mark.'),
            'form.pass_percent.integer' => __('Pass marks are a whole number, like 33.'),
        ];
    }

    /** @return array<string, string> */
    private function attributes(): array
    {
        return [
            'form.code' => 'code',
            'form.name' => 'name',
            'form.short_name' => 'short name',
            'form.pass_percent' => 'pass marks',
            'form.source_code' => 'whose subject',
            'form.exam_type_code' => 'examined as',
            'form.kind_code' => 'kind',
            'form.result_code' => 'result',
        ];
    }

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

    /** Open the class list for a subject, or close it. */
    public function select(int $id): void
    {
        $this->subjectId = $this->subjectId === $id ? null : $id;
    }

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

    #[Layout('components.layouts.app')]
    public function render()
    {
        $all = Subject::query()
            ->ordered()
            ->withCount('schoolClasses')
            ->get();

        $subjects = $this->filter === 'all' ? $all : $all->where('source', $this->filter)->values();

        $selected = $this->subjectId ? $all->firstWhere('id', $this->subjectId) : null;
        $catalogue = app(LookupCatalogue::class);

        return view('livewire.settings.subject-master', [
            'subjects' => $subjects,
            'counts' => [
                'all' => $all->count(),
                'BOARD' => $all->where('source', 'BOARD')->count(),
                'SCHOOL' => $all->where('source', 'SCHOOL')->count(),
            ],
            'board' => app(SchoolContext::class)->school()?->boardLabel() ?: __('the board'),
            'moduleGroups' => Subject::modules(),
            'selected' => $selected,
            'classes' => $selected
                ? SchoolClass::query()->with('subjects')->ordered()->get()
                : collect(),
            'sources' => $this->sourceOptions(),
            'types' => $this->optionsFor('subject_exam_type', 'exam_type_code'),
            'kinds' => $this->optionsFor('subject_kind', 'kind_code'),
            'kindPart' => $catalogue->labelFor('report_card_part', $catalogue->mapsTo('subject_kind', $this->form['kind_code'] ?? '')),
            'parts' => $catalogue->options('report_card_part'),
            'canManageLists' => Gate::allows('settings.lists'),
            // The school's result types, for the switch on each row and the form.
            'results' => $catalogue->options('subject_result'),
            'resultOptions' => $this->optionsFor('subject_result', 'result_code'),
            'graded' => $this->formIsGraded(),
            'confirming' => $this->confirmingDelete ? Subject::find($this->confirmingDelete) : null,
        ]);
    }
}
