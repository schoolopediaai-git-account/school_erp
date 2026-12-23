<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DocumentController;
use App\Support\Auth\SignInScreen;
use App\Support\Context\SchoolContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The app's sign-in screen, before anybody has signed in: the school's name,
 * logo and details from Settings, the sign-in look, and the words the web's
 * sign-in page uses. No token - there is none yet - and nothing personal.
 */
class SignInController extends Controller
{
    public function show(SignInScreen $screen): JsonResponse
    {
        return response()->json(['data' => $screen->forApp()]);
    }

    /**
     * The school logo, under /api so a browser client gets the API's CORS
     * answer. The same file and headers as the web's /school-logo.
     */
    public function logo(DocumentController $documents, SchoolContext $context): StreamedResponse|BinaryFileResponse
    {
        return $documents->logo($context);
    }
}
