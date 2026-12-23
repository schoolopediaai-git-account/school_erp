<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\StaffResource;
use App\Models\Staff;
use App\Services\StaffOrderService;
use App\Support\Staff\StaffPhotoUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Staff, read (M15-06). Payroll is not here - see StaffResource. */
class StaffController extends Controller
{
    public function index(Request $request, StaffOrderService $order): AnonymousResourceCollection
    {
        $staff = Staff::query()
            ->with('photo')
            ->search($request->query('q'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->boolean('teaching_only'), fn ($q) => $q->where('is_teaching', true))
            // The directory's order: department, then designation (Staff -> Staff order).
            ->tap(fn ($q) => $order->applyTo($q))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('staff.id')
            ->paginate(min((int) $request->query('per_page', 50), 100))
            ->withQueryString();

        return StaffResource::collection($staff);
    }

    public function show(Staff $staff): JsonResource
    {
        return new StaffResource($staff->load('photo'));
    }

    /**
     * GET /staff/{staff}/photo - the photograph, streamed from the private
     * disk with the token on the request, as a student's is. Any staff
     * login (StaffPhotoUrl::canView); a parent's gets 403.
     */
    public function photo(Request $request, Staff $staff): StreamedResponse
    {
        if (! StaffPhotoUrl::canView($request->user())) {
            throw new AuthorizationException(__('Staff photographs are for the school’s staff.'));
        }

        $document = $staff->photo;

        abort_unless($document !== null && Storage::disk($document->disk)->exists($document->path), 404, __('No photograph has been uploaded for this staff member.'));

        return Storage::disk($document->disk)->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, max-age=3600'],
        );
    }
}
