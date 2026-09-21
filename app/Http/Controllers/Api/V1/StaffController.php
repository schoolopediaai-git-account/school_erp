<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\StaffResource;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/** Staff, read (M15-06). Payroll is not here - see StaffResource. */
class StaffController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $staff = Staff::query()
            ->search($request->query('q'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->boolean('teaching_only'), fn ($q) => $q->where('is_teaching', true))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->paginate(min((int) $request->query('per_page', 50), 100))
            ->withQueryString();

        return StaffResource::collection($staff);
    }

    public function show(Staff $staff): JsonResource
    {
        return new StaffResource($staff);
    }
}
