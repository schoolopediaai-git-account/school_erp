<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\InventoryGiveRequest;
use App\Http\Requests\Api\InventoryReasonRequest;
use App\Models\Inventory\PurchaseOrder;
use App\Models\Inventory\StockCount;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockRequest;
use App\Models\User;
use App\Services\Inventory\StoreApprovalsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The store's approvals on the phone (owner, 2026-12-13): orders to pass,
 * items asked for, write-offs and stock counts waiting. Thin: validate, call
 * StoreApprovalsService (which calls the website's own service methods),
 * answer. A refusal by a rule - the stock is no longer there, it was already
 * decided - is a DomainRefusal: 422 with a plain sentence.
 *
 * Each section and action follows the token's own abilities (`tokenCan`):
 * orders, write-offs and counts inventory.approve, requests inventory.entry.
 */
class InventoryApprovalController extends Controller
{
    public function __construct(private readonly StoreApprovalsService $approvals) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->approvals->waiting($this->can($request), $request->user())]);
    }

    public function passOrder(Request $request, PurchaseOrder $order): JsonResponse
    {
        return $this->done(__(':number passed.', ['number' => $order->number]), $this->approvals->pass($order, $this->user($request), $this->can($request)));
    }

    public function refuseOrder(InventoryReasonRequest $request, PurchaseOrder $order): JsonResponse
    {
        return $this->done(__(':number refused.', ['number' => $order->number]), $this->approvals->refuseOrder($order, (string) $request->validated('reason'), $this->user($request), $this->can($request)));
    }

    public function give(InventoryGiveRequest $request, StockRequest $stockRequest): JsonResponse
    {
        return $this->done(__('Given. Stock is down.'), $this->approvals->give($stockRequest, $request->lines(), $this->user($request), $this->can($request)));
    }

    public function refuseRequest(InventoryReasonRequest $request, StockRequest $stockRequest): JsonResponse
    {
        return $this->done(__(':number refused. The person who asked is told why.', ['number' => $stockRequest->number]), $this->approvals->refuseRequest($stockRequest, (string) $request->validated('reason'), $this->user($request), $this->can($request)));
    }

    public function approveWriteOff(Request $request, int $entry): JsonResponse
    {
        $writeOff = $this->writeOff($entry);

        return $this->done(__(':number passed. It is taken off the stock.', ['number' => $writeOff->number]), $this->approvals->approveWriteOff($writeOff, $this->user($request), $this->can($request)));
    }

    public function rejectWriteOff(InventoryReasonRequest $request, int $entry): JsonResponse
    {
        $writeOff = $this->writeOff($entry);

        return $this->done(__(':number refused. Nothing in the stock changed.', ['number' => $writeOff->number]), $this->approvals->rejectWriteOff($writeOff, (string) $request->validated('reason'), $this->user($request), $this->can($request)));
    }

    public function approveCount(Request $request, StockCount $count): JsonResponse
    {
        return $this->done(__('Count passed. The stock is put right.'), $this->approvals->approveCount($count, $this->user($request), $this->can($request)));
    }

    public function rejectCount(InventoryReasonRequest $request, StockCount $count): JsonResponse
    {
        return $this->done(__('Count refused. Nothing in the stock changed.'), $this->approvals->rejectCount($count, (string) $request->validated('reason'), $this->user($request), $this->can($request)));
    }

    /** A damaged or lost entry of this school - any other entry is 404. */
    private function writeOff(int $id): StockEntry
    {
        return StockEntry::query()->where('type', StockEntry::WRITEOFF)->findOrFail($id);
    }

    /** @param array<string, mixed> $item */
    private function done(string $message, array $item): JsonResponse
    {
        return response()->json(['message' => $message, 'data' => $item]);
    }

    /** @return callable(string): bool */
    private function can(Request $request): callable
    {
        $user = $this->user($request);

        return fn (string $ability) => $user->tokenCan($ability);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
