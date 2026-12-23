<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Resources\Inventory\StillOutResource;
use App\Services\Inventory\StockService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * "Still out" on the app (M19-14, inventory-module.md §5.4): the things that
 * come back - lab and sports items given to staff or a department - which
 * are not all back yet. Late ones first, then by the date they are due.
 *
 * The list is StockService::openLoans(), the one the Returns screen pages.
 * Taking things back stays at the desk (Store → Returns).
 */
class StillOutController extends Controller
{
    /** GET /inventory/still-out?store&staff&department&late&q */
    public function index(Request $request, StockService $stock): AnonymousResourceCollection
    {
        $request->validate([
            'store' => ['nullable', 'integer', 'min:1'],
            'staff' => ['nullable', 'integer', 'min:1'],
            'department' => ['nullable', 'string', 'max:50'],
            'late' => ['nullable', 'in:0,1,true,false'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $loans = $stock->openLoans([
            'store_id' => $request->filled('store') ? $request->integer('store') : null,
            'staff_id' => $request->filled('staff') ? $request->integer('staff') : null,
            'department_code' => $request->string('department')->trim()->value() ?: null,
            'overdue' => $request->boolean('late'),
            'q' => $request->string('q')->trim()->value(),
        ])
            ->with('staff.photo')
            ->paginate(min(max($request->integer('per_page', 50), 1), 100))
            ->withQueryString();

        return StillOutResource::collection($loans);
    }
}
