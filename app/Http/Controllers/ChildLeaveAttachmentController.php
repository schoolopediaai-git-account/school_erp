<?php

namespace App\Http\Controllers;

use App\Models\ChildLeaveRequest;
use App\Services\ChildLeaveService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a leave note's photo or PDF to whoever holds a signed address for
 * it. The `signed` middleware on the route is the whole check; see
 * ChildLeaveService::attachmentUrl for who is handed one.
 */
class ChildLeaveAttachmentController extends Controller
{
    public function __invoke(int $note, ChildLeaveService $service): StreamedResponse
    {
        // scope-exempt: there is no login here to name the school, and the signature already names the row.
        return $service->download(ChildLeaveRequest::withoutGlobalScopes()->findOrFail($note));
    }
}
