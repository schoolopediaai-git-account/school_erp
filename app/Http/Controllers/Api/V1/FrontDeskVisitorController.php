<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\GateVisitorRequest;
use App\Http\Resources\VisitorResource;
use App\Models\Staff;
use App\Models\Visitor;
use App\Services\VisitorService;
use App\Support\Academics\ClassSectionOptions;
use App\Support\Lookups\LookupCatalogue;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The visitor book on the gate app (gate visitor, owner 2026-11-11): who is
 * inside, today's visits, writing a visitor in with a photo, and marking
 * them out - the same VisitorService the Visitor book page calls, so a
 * visitor written at the gate is on the page at once and the other way
 * round.
 *
 * Reading is frontdesk.visitors, writing in its Add, marking out its Edit
 * (routes/api.php). A visit is looked up through the school scope: another
 * school's id is a 404.
 */
class FrontDeskVisitorController extends Controller
{
    private const TABS = [VisitorService::TAB_INSIDE, VisitorService::TAB_TODAY];

    /** @var array<int|string, mixed> what a Visitor line shows */
    private const LOADS = [
        'visitorType:id,code,name',
        'purpose:id,code,name',
        'meetStaff:id,first_name,middle_name,last_name',
        'meetStaff.photo',
        'student:id,first_name,middle_name,last_name,is_rte,concession_type_id',
        'student.currentEnrollment.schoolClass:id,name',
        'student.currentEnrollment.section:id,name',
        'createdBy:id,name',
        'academicSession:id,name',
    ];

    public function __construct(private readonly VisitorService $visitors) {}

    /**
     * ?tab=inside|today (inside by default), ?q= name or mobile, paged.
     *
     * The today tab takes a date range too (owner 2026-11-11): ?from=&to=
     * (Y-m-d, school dates, up to today, at most a year). Without them it is
     * today. `range` says which dates were listed and how many visits.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $today = $this->visitors->today();
        $range = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:from'],
        ], [
            'from.before_or_equal' => __('The from date cannot be after today.'),
            'to.before_or_equal' => __('The to date cannot be after today.'),
            'to.after_or_equal' => __('The to date cannot be before the from date.'),
        ]);
        $from = (string) ($range['from'] ?? $range['to'] ?? $today);
        $to = (string) ($range['to'] ?? $today);

        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw ValidationException::withMessages(['from' => __('Pick at most one year of dates.')]);
        }

        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : VisitorService::TAB_INSIDE;
        $counts = $this->visitors->counts();
        $search = (string) $request->query('q', '');

        $query = $tab === VisitorService::TAB_TODAY
            ? $this->visitors->browse(VisitorService::TAB_ALL, $search)->whereBetween('visited_on', [$from, $to])
            : $this->visitors->browse($tab, $search);

        $rows = $query->with(self::LOADS)
            ->paginate(max(1, min((int) $request->query('per_page', 20), 50)))
            ->withQueryString();

        return VisitorResource::collection($rows)->additional([
            'counts' => [
                VisitorService::TAB_INSIDE => $counts[VisitorService::TAB_INSIDE],
                VisitorService::TAB_TODAY => $counts[VisitorService::TAB_TODAY],
            ],
            'range' => [
                'from' => $from,
                'to' => $to,
                'is_today' => $from === $today && $to === $today,
                'count' => Visitor::query()->whereBetween('visited_on', [$from, $to])->count(),
            ],
        ]);
    }

    /** Everything the "Visitor in" form picks from. */
    public function formOptions(LookupCatalogue $lookups, ClassSectionOptions $classes): JsonResponse
    {
        $list = fn (string $type) => array_map(
            fn (string $code, string $label) => ['id' => (int) $lookups->find($type, $code), 'code' => $code, 'label' => $label],
            array_keys($lookups->options($type)),
            array_values($lookups->options($type)),
        );

        $staff = Staff::query()
            ->whereIn('id', array_keys($this->visitors->staffOptions()))
            ->orderBy('first_name')->orderBy('last_name')
            ->get();

        return response()->json([
            'visitor_types' => array_map(
                fn (array $row) => [...$row, 'is_parent' => $this->visitors->isParentType($row['code'])],
                $list('visitor_type'),
            ),
            'purposes' => $list('visit_purpose'),
            'staff' => $staff->map(fn (Staff $s) => [
                'id' => (int) $s->id,
                'name' => $s->fullName(),
                'designation' => $s->designation_id ? $lookups->label((int) $s->designation_id) : null,
            ])->values(),
            'classes' => array_map(
                fn (int $id, string $name) => ['id' => $id, 'name' => $name],
                array_keys($classes->classes()),
                array_values($classes->classes()),
            ),
        ]);
    }

    /** ?class_id= - the sections the class runs now. */
    public function sections(Request $request, ClassSectionOptions $classes): JsonResponse
    {
        $sections = $classes->sections((int) $request->query('class_id') ?: null);

        return response()->json([
            'data' => array_map(fn (int $id, string $name) => ['id' => $id, 'name' => $name], array_keys($sections), array_values($sections)),
        ]);
    }

    /** ?class_id=&section_id= (section optional: every section) - the children. */
    public function students(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->visitors->children((int) $request->query('class_id') ?: null, (int) $request->query('section_id') ?: null),
        ]);
    }

    /** ?mobile= - the newest visit with this number, or null. */
    public function returning(Request $request): JsonResponse
    {
        $last = $this->visitors->lastByMobile((string) $request->query('mobile', ''));

        return response()->json([
            'data' => $last ? [
                'name' => $last->name,
                'visitor_type_id' => $last->visitor_type_id,
                'purpose_id' => $last->purpose_id,
                'last_visit_on' => $last->visited_on->toDateString(),
            ] : null,
        ]);
    }

    public function store(GateVisitorRequest $request): JsonResponse
    {
        try {
            $visitor = $this->visitors->checkIn($request->visit(), $request->user(), VisitorService::VIA_GATE);
        } catch (DomainRefusal $refusal) {
            // Named after the field the app sent.
            throw $refusal->field !== null
                ? DomainRefusal::forField(GateVisitorRequest::FIELDS[$refusal->field] ?? $refusal->field, $refusal->getMessage())
                : $refusal;
        }

        return response()->json([
            'message' => __('Visitor is in.'),
            'data' => new VisitorResource($visitor->load(self::LOADS)),
        ], 201);
    }

    /** The visitor leaves now. A second press is told when they left. */
    public function out(Request $request, int $visitor): JsonResponse
    {
        $row = Visitor::query()->findOrFail($visitor);

        $row = $this->visitors->markOut($row, refuseIfOut: true);

        return response()->json([
            'message' => __('Marked out at :time.', ['time' => $row->clockLabel($row->out_at)]),
            'data' => new VisitorResource($row->load(self::LOADS)),
        ]);
    }

    /** The photo, from the private disk - never a public path. */
    public function photo(int $visitor): StreamedResponse
    {
        $row = Visitor::query()->findOrFail($visitor);

        abort_unless($row->hasPhoto(), 404, __('No photo was taken of this visitor.'));

        $disk = Storage::disk((string) $row->photo_disk);
        abort_unless($disk->exists((string) $row->photo_path), 404, __('No photo was taken of this visitor.'));

        return $disk->response((string) $row->photo_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }
}
