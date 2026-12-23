<?php

namespace App\Http\Controllers;

use App\Models\LeaveRequest;
use App\Services\LeaveService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a leave application's photo or PDF to whoever holds a signed
 * address for it. The `signed` middleware on the route is the whole check;
 * LeaveService::attachmentUrl hands one only to the applicant and to those
 * with `leave.manage` or `leave.approve`.
 */
class LeaveAttachmentController extends Controller
{
    public function __invoke(int $leaveRequest, LeaveService $service): StreamedResponse
    {
        // scope-exempt: there is no login here to name the school, and the signature already names the row.
        return $service->download(LeaveRequest::withoutGlobalScopes()->findOrFail($leaveRequest));
    }
}
