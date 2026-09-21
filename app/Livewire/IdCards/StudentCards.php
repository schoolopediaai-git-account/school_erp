<?php

namespace App\Livewire\IdCards;

use App\Exceptions\DomainRefusal;
use App\Livewire\Concerns\EditsIdCardDesign;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Enrollment;
use App\Models\IdCardSetting;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Services\IdCardService;
use App\Support\Context\SchoolContext;
use App\Support\Printing\IdCardLayout;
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
        $picked = $this->studentId ? Student::query()->find($this->studentId) : null;

        if ($this->mode === 'class' && $this->classId) {
            $roster = $cards->rosterOfClass($this->classId, $this->sectionId);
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
            ? Student::query()
                ->search(trim($this->search))
                ->whereIn('id', Enrollment::query()->where('academic_session_id', $session)->select('student_id'))
                ->orderBy('first_name')
                ->limit(8)
                ->get()
            : collect();

        $sections = $this->classId
            ? Section::query()
                ->whereIn('id', Enrollment::query()->where('academic_session_id', $session)->where('school_class_id', $this->classId)->whereNotNull('section_id')->select('section_id'))
                ->orderBy('name')
                ->pluck('name', 'id')
                ->all()
            : [];

        $query = array_filter([
            'format' => $this->format,
            'student' => $this->mode === 'one' ? $this->studentId : null,
            'class' => $this->mode === 'class' ? $this->classId : null,
            'section' => $this->mode === 'class' ? $this->sectionId : null,
        ]);

        return view('livewire.id-cards.student-cards', [
            'classes' => SchoolClass::query()->ordered()->get(),
            'sections' => $sections,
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
        ])->title(__('Student ID cards'));
    }
}
