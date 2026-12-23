<?php

namespace App\Livewire\Academics;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Services\StudentSubjectService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;

/**
 * Optional subjects, student by student (owner, 2026-12-02). Two tabs over
 * one Class and Section filter:
 *
 *  - Assign: a section's students, each with a dropdown of tick boxes - one or
 *    more subjects, saved as it is ticked.
 *  - Assigned list: the students who have an optional subject, and which, of a
 *    section or the whole class. Read only.
 *
 * Which subjects are optional is set on Settings -> Subjects (Subject type).
 */
class OptionalSubjects extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'section')]
    public ?int $sectionId = null;

    /** assign | list */
    #[Url(as: 'tab', except: 'assign')]
    public string $tab = 'assign';

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);

        $this->tab = in_array($this->tab, ['assign', 'list'], true) ? $this->tab : 'assign';
        $options = app(ClassSectionOptions::class);

        if ($this->classId && ! isset($options->classes(auth()->user())[$this->classId])) {
            $this->classId = null;
        }

        if ($this->sectionId && ! isset($options->sections($this->classId, auth()->user())[$this->sectionId])) {
            $this->sectionId = null;
        }
    }

    public function updatedClassId(): void
    {
        $this->sectionId = null;
    }

    public function openTab(string $tab): void
    {
        $this->tab = $tab === 'list' ? 'list' : 'assign';
    }

    // --------------------------------------------------------- their choices

    /** One tick in a student's dropdown, saved at once. In a group the new one takes the old one's place. */
    #[Can('academics.optionals:edit')]
    public function setSubject(int $studentId, int $subjectId, bool $on, StudentSubjectService $options): void
    {
        $row = $this->roster($options)->first(fn (array $row) => $row['student']->id === $studentId);

        // Not on the section on screen, or the section does not offer it.
        if ($row === null || ! in_array($subjectId, $row['offered'], true)) {
            return;
        }

        $subject = Subject::findOrFail($subjectId);

        try {
            $on ? $options->pick($row['student'], $subject, auth()->id()) : $options->drop($row['student'], $subject);
        } catch (RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toast($on
            ? __(':name takes :subject.', ['name' => $row['student']->first_name, 'subject' => $subject->name])
            : __(':name has dropped :subject.', ['name' => $row['student']->first_name, 'subject' => $subject->name]));
    }

    private function schoolClass(): SchoolClass
    {
        abort_unless(isset(app(ClassSectionOptions::class)->classes(auth()->user())[(int) $this->classId]), 403);

        return SchoolClass::findOrFail($this->classId);
    }

    /**
     * The filter says enough: a class and section to assign (or a class that
     * has no sections); a class is enough for the list.
     */
    private function ready(): bool
    {
        if (! $this->classId) {
            return false;
        }

        return $this->tab === 'list' || $this->sectionId || ! $this->schoolClass()->sections()->wherePivot('is_active', true)->exists();
    }

    /** @return Collection<int, array<string, mixed>> the students on screen: a section's, or the class's on the list */
    private function roster(StudentSubjectService $options): Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        $scope = app(TeachingScope::class);

        if (! $this->sectionId) {
            // The whole class, less the sections this person may not see.
            return $options->roster($this->schoolClass(), null)
                ->filter(fn (array $row) => $scope->allowsSection(auth()->user(), (int) $this->classId, $row['enrollment']->section_id))
                ->values();
        }

        abort_unless($scope->allowsSection(auth()->user(), (int) $this->classId, $this->sectionId), 403);

        return $options->roster($this->schoolClass(), Section::findOrFail($this->sectionId));
    }

    /** @return Collection<int, int> the optional subjects a student takes now */
    private function taken(array $row): Collection
    {
        return collect($row['choices'])->pluck('subject_id')->intersect($row['offered'])->values();
    }

    #[Layout('components.layouts.app')]
    public function render(StudentSubjectService $options)
    {
        $lists = app(ClassSectionOptions::class);
        $class = $this->classId ? $this->schoolClass() : null;
        $ready = $this->ready();
        $roster = $this->roster($options)->map(fn (array $row) => $row + ['taken' => $this->taken($row)->all()]);
        $offer = $ready ? $options->optionsFor($class, $this->sectionId)['optional'] : collect();

        return view('livewire.academics.optional-subjects', [
            'classOptions' => $lists->classes(auth()->user()),
            'sectionOptions' => $lists->sections($this->classId, auth()->user()),
            'class' => $class,
            'ready' => $ready,
            // Only what the section on screen is taught.
            'optional' => $offer,
            'roster' => $this->tab === 'list' ? $roster->filter(fn (array $row) => $row['taken'] !== [])->values() : $roster,
            'sectionNames' => Section::query()->pluck('name', 'id'),
            // A Stream column where the class has streams this year (XI and
            // XII): any of its students given one - never a class name.
            'showStream' => $class !== null && Enrollment::query()
                ->where('academic_session_id', app(SchoolContext::class)->sessionId())
                ->where('school_class_id', $class->id)
                ->whereNotNull('stream_id')
                ->exists(),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" walk-through. What shows only once a class and a
     * section are picked is skipped before that, and somebody who may only
     * look is not told about assigning or the set-up.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        $canEdit = Gate::allows('academics.optionals:edit');

        return [
            [
                'title' => __('Optional subjects'),
                'body' => __('Some subjects are taken only by the students who choose them. This page shows who takes which one.'),
            ],
            [
                'target' => '[data-guide="pick"]',
                'title' => __('Pick Class and Section'),
                'body' => __('Choose the class, then the section. Its students show below.'),
            ],
            [
                'target' => '[data-guide="picks"]',
                'title' => __('The students'),
                'body' => $canEdit
                    ? __('Open the dropdown beside a student and tick one or more subjects. Each tick saves at once.')
                    : __('Each row is one student, with the optional subjects they take.'),
            ],
            [
                'target' => '[data-guide="tab-list"]',
                'title' => __('Assigned list'),
                'body' => __('Open this tab to see which student has which optional subject. Leave Section empty to see the whole class.'),
            ],
            [
                'target' => '[data-guide="subjects-link"]',
                'title' => __('All subjects'),
                'body' => __('Press Subjects to make a subject optional: edit it and pick Optional subject.'),
            ],
        ];
    }
}
