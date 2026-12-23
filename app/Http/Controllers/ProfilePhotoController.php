<?php

namespace App\Http\Controllers;

use App\Services\AccountProfileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The signed-in person's own photograph, for the avatar in the top bar and
 * My profile - whoever they are. A teacher has no staff.view and a parent no
 * parents.view, so the directory's photo routes would refuse them their own
 * face; this one has no id in the address, so it is theirs or nothing.
 */
class ProfilePhotoController extends Controller
{
    public function __invoke(Request $request, AccountProfileService $profiles): StreamedResponse
    {
        $file = $profiles->photoFile($request->user());

        abort_unless($file !== null, 404);

        $disk = Storage::disk($file['disk']);

        abort_unless($disk->exists($file['path']), 404);

        return $disk->response($file['path'], null, [
            'Content-Type' => $file['mime'],
            // The address carries a version, so a new photograph is a new URL.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
