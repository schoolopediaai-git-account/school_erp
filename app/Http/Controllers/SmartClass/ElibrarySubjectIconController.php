<?php

namespace App\Http\Controllers\SmartClass;

use App\Http\Controllers\Controller;
use App\Models\SmartClass\Subject;
use App\Models\User;
use App\Services\SmartClass\ElibraryCatalogue;
use App\Services\SmartClass\SubjectIcons;
use App\Support\Access\ElibraryScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * A subject's logo on the web (docs/design/smart-class-elibrary-plan.md
 * 3.3, E14.1). 404 when the subject has no logo - the page draws the flat
 * book itself (<x-elibrary.subject-icon>).
 *
 * Who may: somebody who manages E-library classes, subjects or content sees
 * any subject not removed (they put it there); a reader only a subject they
 * may open (ElibraryCatalogue::subject - switched on, its class switched on).
 * Anybody else is 403.
 */
class ElibrarySubjectIconController extends Controller
{
    public function __invoke(Request $request, int $subject, ElibraryScope $scope, ElibraryCatalogue $catalogue, SubjectIcons $icons): BinaryFileResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        if ($this->manages($user, $scope)) {
            $found = Subject::query()->find($subject);
        } elseif ($scope->canReadAny($user)) {
            $found = $catalogue->subject($subject); // not found -> 404
        } else {
            abort(403);
        }

        abort_if($found === null, 404);

        $path = $icons->logoPath($found);
        abort_if($path === null, 404);

        // public: false - BinaryFileResponse would otherwise mark it public.
        $response = new BinaryFileResponse($path, 200, ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff'], false);
        // The page asks with ?v=<changed at>: a new logo is a new address.
        $response->headers->set('Cache-Control', 'private, max-age=86400');

        return $response;
    }

    private function manages(User $user, ElibraryScope $scope): bool
    {
        return $scope->canManageClassSubjects($user)
            || $scope->canManageGeneral($user)
            || ($scope->audience($user) === ElibraryScope::STAFF && Gate::forUser($user)->allows('smartclass.subjects'));
    }
}
