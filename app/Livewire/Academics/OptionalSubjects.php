<?php

namespace App\Livewire\Academics;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Services\StudentSubjectService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Optional subjects, student by student.
 *
 * A class says which of its subjects are chosen rather than taken - "Third
 * language: Sanskrit or French" - and this screen records what each student
 * in a section picked. Every change saves as it is made, because a class
 * teacher goes down the list one child at a time.
 */
class OptionalSubjects extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'class')]
    public ?int $classId = null;

    /** Null shows every section of the class together. */
    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /** all | pending - who to list. */
    #[Url(as: 'show')]
    public string $show = 'all';

    /** Subject id => the group it belongs to, as the setup rows bind it. */
    public array $groupOf = [];

    public bool $setupOpen = false;

    public function mount(StudentSubjectService $options): void
    {
        abort_unless(auth()->check(), 403);

        if (! $this->classId || ! SchoolClass::whereKey($this->classId)->exists()) {
            $overview = $options->overview();
            $this->classId = ($overview->firstWhere(fn ($row) => $row['pending'] > 0)
                ?? $overview->firstWhere(fn ($row) => $row['optional'] > 0)
                ?? $overview->first())['class']->id ?? null;
        }

        $this->setupOpen = $this->classId
            ? $options->optionsFor(SchoolClass::findOrFail($this->classId))['optional']->isEmpty()
            : false;
    }

    public function updatedClassId(): void
    {
        $this->sectionId = null;
        $this->groupOf = [];
    }

    // ------------------------------------------------------ what is on offer

    public function toggleOptional(int $subjectId, StudentSubjectService $options): void
    {
        $class = $this->schoolClass();
        $subject = Subject::findOrFail($subjectId);
        $current = $options->optionsFor($class)['optional']->firstWhere('id', $subjectId);

        $this->attempt(
            fn () => $options->setOptional($class, $subject, $current === null, $current === null ? ($this->groupOf[$subjectId] ?? null) : null),
            $current === null
                ? __(':subject is optional now.', ['subject' => $subject->name])
                : __(':subject is back to a core subject.', ['subject' => $subject->name]),
        );
    }

    public function updatedGroupOf($value, string $key, StudentSubjectService $options): void
    {
        $class = $this->schoolClass();
        $subject = Subject::findOrFail((int) $key);
        $optional = $options->optionsFor($class)['optional']->contains('id', $subject->id);

        if (! $optional) {
            return;
        }

        $this->attempt(
            fn () => $options->setOptional($class, $subject, true, (string) $value),
            filled($value)
                ? __(':subject is one of the ":group" choices.', ['subject' => $subject->name, 'group' => $value])
                : __(':subject stands on its own now.', ['subject' => $subject->name]),
        );
    }

    // --------------------------------------------------------- their choices

    public function pick(int $studentId, int $subjectId, StudentSubjectService $options): void
    {
        $student = Student::findOrFail($studentId);
        $subject = Subject::findOrFail($subjectId);

        $this->attempt(
            fn () => $options->pick($student, $subject, auth()->id()),
            __(':name takes :subject.', ['name' => $student->first_name, 'subject' => $subject->name]),
        );
    }

    public function toggle(int $studentId, int $subjectId, StudentSubjectService $options): void
    {
        $student = Student::findOrFail($studentId);
        $subject = Subject::findOrFail($subjectId);
        $has = collect($options->roster($this->schoolClass(), $this->section())
            ->firstWhere(fn ($row) => $row['student']->id === $studentId)['choices'] ?? [])
            ->contains('subject_id', $subjectId);

        $this->attempt(
            fn () => $has ? $options->drop($student, $subject) : $options->pick($student, $subject, auth()->id()),
            $has
                ? __(':name has dropped :subject.', ['name' => $student->first_name, 'subject' => $subject->name])
                : __(':name takes :subject.', ['name' => $student->first_name, 'subject' => $subject->name]),
        );
    }

    /** Give one subject to everybody in the section who has not chosen yet. */
    public function giveRest(int $subjectId, StudentSubjectService $options): void
    {
        $subject = Subject::findOrFail($subjectId);
        $section = $this->section();

        if ($section === null && $this->schoolClass()->sections()->exists()) {
            $this->toastError(__('Choose one section first.'));

            return;
        }

        try {
            $given = $options->pickForRest($this->schoolClass(), $section, $subject, auth()->id());
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast(trans_choice(
            '{0}Everybody had already chosen.|{1}1 student now takes :subject.|[2,*]:count students now take :subject.',
            $given,
            ['count' => $given, 'subject' => $subject->name],
        ));
    }

    private function attempt(callable $change, string $done): void
    {
        try {
            $change();
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($done);
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::findOrFail($this->classId);
    }

    private function section(): ?Section
    {
        return $this->sectionId ? Section::find($this->sectionId) : null;
    }

    #[Layout('components.layouts.app')]
    public function render(StudentSubjectService $options)
    {
        $overview = $options->overview();
        $class = $this->classId ? SchoolClass::find($this->classId) : null;
        $sections = $class ? $class->sections()->wherePivot('is_active', true)->get() : collect();

        if ($this->sectionId && ! $sections->contains('id', $this->sectionId)) {
            $this->sectionId = null;
        }

        $offer = $class ? $options->optionsFor($class) : null;
        $roster = collect();

        if ($class) {
            $roster = $this->sectionId || $sections->isEmpty()
                ? $options->roster($class, $this->section())
                : $sections->flatMap(fn (Section $section) => $options->roster($class, $section)->map(fn ($row) => $row + ['section' => $section]));
        }

        // The setup rows bind the group name; read them back from what is saved.
        if ($offer) {
            $this->groupOf = $class->subjects->mapWithKeys(fn (Subject $s) => [$s->id => (string) ($s->pivot->option_group ?? '')])->all();
        }

        return view('livewire.academics.optional-subjects', [
            'overview' => $overview,
            'class' => $class,
            'sections' => $sections,
            'offer' => $offer,
            'roster' => $this->show === 'pending' ? $roster->where('done', false)->values() : $roster,
            'pendingCount' => $roster->where('done', false)->count(),
            'counts' => $class ? $options->counts($class, $this->section()) : [],
            'groupNames' => $options->groupNames(),
            'subjects' => $class ? $class->subjects()->wherePivot('is_active', true)->get() : collect(),
            'totals' => [
                'classes' => $overview->where('optional', '>', 0)->count(),
                'students' => $overview->sum('students'),
                'done' => $overview->sum('done'),
                'pending' => $overview->sum('pending'),
            ],
        ]);
    }
}
