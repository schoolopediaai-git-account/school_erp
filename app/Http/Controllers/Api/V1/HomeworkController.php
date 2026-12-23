<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\HomeworkDoneRequest;
use App\Http\Requests\Api\HomeworkRequest;
use App\Http\Resources\HomeworkResource;
use App\Models\Homework;
use App\Models\Student;
use App\Services\HomeworkService;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Homework on the app (M06-01): a teacher sets it from a phone, a parent
 * reads their children's.
 *
 * Who may see which homework, and who may set it where, is **HomeworkService's**
 * answer, not a filter written here: the Homework screen and this endpoint ask
 * the same methods, so a parent cannot read another section's homework
 * through whichever surface was written last (ADR-002, G-3).
 *
 * Changing homework is `POST /homework/{id}`, not PUT: a file travels as
 * multipart, and PHP does not read a multipart body on a PUT.
 */
class HomeworkController extends Controller
{
    /** The fields a change may carry; one left out keeps what it was. */
    private const FIELDS = ['school_class_id', 'section_id', 'subject_id', 'title', 'description', 'assigned_on', 'due_on', 'link_url'];

    public function __construct(private readonly HomeworkService $homework) {}

    /**
     * What the app draws its screen with: the classes this person may set
     * homework to (staff), or the children to switch between (a parent).
     */
    public function form(Request $request): JsonResponse
    {
        $user = $request->user();
        $classes = $this->homework->classOptions($user);

        return response()->json([
            'data' => [
                // classOptions is empty for a parent, so a parent never gets
                // an Assign button whatever is ticked for them.
                'can_assign' => $user->tokenCan('homework.view:add') && $classes !== [],
                'classes' => $classes,
                'children' => $this->homework->children($user),
                'max_attachment_kb' => Homework::MAX_ATTACHMENT_KB,
                'attachment_types' => array_values(Homework::ATTACHMENT_MIMES),
            ],
        ]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $list = $this->homework->query($request->user(), [
            'school_class_id' => $request->query('class_id'),
            'section_id' => $request->query('section_id'),
            'subject_id' => $request->query('subject_id'),
            'student_id' => $request->query('student_id'),
            'search' => $request->query('search'),
            // ?pending=1: only what is still to do, by the same rule as the
            // children's pending_count (the parent home's "Homework due").
            'pending' => $request->boolean('pending'),
        ])
            // Bounded, like every list here: a phone never gets the whole year.
            ->paginate(max(1, min((int) $request->query('per_page', 20), 50)))
            ->withQueryString();

        return HomeworkResource::collection($list);
    }

    public function show(Request $request, Homework $homework): JsonResource
    {
        // Another section's homework does exist; this person is simply not
        // who it was set for - a refusal, as with a notice, not a 404.
        if (! $this->homework->sees($request->user(), $homework)) {
            throw new DomainRefusal(__('That homework was not set for you.'));
        }

        return new HomeworkResource($this->homework->query($request->user())->findOrFail($homework->id));
    }

    public function store(HomeworkRequest $request): JsonResponse
    {
        $saved = $this->homework->save($request->user(), $request->only(self::FIELDS), $request->file('attachment'));

        return response()->json([
            'message' => __('Homework set.'),
            'data' => (new HomeworkResource($saved))->resolve($request),
        ], 201);
    }

    /**
     * A change. Only what is sent changes: a field left out keeps its value,
     * so the app may send just the title. Send a field empty to clear it, and
     * `remove_attachment=1` to take the file off.
     */
    public function update(HomeworkRequest $request, Homework $homework): JsonResponse
    {
        $data = $request->only(self::FIELDS);

        foreach (self::FIELDS as $field) {
            if (! $request->exists($field)) {
                $value = $homework->getAttribute($field);
                $data[$field] = $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
            }
        }

        $data['remove_attachment'] = $request->boolean('remove_attachment');

        $saved = $this->homework->save($request->user(), $data, $request->file('attachment'), $homework);

        return response()->json([
            'message' => __('Homework saved.'),
            'data' => (new HomeworkResource($saved))->resolve($request),
        ]);
    }

    /** Remove is a soft delete (HomeworkService::delete). */
    public function destroy(Request $request, Homework $homework): JsonResponse
    {
        $this->homework->delete($request->user(), $homework);

        return response()->json(['message' => __('Homework removed.')]);
    }

    // ----------------------------------------------------------------- done

    /**
     * A parent marks it done for one child. Marking again is harmless - the
     * same answer, and the teacher is not told twice.
     */
    public function done(HomeworkDoneRequest $request, Homework $homework): JsonResponse
    {
        $this->homework->markDone($request->user(), $homework, $this->student($request));

        return response()->json([
            'message' => __('Marked as done.'),
            'data' => (new HomeworkResource($this->fresh($request, $homework)))->resolve($request),
        ]);
    }

    public function undo(HomeworkDoneRequest $request, Homework $homework): JsonResponse
    {
        $this->homework->undoDone($request->user(), $homework, $this->student($request));

        return response()->json([
            'message' => __('Marked as not done.'),
            'data' => (new HomeworkResource($this->fresh($request, $homework)))->resolve($request),
        ]);
    }

    /** Staff: who in the section has done it, by roll number. */
    public function doneList(Request $request, Homework $homework): JsonResponse
    {
        $list = $this->homework->doneList($request->user(), $homework);

        return response()->json([
            'data' => array_map(fn (array $row) => [
                'student_id' => $row['student_id'],
                'name' => $row['name'],
                'roll_no' => $row['roll_no'],
                'done' => $row['done'],
                'marked_at' => $row['marked_at']?->toIso8601String(),
                'marked_by' => $row['marked_by'],
            ], $list['rows']),
            'meta' => ['done' => $list['done'], 'total' => $list['total']],
        ]);
    }

    private function student(HomeworkDoneRequest $request): Student
    {
        $student = Student::query()->find($request->integer('student_id'));

        if (! $student) {
            throw DomainRefusal::forField('student_id', __('That child is not on the school’s roll.'));
        }

        return $student;
    }

    /** The homework as this person's list shows it, with the child's mark as it now is. */
    private function fresh(Request $request, Homework $homework): Homework
    {
        return $this->homework->query($request->user(), ['student_id' => $request->integer('student_id')])->find($homework->id)
            ?? $homework->load(['schoolClass', 'section', 'subject', 'createdBy.staff.photo']);
    }
}
