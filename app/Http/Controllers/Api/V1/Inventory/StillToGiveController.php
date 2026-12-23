<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Resources\Inventory\StillToGiveResource;
use App\Models\Student;
use App\Services\Inventory\HandoverDueService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "Still to give" on the app (M19-14, inventory-module.md §5.9): the items
 * of a set a student has paid for through fees and not yet been given, one
 * row per item. Class and Section are **two filters**, as everywhere; a
 * name or admission number in `q` finds one child.
 *
 * The list is HandoverDueService::openDues(), the one the Still to give
 * screen reads. Giving stays at the desk (Store → Still to give): it takes
 * stock out of a store and needs a size chosen against what is there.
 */
class StillToGiveController extends Controller
{
    /** GET /inventory/still-to-give?class&section&set&item&flagged&q */
    public function index(Request $request, HandoverDueService $dues, SchoolContext $context): AnonymousResourceCollection
    {
        $request->validate([
            'class' => ['nullable', 'integer', 'min:1'],
            'section' => ['nullable', 'integer', 'min:1'],
            'set' => ['nullable', 'integer', 'min:1'],
            'item' => ['nullable', 'integer', 'min:1'],
            'flagged' => ['nullable', 'in:0,1,true,false'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $id = fn (string $key): ?int => $request->filled($key) ? $request->integer($key) : null;
        $term = $request->string('q')->trim()->value();
        $sessionId = $context->sessionId();

        $rows = $dues->openDues([
            'class_id' => $id('class'),
            'section_id' => $id('section'),
            'kit_id' => $id('set'),
            'item_id' => $id('item'),
            'flagged' => $request->boolean('flagged'),
        ])
            // The screen's own name search (HandoverDues), the same scope.
            ->when($term !== '', fn (Builder $q) => $q->whereIn('student_id', Student::query()->search($term)->select('id')))
            ->with(['student.enrollments' => fn ($q) => $q->where('academic_session_id', $sessionId)->with(['schoolClass:id,name', 'section:id,name'])])
            ->paginate(min(max($request->integer('per_page', 50), 1), 100))
            ->withQueryString();

        return StillToGiveResource::collection($rows);
    }
}
