<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ComplaintService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a file kept with a complaint - only to a login that may see the
 * complaint (ComplaintScope), so a teacher given one complaint cannot walk
 * the ids into another's photos. A file it may not see is a 404, not a 403:
 * it does not say the file exists.
 */
class ComplaintFileController extends Controller
{
    public function __invoke(int $file, ComplaintService $complaints): StreamedResponse
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $found = $complaints->file($user, $file);
        abort_if($found === null, 404);

        return $complaints->download($found);
    }
}
