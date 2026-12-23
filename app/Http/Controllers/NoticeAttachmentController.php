<?php

namespace App\Http\Controllers;

use App\Models\Notice;
use App\Services\NoticeService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a notice's document to whoever holds a signed address for it.
 * The `signed` middleware on the route is the whole check; see
 * NoticeService::attachmentUrl for who is handed one.
 */
class NoticeAttachmentController extends Controller
{
    public function __invoke(int $notice, NoticeService $service): StreamedResponse
    {
        // scope-exempt: there is no login here to name the school or the
        // session, and the signature already names the row. A removed notice
        // is gone for everybody, signature or not.
        return $service->download(Notice::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($notice));
    }
}
