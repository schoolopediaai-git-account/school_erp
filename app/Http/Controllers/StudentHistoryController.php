<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Models\Student;
use App\Services\StudentHistoryService;
use App\Support\Context\SchoolContext;
use App\Support\Printing\Letterhead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Student history on paper (owner, 2026-12-06): the same years as the
 * screen, from the same service, as a print view - Print, PDF (?pdf=1) and
 * Excel (?excel=1) from its bar (PrintablePdf::printView).
 *
 * The route's `can:students.history` lets the person in; whether they may
 * see this one student (a teacher: once in their class) is asked here. The
 * school scope on the binding keeps another school's student a 404.
 */
class StudentHistoryController extends Controller
{
    public function print(Student $student, StudentHistoryService $service): Response
    {
        abort_unless($service->canSee(auth()->user(), $student), 403, __('This student is not in your class.'));

        $student->loadMissing('family');
        $school = School::query()->find(app(SchoolContext::class)->schoolId());

        return Pdf::loadView('pdf.student-history', [
            'school' => $school,
            'letterhead' => Letterhead::lines($school),
            'letterheadImage' => Letterhead::for($school)['image'],
            'student' => $student,
            'history' => $service->history($student),
        ])
            ->setPaper('a4', 'portrait')
            ->printView(Str::slug('student history '.$student->fullName().' '.$student->admission_no).'.pdf');
    }
}
