<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DomainRefusal;
use App\Http\Controllers\Controller;
use App\Http\Resources\MyProfileResource;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "My profile" - the signed-in person's own staff file, for the app.
 *
 * **It carries no ability on purpose.** `staff.view` is the directory: every
 * colleague's file. A teacher never has it, and never will - yet their own
 * record is theirs to read, the same way `/auth/me` is. So the subject here
 * is always `$request->user()->staff`, never an id from the URL; there is no
 * id to tamper with, which is also why this cannot become an IDOR.
 *
 * The web has no page for this. A teacher at a desk asks the office to change
 * anything on their file, and that stays true: this is read-only, like the
 * rest of what the phone shows (MOBILE_APP.md §4).
 */
class ProfileController extends Controller
{
    public function show(Request $request): JsonResource
    {
        return new MyProfileResource($this->mine($request)->load(['photo', 'reportsTo']));
    }

    /**
     * Their photograph, streamed through the app like every other private
     * document. Under /api so a browser client gets the API's CORS answer,
     * and with no id in the address - it is this token's own photo or nothing.
     */
    public function photo(Request $request): StreamedResponse
    {
        $document = $this->mine($request)->photo;

        abort_unless($document !== null, 404, __('No photograph has been uploaded for you.'));

        $disk = Storage::disk($document->disk);

        abort_unless($disk->exists($document->path), 404);

        return $disk->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime, 'Cache-Control' => 'private, max-age=3600'],
        );
    }

    /** The staff record behind this token, or the refusal that says there is none. */
    private function mine(Request $request): Staff
    {
        return $request->user()->staff
            ?? throw new DomainRefusal(__('This account is not linked to a staff record.'));
    }
}
