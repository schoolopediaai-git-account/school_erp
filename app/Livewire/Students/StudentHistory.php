<?php

namespace App\Livewire\Students;

use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Result;
use App\Models\Student;
use App\Services\StudentHistoryService;
use App\Support\Access\TeachingScope;
use App\Support\License\LicenseModules;
use Illuminate\Support\Facades\Gate;
use Insidedigit\ErpLicence\License;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Students -> Student history (owner, 2026-12-06): find a student of any
 * year - one who took a TC or left without one too - and read their whole
 * time in the school, year by year: class and promotion, results, fees,
 * attendance and certificates.
 *
 * Holds the search and the chosen student; every figure comes from
 * StudentHistoryService, which the print view reads as well. `?student=`
 * opens a student straight away, so other pages can link here.
 */
class StudentHistory extends Component
{
    use InteractsWithToasts;

    public const ABILITY = 'students.history';

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'student', except: null)]
    public ?int $studentId = null;

    public function mount(): void
    {
        abort_unless(Gate::allows(self::ABILITY), 403);

        if ($this->studentId !== null) {
            $this->chosen();
        }
    }

    /** Open one student from the search list. */
    public function choose(int $id): void
    {
        abort_unless(Gate::allows(self::ABILITY), 403);

        $student = Student::query()->find($id);

        if ($student === null || ! app(StudentHistoryService::class)->canSee(auth()->user(), $student)) {
            $this->toastError(__('This student is not in your class.'));

            return;
        }

        $this->studentId = $student->id;
        $this->search = '';
    }

    /** Back to the search. */
    public function clear(): void
    {
        $this->reset(['studentId', 'search']);
    }

    /** The chosen student, or a 403 when this person may not see them. */
    private function chosen(): ?Student
    {
        if ($this->studentId === null) {
            return null;
        }

        $student = Student::query()->with(['family', 'photo'])->find($this->studentId);
        abort_if($student === null, 404);
        abort_unless(app(StudentHistoryService::class)->canSee(auth()->user(), $student), 403, __('This student is not in your class.'));

        return $student;
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $service = app(StudentHistoryService::class);
        $student = $this->chosen();
        $user = auth()->user();
        $disabled = app(License::class)->current()->disabledModules();

        return view('livewire.students.student-history', [
            'matches' => $student === null ? $service->search($this->search, $user) : collect(),
            'student' => $student,
            'history' => $student ? $service->history($student) : null,
            // A block whose module the licence switched off is left out.
            'showFees' => ! LicenseModules::isOff('fees.dues', $disabled),
            'showResults' => ! LicenseModules::isOff('exams.results', $disabled),
            'showAttendance' => ! LicenseModules::isOff('attendance.mark', $disabled),
            'showCertificates' => ! LicenseModules::isOff('students.tc', $disabled),
            // Each print link only for someone its own page lets print it.
            'canCard' => fn (Result $result, int $sessionId) => Gate::allows('exams.results')
                && app(TeachingScope::class)->allowsRecord($user, (int) $result->student_id, (int) $result->school_class_id, $result->section_id, $sessionId),
            'canReceipt' => Gate::allows('fees.collect'),
            'canTc' => Gate::allows('students.tc'),
            'canCc' => Gate::allows('students.character'),
        ]);
    }
}
