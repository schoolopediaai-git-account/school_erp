<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ListsScopedClasses;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AdmitStudentRequest;
use App\Http\Resources\StudentResource;
use App\Http\Resources\SubjectResource;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\DistrictService;
use App\Services\StudentService;
use App\Services\StudentSubjectService;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Students: the list, one child, and admitting one from a phone.
 *
 * The filters are the list screen's filters, run through the **model's own
 * scopes** - `search()` is the same scope StudentList uses, so a term that
 * finds a child on the screen finds the same child here. Nothing about who a
 * student is is decided in this file.
 */
class StudentController extends Controller
{
    use ListsScopedClasses;

    public function index(Request $request): AnonymousResourceCollection
    {
        // A teacher's phone lists only the classes they teach (TeachingScope).
        // Only students enrolled in the session picked in the top bar, as on
        // the Students screen (owner, 2026-12-06).
        $sessionId = app(SchoolContext::class)->sessionId();
        $students = app(TeachingScope::class)->onStudents(Student::query(), $request->user())
            ->whereHas('enrollments', fn ($e) => $e->where('academic_session_id', $sessionId))
            ->search($request->query('q'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            // LWTC students (left without a TC) are off the list, as on the
            // Students screen, unless ?status=LWTC asks for them.
            ->when(! $request->filled('status'), fn ($q) => $q->where('status', '!=', 'LWTC'))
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

    /**
     * GET /students/filters - what the list may be narrowed by: Class, then
     * Section, as two pickers. Only the classes and sections this person may
     * see (ListsScopedClasses) - a teacher's own class-teacher sections, the
     * whole school for the office - rather than the day's "still to mark"
     * list, which is a different question.
     */
    public function filters(Request $request): JsonResponse
    {
        return response()->json([
            'data' => ['classes' => $this->scopedClasses($request->user())],
        ]);
    }

    /**
     * Admit a child (M03-13).
     *
     * **This is the admission form's own save**, not a second one: the rules
     * are StudentRequest's and the writing is StudentService::admit - the
     * record, the enrolment and the guardians in one transaction, with the
     * admission number decided under a lock. A phone cannot invent a rule the
     * desk does not have, because there is no rule in here (ADR-002, G-3).
     *
     * The phone sends the short admission - who the child is, which class,
     * their parents and where they live. Everything it leaves out is left
     * alone for the office to fill on the web (AdmitStudentRequest).
     */
    public function store(AdmitStudentRequest $request, StudentService $students): JsonResponse
    {
        $data = $request->validated();

        // A class this person may not teach is not a class they may admit
        // into - the same answer the register and the list give.
        abort_unless(
            app(TeachingScope::class)->allowsSection($request->user(), (int) $data['school_class_id'], isset($data['section_id']) ? (int) $data['section_id'] : null),
            403,
            __('This is not a class you teach.'),
        );

        $student = $students->admit($data, $request->user()->id);

        return response()->json([
            'message' => __('Student admitted.'),
            'data' => (new StudentResource($student->load([
                'currentEnrollment.schoolClass', 'currentEnrollment.section',
            ])))->resolve($request),
        ], 201);
    }

    /**
     * What the admission form has to offer: the classes this person may admit
     * into with the sections each actually runs, the school's own
     * vocabularies for the few fields a phone asks for, and the number this
     * admission would carry.
     *
     * Every list is the school's (Settings -> Lists, the class master), never
     * one written into a client - a school that adds a category sees it on
     * the phone without a release (ADR-017).
     */
    public function form(Request $request, StudentService $students, LookupCatalogue $catalogue): JsonResponse
    {
        $scope = app(TeachingScope::class);
        $classIds = $scope->classIds($request->user());

        $classes = SchoolClass::query()
            ->where('is_active', true)
            ->when($classIds !== null, fn ($q) => $q->whereKey($classIds ?: [0]))
            ->with('sections')
            ->ordered()
            ->get();

        return response()->json([
            'data' => [
                // A preview, and it says so: the number is only decided, under
                // a lock, when the admission is saved.
                'admission_no_preview' => $students->previewNextAdmissionNumber(),
                'admission_date' => now()->toDateString(),
                'classes' => $classes->map(fn (SchoolClass $class) => [
                    'id' => $class->id,
                    'code' => $class->code,
                    'name' => $class->name,
                    // Only the sections the class runs, and only the ones
                    // this person may take. Empty is a real answer.
                    'sections' => $class->sections
                        ->where('pivot.is_active', true)
                        ->filter(fn ($section) => $scope->allowsSection($request->user(), $class->id, $section->id))
                        ->map(fn ($section) => ['id' => $section->id, 'name' => $section->name])
                        ->values()
                        ->all(),
                ])->all(),
                'lists' => [
                    'admission_type' => self::choices($catalogue->options('admission_type')),
                    'gender' => self::choices($catalogue->options('gender')),
                    'category' => self::choices($catalogue->options('category')),
                    'blood_group' => self::choices($catalogue->options('blood_group')),
                    'state' => self::choices($catalogue->options('state')),
                    'relationship' => self::choices($catalogue->options('relationship')),
                    // Only the boards this school offers (School details).
                    'board' => self::choices(app(SchoolContext::class)->school()?->offeredBoards() ?? []),
                ],
                'defaults' => [
                    'admission_type_code' => $catalogue->firstMappedTo('admission_type', 'NEW'),
                    'nationality' => 'IN',
                    'status_code' => $catalogue->firstMappedTo('student_status', 'ACTIVE'),
                    'board_code' => app(SchoolContext::class)->school()?->board,
                    // Most schools call the father first; one tap changes it.
                    'emergency_source' => 'FATHER',
                ],
            ],
        ]);
    }

    /**
     * The districts of one state, for the admission's district choice:
     * `?state=WB`. The list's own and the school's additions, by name - the
     * same list the web form offers (DistrictService::optionsFor). Empty for
     * a missing or unknown state, which is a real answer, not an error.
     */
    public function districts(Request $request, DistrictService $districts): JsonResponse
    {
        $options = $districts->optionsFor($request->string('state')->toString() ?: null);

        return response()->json([
            'data' => collect($options)
                ->map(fn (string $name, int $id) => ['id' => $id, 'name' => $name])
                ->values()
                ->all(),
        ]);
    }

    /**
     * A lookup as a list rather than a map: JSON objects have no order a
     * client can rely on, and the order these are in is the school's.
     *
     * @param  array<string, string>  $options
     * @return list<array{code: string, label: string}>
     */
    private static function choices(array $options): array
    {
        return collect($options)
            ->map(fn (string $label, string $code) => ['code' => $code, 'label' => $label])
            ->values()
            ->all();
    }

    public function show(Request $request, Student $student): JsonResource
    {
        app(TeachingScope::class)->authorizeStudent($request->user(), $student);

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
    public function subjects(Request $request, Student $student, StudentSubjectService $subjects): AnonymousResourceCollection
    {
        app(TeachingScope::class)->authorizeStudent($request->user(), $student);

        return SubjectResource::collection($subjects->subjectsFor($student));
    }

    /**
     * The child's photograph, for a bearer token - a teacher of their class,
     * or their parent (TeachingScope hands a parent to ParentScope). A private
     * document, so never a public address; the app puts the token on the
     * request (PersonPhoto).
     */
    public function photo(Request $request, Student $student): StreamedResponse
    {
        app(TeachingScope::class)->authorizeStudent($request->user(), $student);

        $document = $student->photo;

        abort_unless($document !== null && Storage::disk($document->disk)->exists($document->path), 404, __('No photograph has been uploaded for this student.'));

        return Storage::disk($document->disk)->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, max-age=3600'],
        );
    }
}
