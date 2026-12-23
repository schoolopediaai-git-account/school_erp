<?php

namespace App\Livewire\Students;

use App\Livewire\Students\Concerns\FiltersClassAndSection;
use App\Models\SchoolClass;
use App\Services\IncompleteDataService;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\Students\MissingFields;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Students -> Incomplete data: one table, a row per detail and a column per
 * class, each cell the number of students on this session's roll in that
 * class who lack it. Every number opens those students (MissingData), where
 * the gaps are filled in.
 *
 * Thin (ADR-002): the counting is IncompleteDataService's, the list of
 * details MissingFields'.
 */
class IncompleteData extends Component
{
    use FiltersClassAndSection;

    #[Url]
    public ?int $class = null;

    /** A section of the chosen class; none until a class is picked. */
    #[Url]
    public ?int $section = null;

    public function mount(): void
    {
        abort_unless(Gate::allows('students.incomplete'), 403);
        // A parent sees their own children, never a class: this page is a
        // count of whole classes, so it is not theirs whatever they are given.
        abort_if(self::isParent(), 403);

        $this->keepFiltersInScope();
    }

    public function clearFilters(): void
    {
        $this->reset(['class', 'section']);
    }

    public static function isParent(): bool
    {
        $user = auth()->user();

        return app(ParentScope::class)->isParent($user) && ! app(TeachingScope::class)->seesEverything($user);
    }

    #[Layout('components.layouts.app')]
    public function render(IncompleteDataService $incomplete)
    {
        $classes = $this->classOptions();
        $counts = $incomplete->counts(auth()->user(), $this->class, $this->section);
        $onRoll = $incomplete->rollCounts(auth()->user(), $this->class, $this->section);

        // The columns: the class chosen, or every class this person may see
        // that has somebody on its roll - an empty class is a column of
        // noughts that only pushes the Total off the screen.
        $columns = $this->class
            ? array_intersect_key($classes, [$this->class => true])
            : array_intersect_key($classes, array_filter($onRoll));

        return view('livewire.students.incomplete-data', [
            'classes' => $classes,
            'sections' => $this->sectionOptions(),
            'columns' => $columns,
            'fields' => MissingFields::options(),
            'counts' => $counts,
            'onRoll' => $onRoll,
            // Headings are the short code (VI, NUR), so twelve classes fit
            // across; the full name is on the heading's title.
            'codes' => SchoolClass::query()->whereKey(array_keys($columns))->pluck('code', 'id')->all(),
            'teachesOnly' => ! app(TeachingScope::class)->seesEverything(auth()->user()),
            'guide' => $this->guideSteps(),
        ]);
    }

    /**
     * The "Show me how" walk-through. The table and its numbers are not on
     * screen while nobody is on the roll; those balloons are then skipped.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            [
                'title' => __('Details still missing'),
                'body' => __('This page counts the students whose record lacks a detail, like a phone number or a blood group. Use it to find gaps and fill them.'),
            ],
            [
                'target' => '[data-guide="filters"]',
                'title' => __('Pick a class'),
                'body' => __('Choose a Class, then a Section, to count only those students. Clear shows every class again.'),
            ],
            [
                'target' => '[data-guide="table"]',
                'title' => __('Read the table'),
                'body' => __('Each row is one detail and each column is a class. On roll shows how many students the class has; Complete means no one is missing that detail.'),
            ],
            [
                'target' => '[data-guide="count"]',
                'title' => __('Fill in the gaps'),
                'body' => __('Click a number to see those students. Type the missing detail there and save it.'),
            ],
            [
                'target' => '[data-guide="students"]',
                'title' => __('Back to the list'),
                'body' => __('Students takes you back to the full student list.'),
            ],
        ];
    }
}
