<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Resources\Inventory\AskResource;
use App\Models\Inventory\StockRequest;
use App\Models\User;
use App\Services\Inventory\StockRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * "Ask for items" on the app (M19-14 with M19-31, inventory-module.md
 * §5.8): a teacher asks the store for things from the phone and sees what
 * became of it. Giving and refusing stay with the store, on Store → Asked
 * for.
 *
 * Every rule is StockRequestService's - the one the Ask for items screen
 * calls: the fields (askRules), whether the school lets staff ask at all,
 * the department, the number, and who may cancel. A broken field comes back
 * as 422 validation_failed, a refused rule as 422 domain_refusal.
 */
class AskController extends Controller
{
    public function __construct(private readonly StockRequestService $asks) {}

    /** GET /inventory/my-asks - what this person asked for, newest first (the last 30). */
    public function index(Request $request): AnonymousResourceCollection
    {
        return AskResource::collection($this->asks->mine($this->user($request)))->additional([
            // Whether the school lets staff ask now (Store setup → Settings).
            'asking_is_on' => $this->asks->isOn(),
            // The department code the form starts with, from their staff record.
            'department_code' => $this->asks->departmentCodeOf($this->user($request)),
        ]);
    }

    /** GET /inventory/my-asks/items?q - items that may be asked for, by name or code. No stock, no money. */
    public function items(Request $request): JsonResponse
    {
        $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        $items = array_map(fn (array $item) => [
            'id' => $item['id'],
            'name' => $item['name'],
            'unit' => $item['unit'],
            'sizes' => array_map(fn (int $id, string $size) => ['item_variant_id' => $id, 'size' => $size], array_keys($item['sizes']), array_values($item['sizes'])),
        ], $this->asks->itemMatches($request->string('q')->value()));

        return response()->json(['data' => $items]);
    }

    /** POST /inventory/my-asks - a new request: department_code, needed_by, note, lines[item_id, item_variant_id, qty]. */
    public function store(Request $request): JsonResponse
    {
        $ask = $this->asks->ask($request->only(['department_code', 'needed_by', 'note', 'lines']), $this->user($request));

        return (new AskResource($ask->load(['lines.item.unit', 'lines.variant.item', 'department'])))->response()->setStatusCode(201);
    }

    /** POST /inventory/my-asks/{stockRequest}/cancel - only one's own, and only before anything is given. */
    public function cancel(Request $request, StockRequest $stockRequest): JsonResource
    {
        $ask = $this->asks->cancel($stockRequest, $this->user($request));

        return new AskResource($ask->load(['lines.item.unit', 'lines.variant.item', 'department']));
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
