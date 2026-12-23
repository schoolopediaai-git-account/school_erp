<?php

namespace App\Livewire\IdCards;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\EditsIdCardDesign;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\IdCardSetting;
use App\Models\Student;
use App\Services\IdCardService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Printing\IdCardLayout;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Academics → Student ID cards (M14-05).
 *
 * A class's cards - or one section's - on one sheet, or one student's card.
 * Anyone without a photograph is named, with a way to add it, and left out
 * of the print. The card beside is the card as it prints, in the design
 * set below it.
 *
 * Thin by ADR-002: every rule is IdCardService's.
 */
class StudentCards extends Component
{
    use EditsIdCardDesign, InteractsWithToasts, WithFileUploads;

    /** class: a class or section at once; one: one student. */
    #[Url(as: 'for')]
    public string $mode = 'class';

    #[Url(as: 'class')]
    public ?int $classId = null;

    #[Url(as: 'section')]
    public ?int $sectionId = null;

    #[Url(as: 'student')]
    public ?int $studentId = null;

    public string $search = '';

    public string $format = IdCardService::SHEET;

    public function mount(): void
    {
        $this->loadDesign();

        if ($this->studentId) {
            $this->mode = 'one';
        }
    }

    protected function cardType(): string
    {
        return IdCardSetting::STUDENT;
    }

    public function setMode(string $mode): void
    {
        $this->mode = $mode === 'one' ? 'one' : 'class';
    }

    public function updatedClassId(): void
    {
        $this->sectionId = null;
    }

    public function pick(int $id): void
    {
        $this->studentId = $id;
        $this->search = '';
    }

    #[Layout('components.layouts.app')]
    public function render(IdCardService $cards)
    {
        $session = app(SchoolContext::class)->sessionId();
        $roster = null;
        $preview = null;
        $problem = null;
        $scope = app(TeachingScope::class);
        $user = auth()->user();
        // A teacher: only students and classes they teach (TeachingScope).
        $picked = $this->studentId ? $scope->onStudents(Student::query(), $user)->find($this->studentId) : null;
        $classIds = $scope->classIds($user);

        if ($this->classId && $classIds !== null && ! in_array($this->classId, $classIds, true)) {
            $this->classId = null;
            $this->sectionId = null;
        }

        if ($this->mode === 'class' && $this->classId) {
            $roster = $cards->rosterOfClass($this->classId, $this->sectionId, $user);
            $first = $roster['ready']->first();
            $preview = $first ? ($cards->student($first)['cards'][0] ?? null) : null;
        }

        if ($this->mode === 'one' && $picked) {
            try {
                $set = $cards->student($picked);
                $preview = $set['cards'][0] ?? null;
                $problem = $preview ? null : __(':name has no photograph. Add one on the student’s record, then print.', ['name' => $picked->fullName()]);
            } catch (DomainRefusal $e) {
                $problem = $e->getMessage();
            }
        }

        $found = $this->mode === 'one' && mb_strlen(trim($this->search)) >= 2
            ? $scope->onStudents(Student::query(), $user)
                ->search(trim($this->search))
                ->whereIn('id', Enrollment::query()->where('academic_session_id', $session)->select('student_id'))
                ->orderBy('first_name')
                ->limit(8)
                ->get()
            : collect();

        $query = array_filter([
            'format' => $this->format,
            'student' => $this->mode === 'one' ? $this->studentId : null,
            'class' => $this->mode === 'class' ? $this->classId : null,
            'section' => $this->mode === 'class' ? $this->sectionId : null,
        ]);

        return view('livewire.id-cards.student-cards', [
            // A teacher picks only the classes and sections they teach.
            'classes' => app(ClassSectionOptions::class)->classes($user),
            'sections' => app(ClassSectionOptions::class)->sections($this->classId, $user),
            'roster' => $roster,
            'found' => $found,
            'picked' => $picked,
            'preview' => $preview,
            'problem' => $problem,
            'frame' => $cards->frame(IdCardSetting::STUDENT),
            'printUrl' => ($roster && $roster['ready']->isNotEmpty()) || ($this->mode === 'one' && $preview)
                ? route('students.id-cards.print', $query)
                : null,
            'count' => $this->mode === 'one' ? ($preview ? 1 : 0) : ($roster['ready'] ?? collect())->count(),
            'cardType' => IdCardSetting::STUDENT,
            'fieldLabels' => IdCardLayout::fieldLabels(IdCardSetting::STUDENT),
            'maxFields' => IdCardLayout::linesAt((float) $this->design['detail_size']),
            'detailSizes' => IdCardLayout::detailSizeLabels(),
            'nameSizes' => IdCardLayout::nameSizeLabels(),
            'guide' => $this->guideSteps(),
            'designGuide' => $this->designGuideSteps(),
        ])->title(__('Student ID cards'));
    }

    /**
     * The page's "Show me how" walk-through. A step whose thing is not on
     * screen - the no-photo list before a class is picked, Print before there
     * is a card - is skipped by x-guide; a step about a button the role does
     * not have is left out here.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function guideSteps(): array
    {
        return [
            ['target' => '[data-guide="card-mode"]', 'title' => __('Whose cards?'), 'body' => __('Press A class or section to print cards for a whole class. Press One student to print just one card.')],
            ['target' => '[data-guide="card-which"]', 'title' => __('Pick the class'), 'body' => __('Choose the Class, and a Section if you want only one. For one student, type the name or admission number and press their name in the list.')],
            ['target' => '[data-guide="card-missing"]', 'title' => __('No photo, no card'), 'body' => __('These students have no photo, so their cards are not printed. Press Add photo to open the student’s record, add the photo there, then print again.')],
            ['target' => '[data-guide="card-preview"]', 'title' => __('How the card looks'), 'body' => __('This is the card exactly as it prints. For a class, it shows the first student’s card.')],
            ['target' => '[data-guide="card-design"]', 'title' => __('Card design'), 'body' => __('This box shows the text sizes and the details printed on every card.')],
            ...(Gate::allows('students.id-cards:edit') ? [
                ['target' => '[data-guide="design-open"]', 'title' => __('Change size & design'), 'body' => __('Press Change size & design to choose the details, the text size, the colour and the signature. Press Close when you are done.')],
            ] : []),
            ['target' => '[data-guide="card-print-on"]', 'title' => __('Print on'), 'body' => __('A4 sheet prints 9 cards on one page, to cut out. Card printer prints one card on each page, for a card printer.')],
            ['target' => '[data-guide="card-print"]', 'title' => __('Print'), 'body' => __('Press the Print button. The cards open in a new tab, ready to print. Students without a photo are left out.')],
        ];
    }

    /**
     * The design panel's own walk-through, once Change size & design is open.
     *
     * @return list<array{target?: string, title: string, body: string}>
     */
    private function designGuideSteps(): array
    {
        return [
            ['target' => '[data-guide="design-fields"]', 'title' => __('What prints under the name'), 'body' => __('Tick a detail to print it, untick it to take it off. Press ↑ or ↓ to change the order. Only as many lines as fit are printed.')],
            ['target' => '[data-guide="design-sizes"]', 'title' => __('Text size'), 'body' => __('Choose the Details text size and the Name text size. Bigger text is easier to read, but fewer lines fit.')],
            ['target' => '[data-guide="design-look"]', 'title' => __('Colour and words'), 'body' => __('Pick the card’s Colour. Type who signs it in Signed by, and the Validity line, like Valid till March 2027.')],
            ['target' => '[data-guide="design-signature"]', 'title' => __('Signature'), 'body' => __('Press Add a scanned signature to upload a picture of the signature. It prints on every card.')],
            ...(Gate::allows('students.id-cards:delete') ? [
                ['target' => '[data-guide="design-signature"]', 'title' => __('Remove signature'), 'body' => __('Press Remove signature to take it off the cards. You can add a new one after that.')],
            ] : []),
            ['target' => '[data-guide="design-open"]', 'title' => __('Saved as you go'), 'body' => __('Every change is saved at once and is used on every card from now on. Press Close when you are done.')],
        ];
    }
}
