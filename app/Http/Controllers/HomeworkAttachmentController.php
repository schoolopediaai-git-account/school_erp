<?php

namespace App\Http\Controllers;

use App\Models\Homework;
use App\Services\HomeworkService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a homework attachment to whoever holds a signed address for it.
 * The `signed` middleware on the route is the whole check; see
 * HomeworkService::attachmentUrl for who is handed one.
 */
class HomeworkAttachmentController extends Controller
{
    public function __invoke(int $homework, HomeworkService $service): StreamedResponse
    {
        // Read past the school scope: there is no login here to name the
        // school, and the signature already names the row. Removed homework
        // is gone for everybody, signature or not.
        return $service->download(Homework::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($homework));
    }
}
