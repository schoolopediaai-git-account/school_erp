<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\StudentResource;
use App\Http\Resources\SubjectResource;
use App\Models\Student;
use App\Services\StudentSubjectService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Students, read (M03-12).
 *
 * The filters are the list screen's filters, run through the **model's own
 * scopes** - `search()` is the same scope StudentList uses, so a term that
 * finds a child on the screen finds the same child here. Nothing about who a
 * student is is decided in this file.
 */
class StudentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $students = Student::query()
            ->search($request->query('q'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('class'), fn ($q) => $q->whereHas('currentEnrollment.schoolClass',
                fn ($c) => $c->where('code', $request->query('class'))))
            ->when($request->filled('section'), fn ($q) => $q->whereHas('currentEnrollment.section',
                fn ($c) => $c->where('name', $request->query('section'))))
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            // A client that asks for ten thousand rows gets a hundred: an
            // unbounded page is how one phone on a slow line takes the server
            // down for the school.
            ->paginate(min((int) $request->query('per_page', 50), 100))
            ->withQueryString();

        return StudentResource::collection($students);
    }

    public function show(Student $student): JsonResource
    {
        return new StudentResource($student->load([
            'currentEnrollment.schoolClass', 'currentEnrollment.section', 'family',
            'familyMembers.currentEnrollment.schoolClass', 'familyMembers.currentEnrollment.section',
        ]));
    }

    /**
     * What this child actually studies: the class core plus their own
     * choices, from the one method that knows (StudentSubjectService), never
     * the class list alone.
     */
    public function subjects(Student $student, StudentSubjectService $subjects): AnonymousResourceCollection
    {
        return SubjectResource::collection($subjects->subjectsFor($student));
    }
}
