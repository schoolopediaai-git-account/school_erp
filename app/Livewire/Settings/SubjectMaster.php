<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\AcademicStructureService;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Subject master, and the marks scheme that decides whether a child passes.
 *
 * Two levels, and both are on this screen:
 *
 *   - the **subject's own scheme** - the school's default, set once
 *   - the **override per class**, because CBSE marks Class X English at 80 + 20
 *     internal and Class VI English out of 100, and one number cannot be both
 *
 * An empty override box means "use the subject's number", not zero. A school
 * that changes only the theory paper should not have to retype the rest.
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
     * The subject whose class list is open, in the URL so a link reopens it.
     *
     * Named for the id it holds, not "selected": render() passes the model
     * itself to the view, and a public property of the same name wins over
     * view data - which made the template read an int as a model.
     */
    #[Url(as: 'subject')]
    public ?int $subjectId = null;

    /** Per-class override boxes, keyed by class id then component. */
    public array $overrides = [];

    /** Which class rows have their override boxes open. */
    public array $editingScheme = [];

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

        $this->resetForm();
    }

    public function resetForm(): void
    {
        $this->editing = null;
        $this->showForm = false;
        $this->form = [
            'code' => '',
            'name' => '',
            'short_name' => '',
            'type' => 'THEORY',
            'category' => 'SCHOLASTIC',
            'is_elective' => false,
            'is_active' => true,
            'theory_max' => 100,
            'theory_pass' => 33,
            'practical_max' => 0,
            'practical_pass' => 0,
            'internal_max' => 0,
            'internal_pass' => 0,
        ];
        $this->resetValidation();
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
        $this->form = $subject->only([
            'code', 'name', 'short_name', 'type', 'category', 'is_elective', 'is_active',
            'theory_max', 'theory_pass', 'practical_max', 'practical_pass',
            'internal_max', 'internal_pass',
        ]);
        $this->resetValidation();
    }

    public function save(AcademicStructureService $structure): void
    {
        $this->validate($this->rules(), $this->messages(), $this->attributes());

        $subject = $this->editing ? Subject::findOrFail($this->editing) : null;
        $saved = $structure->saveSubject($this->form, $subject);

        $this->toast($subject
            ? __(':name saved.', ['name' => $saved->name])
            : __(':name added. Assign it to the classes that run it.', ['name' => $saved->name]));

        $this->resetForm();
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $type = $this->form['type'] ?? 'THEORY';
        $graded = ($this->form['category'] ?? 'SCHOLASTIC') === 'CO_SCHOLASTIC';

        $rules = [
            'form.code' => [
                'required', 'string', 'max:12', 'regex:/^[A-Z0-9_]+$/i',
                Rule::unique('subjects', 'code')->ignore($this->editing)->whereNull('deleted_at'),
            ],
            'form.name' => ['required', 'string', 'max:80'],
            'form.short_name' => ['nullable', 'string', 'max:20'],
            'form.type' => ['required', Rule::in(Subject::TYPES)],
            'form.category' => ['required', Rule::in(Subject::CATEGORIES)],
            'form.is_elective' => ['boolean'],
            'form.is_active' => ['boolean'],
        ];

        foreach (Subject::COMPONENTS as $component) {
            $applies = ! $graded && match ($component) {
                'theory' => in_array($type, ['THEORY', 'BOTH'], true),
                'practical' => in_array($type, ['PRACTICAL', 'BOTH'], true),
                default => true,
            };

            $rules["form.{$component}_max"] = ['nullable', 'integer', 'min:0', 'max:1000'];
            // A pass mark above the maximum is a subject nobody can pass. The
            // browser cannot be trusted with that, so it is checked here.
            $rules["form.{$component}_pass"] = $applies
                ? ['nullable', 'integer', 'min:0', 'lte:form.'.$component.'_max']
                : ['nullable', 'integer'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'form.code.regex' => __('A subject code is letters, digits and underscores — like SCI or SOC_SCI.'),
            'form.code.unique' => __('Another subject already uses that code.'),
            'form.theory_pass.lte' => __('Theory pass marks cannot be more than the theory maximum.'),
            'form.practical_pass.lte' => __('Practical pass marks cannot be more than the practical maximum.'),
            'form.internal_pass.lte' => __('Internal pass marks cannot be more than the internal maximum.'),
        ];
    }

    /** @return array<string, string> */
    private function attributes(): array
    {
        return [
            'form.code' => 'code',
            'form.name' => 'name',
            'form.short_name' => 'short name',
            'form.theory_max' => 'theory maximum',
            'form.theory_pass' => 'theory pass marks',
            'form.practical_max' => 'practical maximum',
            'form.practical_pass' => 'practical pass marks',
            'form.internal_max' => 'internal maximum',
            'form.internal_pass' => 'internal pass marks',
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
            $this->toast($e->getMessage(), 'error');
        }

        $this->confirmingDelete = null;
    }

    /** Open the class list for a subject, or close it. */
    public function select(int $id): void
    {
        $this->subjectId = $this->subjectId === $id ? null : $id;
        $this->editingScheme = [];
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
        unset($this->editingScheme[$classId]);
    }

    /** Open the override boxes for one class, filled with what it holds now. */
    public function editScheme(int $classId): void
    {
        $subject = Subject::findOrFail($this->subjectId);
        $class = SchoolClass::with('subjects')->findOrFail($classId);
        $pivot = $class->subjects->firstWhere('id', $subject->id)?->pivot;

        $this->overrides[$classId] = [];

        foreach (Subject::COMPONENTS as $component) {
            foreach (['max', 'pass'] as $part) {
                $key = "{$component}_{$part}";
                $this->overrides[$classId][$key] = $pivot?->{$key};
            }
        }

        $this->editingScheme[$classId] = true;
        $this->resetValidation();
    }

    public function cancelScheme(int $classId): void
    {
        unset($this->editingScheme[$classId], $this->overrides[$classId]);
        $this->resetValidation();
    }

    public function saveScheme(int $classId, AcademicStructureService $structure): void
    {
        $subject = Subject::findOrFail($this->subjectId);
        $class = SchoolClass::findOrFail($classId);
        $scheme = $this->overrides[$classId] ?? [];

        $rules = [];
        $messages = [];

        foreach (Subject::COMPONENTS as $component) {
            $given = $scheme["{$component}_max"] ?? null;

            // The maximum this pass mark is judged against: the override if one
            // was typed, the subject's own number if the box was left empty.
            $effectiveMax = ($given === null || $given === '')
                ? (int) $subject->{"{$component}_max"}
                : (int) $given;

            $rules["overrides.{$classId}.{$component}_max"] = ['nullable', 'integer', 'min:0', 'max:1000'];
            $rules["overrides.{$classId}.{$component}_pass"] = ['nullable', 'integer', 'min:0', 'max:'.$effectiveMax];

            $messages["overrides.{$classId}.{$component}_pass.max"] = __(':part pass marks cannot be more than :max.', [
                'part' => ucfirst($component),
                'max' => $effectiveMax,
            ]);
        }

        $this->validate($rules, $messages);

        $structure->setClassSubjectScheme($class, $subject, $scheme);

        unset($this->editingScheme[$classId]);
        $this->revision++;

        $this->toast(__('Marks for :subject in :class saved.', ['subject' => $subject->name, 'class' => $class->name]));
    }

    public function clearScheme(int $classId, AcademicStructureService $structure): void
    {
        $subject = Subject::findOrFail($this->subjectId);
        $class = SchoolClass::findOrFail($classId);

        $structure->setClassSubjectScheme($class, $subject, []);

        unset($this->editingScheme[$classId], $this->overrides[$classId]);
        $this->revision++;

        $this->toast(__(':class is back on the subject’s own marks.', ['class' => $class->name]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $subjects = Subject::query()
            ->ordered()
            ->withCount('schoolClasses')
            ->get();

        $selected = $this->subjectId ? $subjects->firstWhere('id', $this->subjectId) : null;

        return view('livewire.settings.subject-master', [
            'subjects' => $subjects,
            'selected' => $selected,
            'classes' => $selected
                ? SchoolClass::query()->with('subjects')->ordered()->get()
                : collect(),
            'types' => [
                'THEORY' => __('Theory only'),
                'PRACTICAL' => __('Practical only'),
                'BOTH' => __('Theory and practical'),
            ],
            'categories' => [
                'SCHOLASTIC' => __('Scholastic — carries marks'),
                'CO_SCHOLASTIC' => __('Co-scholastic — graded'),
            ],
            'confirming' => $this->confirmingDelete ? Subject::find($this->confirmingDelete) : null,
        ]);
    }
}
